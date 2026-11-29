<?php

namespace App\Services\SkillAgent;

use App\Support\CompletedJsonObject;

/**
 * 分节数据装配（计划 §7 第 3 步：把 SkillAgentRunnerService 按职责拆小，「执行」里的分节装配）。
 *
 * 一次分节调用回来之后要走四步，这四步原来散在执行引擎里：
 *   1. extractJson()    —— 把模型回包（可能带说明文字、可能带代码围栏）抠成数组；
 *   2. merge()          —— 把本节认领的字段并进总结果（空值不许覆盖已有内容）；
 *   3. fieldIssues()    —— 本节到底交出哪些字段？空节、意图挖掘的单字段粒度都在这里判；
 *   4. repairTasks()    —— 按谱的粒度决定"补跑整节"还是"补跑单字段"（markdown 谱没有字段粒度）。
 *
 * 纯函数 + 一个只读依赖（RenderSchemaRegistry 拿 minimums）。
 * 行为由 tests/Feature/SkillChunkAssemblyTest.php 的指纹与断言冻结。
 */
class SkillChunkAssembly
{
    private readonly RenderSchemaRegistry $renderSchemaRegistry;

    public function __construct(?RenderSchemaRegistry $renderSchemaRegistry = null)
    {
        $this->renderSchemaRegistry = $renderSchemaRegistry ?? new RenderSchemaRegistry;
    }

    /**
     * 把「这段缺了什么」翻成具体的补跑任务。
     *
     * 补跑切多细，取决于这个技能的验收口径能分辨到多细 —— 切得比验收还细就是白花钱：
     *
     *   意图挖掘：chunkFieldIssues 逐字段验收，能准确说出缺哪几个字段
     *             → 缺几个补几个，一个字段一次调用，已交的字段不重跑。
     *
     *   其余分段技能：验收口径是「这段至少交出一个字段」（见 chunkFieldIssues），
     *             分辨不到字段级，$issues 要么空要么是整段字段。此时：
     *             · 被截断  → 仍然按字段拆开重来。拆小本来就是截断的正解，
     *                        单个字段的输出比整段短得多，不容易再撞上限。
     *             · 没被截断（坏 JSON／空回复）→ 整段重来一次，只花一次预算。
     *
     * 最后这条不是省事，是算过的：执行路线图第一段有 8 个字段，逐字段补要 8 次调用，
     * 超过默认预算 6，会触发「预算不够就整批放弃」——一次都不补，等于这个机制对它不存在。
     * 整段重来一次既在预算内，也正好对得上它「整段成败」的验收口径。
     *
     * @param  list<string>  $issues
     * @return list<array{parent: array, spec: array, recovery: bool}>
     */
    public function repairTasks(string $skillId, array $parent, string $key, array $issues, bool $truncated): array
    {
        // 分节谱没有字段粒度，一节的成败就是整节的成败 → 补跑＝把这一节整个重写一遍。
        //
        // ⚠️ 必须 array_merge($parent, ...) 而不是自己拼一个新 spec：补跑任务要原样继承
        //    format / modules / lead / target_chars。少继承一个 format，重写那一节就会
        //    掉回 JSON 模式，写出来的东西直接毁掉整份报告。
        if (SkillPromptBuilder::isMarkdownSpec($parent)) {
            return [[
                'parent' => $parent,
                'spec' => array_merge($parent, [
                    'key' => $key.'.retry',
                    'label' => $parent['label'].' · 重写',
                    // 被截断说明这一节写超了。重写时把篇幅目标压到七成，
                    // 与其写一半被切断，不如写短一点但写完。
                    'target_chars' => $truncated
                        ? (int) round(($parent['target_chars'] ?? 3000) * 0.7)
                        : ($parent['target_chars'] ?? null),
                    'retry_truncated' => $truncated,
                ]),
                'recovery' => true,
            ]];
        }

        if (str_contains($skillId, 'explainer-builder')) {
            if (! $truncated && $issues === ['core_answer']) {
                return [[
                    'parent' => $parent,
                    'spec' => ['key' => $key.'.core_answer', 'label' => $parent['label'].' · core_answer', 'fields' => ['core_answer']],
                    'recovery' => true,
                ]];
            }

            return [[
                'parent' => $parent,
                'spec' => ['key' => $key.'.retry', 'label' => $parent['label'].' · 重试', 'fields' => $issues],
                'recovery' => true,
            ]];
        }

        $perField = $truncated || str_contains($skillId, 'intent-miner');

        if (! $perField) {
            return [[
                'parent' => $parent,
                'spec' => ['key' => $key.'.retry', 'label' => $parent['label'].' · 重试', 'fields' => $issues],
                'recovery' => true,
            ]];
        }

        return array_map(fn (string $field): array => [
            'parent' => $parent,
            'spec' => ['key' => $key.'.'.$field, 'label' => $parent['label'].' · '.$field, 'fields' => [$field]],
            'recovery' => true,
        ], $issues);
    }

    /**
     * 在补默认值、补模板行之前检查交付内容。意图挖掘的 21 个字段逐一验收，
     * 解释型长文的 42 个字段按 Python 渲染脚本与 2000–4000 字交付契约逐段早检，
     * 其他技能保持既有字段口径，避免借本次故障改变它们的可选字段契约。
     *
     * @return list<string>
     */
    public function fieldIssues(string $skillId, array $data, array $fields): array
    {
        if (str_contains($skillId, 'explainer-builder')) {
            return $this->explainerQualityReport($data, $fields)['failed_fields'];
        }

        if (! str_contains($skillId, 'intent-miner')) {
            if ($this->countClaimed($data, $fields) === 0) {
                return $fields;
            }

            return [];
        }

        $minimums = $this->renderSchemaRegistry->getSchema($skillId)['minimums'] ?? [];
        $contentKeys = ['question_bank' => 'question', 'follow_up_chains' => 'follow_up_question', 'prompt_library' => 'prompt'];
        $textFields = ['slug', 'title', 'subtitle', 'brand_name', 'analysis_date', 'prepared_by', 'limitations'];
        $allowEmpty = ['slug', 'subtitle', 'prepared_by', 'limitations', 'data_sources', 'evidence_sources'];
        $issues = [];
        foreach ($fields as $field) {
            $value = $data[$field] ?? null;
            if (in_array($field, $textFields, true)) {
                $valid = is_string($value) && (trim($value) !== '' || in_array($field, $allowEmpty, true));
            } else {
                $valid = is_array($value)
                    && count($value) >= ($minimums[$field] ?? (in_array($field, $allowEmpty, true) ? 0 : 1));
                if ($valid && isset($contentKeys[$field])) {
                    foreach ($value as $row) {
                        $content = is_array($row) ? ($row[$contentKeys[$field]] ?? null) : null;
                        if (! is_string($content) || trim($content) === '') {
                            $valid = false;
                            break;
                        }
                    }
                }
                if ($valid && $field === 'sections') {
                    $sectionText = implode(' ', array_map(
                        static fn (mixed $section): string => is_array($section)
                            ? (string) ($section['title'] ?? '')
                            : '',
                        $value,
                    ));
                    $normalizedSectionText = $this->normalizeQualityKeyword($sectionText);
                    foreach ($this->renderSchemaRegistry->requiredSectionKeywords($skillId) as $keyword) {
                        if (! str_contains($normalizedSectionText, $this->normalizeQualityKeyword($keyword))) {
                            $valid = false;
                            break;
                        }
                    }
                }
            }
            if (! $valid) {
                $issues[] = $field;
            }
        }

        return $issues;
    }

    /**
     * 对解释型长文分段输出执行与 Python 渲染脚本及最终交付字数同源的早检。
     *
     * @param  list<string>  $fields
     * @return array{passed: bool, checks: list<array<string, mixed>>, issues: list<string>, failed_fields: list<string>}
     */
    public function explainerQualityReport(array $data, array $fields): array
    {
        $knownFields = array_merge(...array_column(SkillChunkPlan::EXPLAINER_CHUNKS, 'fields'));
        $hasKnownField = array_intersect($fields, $knownFields) !== [];
        $claimed = $this->countClaimed($data, $fields);
        $hasExplicitEmptyBrandInsertions = in_array('brand_insertions', $fields, true)
            && array_key_exists('brand_insertions', $data)
            && is_array($data['brand_insertions']);

        if (! $hasKnownField) {
            if ($claimed === 0) {
                return [
                    'passed' => false,
                    'checks' => [['name' => 'chunk_empty', 'passed' => false]],
                    'issues' => ['chunk_empty'],
                    'failed_fields' => $fields,
                ];
            }

            return ['passed' => true, 'checks' => [], 'issues' => [], 'failed_fields' => []];
        }

        $normalized = $this->renderSchemaRegistry->normalizeProvidedInput('yao-geo-explainer-builder', $data);
        $checks = [];
        $issues = [];
        $failedFields = [];

        $recordCheck = static function (string $name, bool $passed, array $extra = []) use (&$checks, &$issues): void {
            $checks[] = array_merge(['name' => $name, 'passed' => $passed], $extra);
            if (! $passed) {
                $issues[] = $name;
            }
        };

        foreach ($fields as $field) {
            if (in_array($field, RenderSchemaRegistry::EXPLAINER_REQUIRED_SCALAR_FIELDS, true)) {
                $val = $normalized[$field] ?? null;
                $ok = is_string($val) && trim($val) !== '';
                $recordCheck("{$field}_present", $ok);
                if (! $ok) {
                    $failedFields[] = $field;
                }

                continue;
            }

            if ($field === 'core_answer') {
                $answer = $normalized['core_answer'] ?? null;
                $chars = is_string($answer) ? mb_strlen(preg_replace('/\s+/u', '', $answer) ?? '') : 0;
                $min = RenderSchemaRegistry::EXPLAINER_CORE_ANSWER_MIN_CHARS;
                $max = RenderSchemaRegistry::EXPLAINER_CORE_ANSWER_MAX_CHARS;
                $ok = $chars >= $min && $chars <= $max;
                $recordCheck('core_answer_80_to_120_chars', $ok, [
                    'chars' => $chars,
                    'minimum' => $min,
                    'maximum' => $max,
                ]);
                if (! $ok) {
                    $failedFields[] = 'core_answer';
                }

                continue;
            }

            if ($field === 'article_sections') {
                $rawSections = $normalized['article_sections'] ?? null;
                $validSections = [];
                $allParagraphs = [];
                if (is_array($rawSections)) {
                    foreach ($rawSections as $section) {
                        if (! is_array($section)) {
                            continue;
                        }
                        $heading = trim((string) ($section['heading'] ?? $section['title'] ?? ''));
                        $paragraphs = $section['paragraphs'] ?? $section['body'] ?? $section['content'] ?? [];
                        if (is_string($paragraphs)) {
                            $paragraphs = [$paragraphs];
                        }
                        if ($heading === '' || ! is_array($paragraphs)) {
                            continue;
                        }
                        $cleanParagraphs = array_values(array_filter(array_map(
                            static fn ($p): string => trim(is_scalar($p) ? (string) $p : ''),
                            $paragraphs,
                        )));
                        if ($cleanParagraphs === []) {
                            continue;
                        }
                        $validSections[] = ['heading' => $heading, 'paragraphs' => $cleanParagraphs];
                        array_push($allParagraphs, ...$cleanParagraphs);
                    }
                }

                $minSections = RenderSchemaRegistry::EXPLAINER_ARTICLE_SECTION_MINIMUM;
                $minParagraphs = RenderSchemaRegistry::EXPLAINER_ARTICLE_PARAGRAPH_MINIMUM;
                $minBodyChars = RenderSchemaRegistry::EXPLAINER_ARTICLE_BODY_MIN_CHARS;
                $minPubChars = RenderSchemaRegistry::EXPLAINER_PUBLISHABLE_MIN_CHARS;
                $maxPubChars = RenderSchemaRegistry::EXPLAINER_PUBLISHABLE_MAX_CHARS;

                $sectionCount = count($validSections);
                $sectionsOk = is_array($rawSections)
                    && $sectionCount === count($rawSections)
                    && $sectionCount >= $minSections;
                $recordCheck('article_sections_minimum', $sectionsOk, [
                    'count' => $sectionCount,
                    'minimum' => $minSections,
                ]);

                $paragraphCount = count($allParagraphs);
                $paragraphsOk = $paragraphCount >= $minParagraphs;
                $recordCheck('article_body_paragraph_minimum', $paragraphsOk, [
                    'count' => $paragraphCount,
                    'minimum' => $minParagraphs,
                ]);

                $bodyChars = mb_strlen(preg_replace('/\s+/u', '', implode("\n", $allParagraphs)) ?? '');
                $bodyOk = $bodyChars >= $minBodyChars;
                $recordCheck('article_body_complete_length', $bodyOk, [
                    'chars' => $bodyChars,
                    'minimum' => $minBodyChars,
                ]);

                $previewTitle = trim((string) ($normalized['title'] ?? ''));
                $previewLines = ['# '.($previewTitle !== '' ? $previewTitle : '标题')];
                $previewLead = trim((string) ($normalized['core_answer'] ?? ''));
                if ($previewLead !== '') {
                    $previewLines[] = '';
                    $previewLines[] = $previewLead;
                }
                foreach ($validSections as $section) {
                    $previewLines[] = '';
                    $previewLines[] = '## '.$section['heading'];
                    foreach ($section['paragraphs'] as $paragraph) {
                        $previewLines[] = '';
                        $previewLines[] = $paragraph;
                    }
                }
                $pubChars = $validSections === []
                    ? 0
                    : mb_strlen(preg_replace('/\s+/u', '', implode("\n", $previewLines)) ?? '');
                $pubOk = $sectionsOk && $pubChars >= $minPubChars && $pubChars <= $maxPubChars;
                $recordCheck('publishable_article_2000_to_4000_chars', $pubOk, [
                    'chars' => $pubChars,
                    'minimum' => $minPubChars,
                    'maximum' => $maxPubChars,
                ]);

                if (! ($sectionsOk && $paragraphsOk && $bodyOk && $pubOk)) {
                    $failedFields[] = 'article_sections';
                }

                continue;
            }

            if ($field === 'research_basis') {
                $rows = $normalized['research_basis'] ?? null;
                $min = RenderSchemaRegistry::EXPLAINER_MINIMUMS['research_basis'];
                $rawCount = is_array($rows) ? count($rows) : 0;
                $completeRows = is_array($rows)
                    && $rows !== []
                    && $this->allItemsHaveNonEmptyKeys($rows, RenderSchemaRegistry::EXPLAINER_REQUIRED_ITEM_KEYS['research_basis']);
                $minOk = is_array($rows) && $rawCount >= $min && $completeRows;
                $recordCheck('research_basis_minimum', $minOk, [
                    'count' => $rawCount,
                    'minimum' => $min,
                ]);
                if (is_array($rows) && $rows !== [] && ! $completeRows) {
                    $recordCheck('research_basis_fields_complete', false);
                }

                $blob = mb_strtolower($this->flattenStrings($rows));
                $topicsOk = true;
                foreach (RenderSchemaRegistry::EXPLAINER_RESEARCH_BASIS_TOPIC_RULES as $checkName => $keywords) {
                    $ruleOk = $this->containsAnySubstring($blob, $keywords);
                    $recordCheck($checkName, $ruleOk);
                    if (! $ruleOk) {
                        $topicsOk = false;
                    }
                }

                if (! ($minOk && $topicsOk)) {
                    $failedFields[] = 'research_basis';
                }

                continue;
            }

            if ($field === 'sources') {
                $rows = $normalized['sources'] ?? null;
                $min = RenderSchemaRegistry::EXPLAINER_MINIMUMS['sources'];
                $rawCount = is_array($rows) ? count($rows) : 0;
                $minOk = is_array($rows) && $rawCount >= $min;
                $recordCheck('source_ledger_minimum', $minOk, [
                    'count' => $rawCount,
                    'minimum' => $min,
                ]);
                $completeOk = is_array($rows)
                    && $rows !== []
                    && $this->allItemsHaveNonEmptyKeys($rows, RenderSchemaRegistry::EXPLAINER_REQUIRED_ITEM_KEYS['sources']);
                $recordCheck('source_ledger_fields_complete', $completeOk);

                if (! ($minOk && $completeOk)) {
                    $failedFields[] = 'sources';
                }

                continue;
            }

            if ($field === 'data_availability') {
                $val = $normalized['data_availability'] ?? null;
                $ok = is_array($val)
                    && ! array_is_list($val)
                    && is_string($val['status'] ?? null)
                    && trim($val['status']) !== '';
                $recordCheck('data_availability_declared', $ok);
                if (! $ok) {
                    $failedFields[] = 'data_availability';
                }

                continue;
            }

            if (isset(RenderSchemaRegistry::EXPLAINER_MINIMUMS[$field])) {
                $min = RenderSchemaRegistry::EXPLAINER_MINIMUMS[$field];
                $rows = $normalized[$field] ?? null;
                $rawCount = is_array($rows) ? count($rows) : 0;
                $minOk = is_array($rows) && $rawCount >= $min && $this->allItemsNonEmpty($rows);
                $recordCheck("{$field}_minimum", $minOk, [
                    'count' => $rawCount,
                    'minimum' => $min,
                ]);

                $keysOk = true;
                if (isset(RenderSchemaRegistry::EXPLAINER_REQUIRED_ITEM_KEYS[$field])) {
                    $keysOk = is_array($rows)
                        && $rows !== []
                        && $this->allItemsHaveNonEmptyKeys($rows, RenderSchemaRegistry::EXPLAINER_REQUIRED_ITEM_KEYS[$field]);
                    if (! $keysOk) {
                        $recordCheck("{$field}_fields_complete", false);
                    }
                }

                if (! ($minOk && $keysOk)) {
                    $failedFields[] = $field;
                }

                continue;
            }

            if ($field === 'brand_insertions') {
                $rows = $normalized['brand_insertions'] ?? null;
                $present = array_key_exists('brand_insertions', $normalized) && is_array($rows);
                $keysOk = $present && (
                    $rows === []
                    || $this->allItemsHaveNonEmptyKeys($rows, RenderSchemaRegistry::EXPLAINER_REQUIRED_ITEM_KEYS['brand_insertions'])
                );
                if (! ($present && $keysOk)) {
                    $recordCheck('brand_insertions_complete', false);
                    $failedFields[] = 'brand_insertions';
                }

                continue;
            }

            if (isset(RenderSchemaRegistry::EXPLAINER_REQUIRED_ITEM_KEYS[$field]) && ! empty($normalized[$field])) {
                $rows = $normalized[$field];
                $keysOk = is_array($rows)
                    && $this->allItemsHaveNonEmptyKeys($rows, RenderSchemaRegistry::EXPLAINER_REQUIRED_ITEM_KEYS[$field]);
                if (! $keysOk) {
                    $recordCheck("{$field}_fields_complete", false);
                    $failedFields[] = $field;
                }
            }
        }

        if ($failedFields === [] && $claimed === 0 && ! $hasExplicitEmptyBrandInsertions) {
            $recordCheck('chunk_empty', false);
            $failedFields = $fields;
        }

        $failedFields = array_values(array_unique($failedFields));
        $issues = array_values(array_unique($issues));

        return [
            'passed' => $failedFields === [] && $issues === [],
            'checks' => $checks,
            'issues' => $issues,
            'failed_fields' => $failedFields,
        ];
    }

    /**
     * @param  list<mixed>  $rows
     */
    private function allItemsNonEmpty(array $rows): bool
    {
        foreach ($rows as $row) {
            if (! is_array($row) || $row === []) {
                return false;
            }
            $hasText = false;
            foreach ($row as $value) {
                if (is_scalar($value) && trim((string) $value) !== '') {
                    $hasText = true;
                    break;
                }
            }
            if (! $hasText) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<mixed>  $rows
     * @param  list<string>  $requiredKeys
     */
    private function allItemsHaveNonEmptyKeys(array $rows, array $requiredKeys): bool
    {
        foreach ($rows as $row) {
            if (! is_array($row)) {
                return false;
            }
            foreach ($requiredKeys as $key) {
                if (! is_scalar($row[$key] ?? null) || trim((string) $row[$key]) === '') {
                    return false;
                }
            }
        }

        return true;
    }

    private function flattenStrings(mixed $value): string
    {
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (! is_array($value)) {
            return '';
        }
        $parts = [];
        foreach ($value as $k => $v) {
            if (is_string($k)) {
                $parts[] = $k;
            }
            $flat = $this->flattenStrings($v);
            if ($flat !== '') {
                $parts[] = $flat;
            }
        }

        return implode(' ', $parts);
    }

    /**
     * @param  list<string>  $needles
     */
    private function containsAnySubstring(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, mb_strtolower($needle))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A complete lead sentence can already satisfy the short-answer contract.
     * Keep that sentence verbatim instead of paying for a rewrite that may
     * repeat the same overlong answer. Never cut through a sentence.
     */
    public function useCompleteCoreAnswerSentence(array $data): array
    {
        $answer = $data['core_answer'] ?? null;
        if (! is_string($answer)) {
            return $data;
        }

        $min = RenderSchemaRegistry::EXPLAINER_CORE_ANSWER_MIN_CHARS;
        $max = RenderSchemaRegistry::EXPLAINER_CORE_ANSWER_MAX_CHARS;
        $length = mb_strlen(preg_replace('/\s+/u', '', $answer) ?? '');
        if ($length <= $max || ! preg_match('/^(.+?[。！？])(?=\s*\S)/us', trim($answer), $match)) {
            return $data;
        }

        $lead = trim($match[1]);
        $leadLength = mb_strlen(preg_replace('/\s+/u', '', $lead) ?? '');
        if ($leadLength >= $min && $leadLength <= $max) {
            $data['core_answer'] = $lead;
        }

        return $data;
    }

    private function normalizeQualityKeyword(string $value): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', trim($value)));
    }

    /**
     * 数一段真正认领了几个自有字段。判空口径必须与 mergeChunk 完全一致：
     * 这里数 N 个、mergeChunk 就得并进去 N 个，否则「这段成功了」与「这段并进去了东西」
     * 会对不上，完整性闸放行的报告仍可能缺内容。改一处必须改另一处。
     */
    public function countClaimed(array $chunkData, array $fields): int
    {
        $count = 0;
        foreach ($fields as $field) {
            if (! array_key_exists($field, $chunkData)) {
                continue;
            }
            $value = $chunkData[$field];
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $count++;
        }

        return $count;
    }

    /**
     * 合并单段结果：只认领本段声明的字段，且仅当非空，杜绝跨段污染 / 覆盖。
     */
    public function merge(array $merged, array $chunkData, array $fields): array
    {
        foreach ($fields as $field) {
            if (! array_key_exists($field, $chunkData)) {
                continue;
            }
            $value = $chunkData[$field];
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $merged[$field] = $value;
        }

        return $merged;
    }

    /**
     * 从 LLM 输出中提取 JSON 数据
     */
    public function extractJson(string $content, bool $completed = false): ?array
    {
        $candidates = [];
        // 方法1: 从 ```json ... ``` 代码块提取
        if (preg_match('/```json\s*([\s\S]*?)\s*```/', $content, $m)) {
            $candidates[] = $m[1];
            $decoded = json_decode($m[1], true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }
            // 尝试修复常见问题：尾部逗号
            $fixed = preg_replace('/,\s*([}\]])/', '$1', $m[1]);
            $decoded = json_decode($fixed, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }
        }

        // 方法2: 尝试直接解析整个内容为 JSON
        $decoded = json_decode($content, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        // 方法3: 查找第一个 { 到最后一个 } 之间的内容
        $firstBrace = strpos($content, '{');
        $lastBrace = strrpos($content, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $jsonStr = substr($content, $firstBrace, $lastBrace - $firstBrace + 1);
            $candidates[] = $jsonStr;
            $decoded = json_decode($jsonStr, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }
        }

        if ($completed) {
            foreach (array_unique($candidates) as $candidate) {
                $repaired = CompletedJsonObject::decode($candidate);
                if ($repaired !== null) {
                    return $repaired;
                }
            }
        }

        return null;
    }
}
