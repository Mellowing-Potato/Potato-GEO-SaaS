<?php

namespace App\Services\Geo\AiVisibility;

use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\Project;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * GEO-07：固定问集创建、人工确认校验与不可变版本演化服务。
 */
final class AiVisibilityQuestionSetService
{
    public function __construct(
        private readonly AiVisibilityConfigurationResolver $config,
    ) {}

    /**
     * 创建新的项目固定问集及首个不可变版本（v1）。
     *
     * @param  array<string, mixed>  $data
     * @return array{question_set: AiVisibilityQuestionSet, version: AiVisibilityQuestionSetVersion, version_created: bool}
     */
    public function create(Project $project, int $userId, array $data): array
    {
        $locale = $this->normalizeLocale($data['locale'] ?? null);
        $items = $this->normalizeItems($data['items'] ?? [], []);
        $contentHash = $this->computeContentHash($locale, $items);
        $brandedCount = count(array_filter($items, static fn (array $item): bool => $item['is_branded']));
        $unbrandedCount = count($items) - $brandedCount;
        $changeSummary = $this->cleanNullableString($data['change_summary'] ?? null, 255)
            ?? '初始创建（'.count($items).' 题）';

        return DB::transaction(function () use (
            $project,
            $userId,
            $data,
            $locale,
            $items,
            $contentHash,
            $brandedCount,
            $unbrandedCount,
            $changeSummary,
        ): array {
            $questionSet = AiVisibilityQuestionSet::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'created_by' => $userId,
                'updated_by' => $userId,
                'name' => trim((string) $data['name']),
                'description' => $this->cleanNullableString($data['description'] ?? null, 1000),
                'locale' => $locale,
                'latest_version_number' => 1,
                'status' => AiVisibilityQuestionSet::STATUS_ACTIVE,
            ]);

            $version = AiVisibilityQuestionSetVersion::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'question_set_id' => $questionSet->id,
                'version_number' => 1,
                'locale' => $locale,
                'question_count' => count($items),
                'branded_count' => $brandedCount,
                'unbranded_count' => $unbrandedCount,
                'content_hash' => $contentHash,
                'change_summary' => $changeSummary,
                'created_by' => $userId,
            ]);

            $this->insertVersionItems($project, $questionSet, $version, $items);

            $questionSet->update([
                'current_version_id' => $version->id,
                'latest_version_number' => 1,
            ]);

            return [
                'question_set' => $questionSet->fresh(),
                'version' => $version->load('items'),
                'version_created' => true,
            ];
        });
    }

    /**
     * 更新固定问集：只要问项（文本/品牌词标记/意图分层/优先级/顺序/增删）或语言有变化，
     * 自动生成新的不可变 version_number，旧版本及旧问项绝不原地覆写。
     *
     * @param  array<string, mixed>  $data
     * @return array{question_set: AiVisibilityQuestionSet, version: AiVisibilityQuestionSetVersion, version_created: bool}
     */
    public function update(AiVisibilityQuestionSet $questionSet, int $userId, array $data): array
    {
        return DB::transaction(function () use ($questionSet, $userId, $data): array {
            $locked = AiVisibilityQuestionSet::query()
                ->whereKey($questionSet->id)
                ->lockForUpdate()
                ->firstOrFail();

            $previousVersion = AiVisibilityQuestionSetVersion::query()
                ->with('items')
                ->where('question_set_id', $locked->id)
                ->whereKey($locked->current_version_id)
                ->firstOrFail();

            $locale = array_key_exists('locale', $data)
                ? $this->normalizeLocale($data['locale'])
                : $previousVersion->locale;

            $previousByQuestion = [];
            $previousByKey = [];
            foreach ($previousVersion->items as $existingItem) {
                $previousByQuestion[$existingItem->question] = $existingItem;
                $previousByKey[$existingItem->item_key] = $existingItem;
            }

            $items = $this->normalizeItems($data['items'] ?? [], $previousByQuestion);
            $contentHash = $this->computeContentHash($locale, $items);

            $name = array_key_exists('name', $data) ? trim((string) $data['name']) : $locked->name;
            $description = array_key_exists('description', $data)
                ? $this->cleanNullableString($data['description'], 1000)
                : $locked->description;

            if ($contentHash === $previousVersion->content_hash) {
                $locked->update([
                    'name' => $name,
                    'description' => $description,
                    'updated_by' => $userId,
                ]);

                return [
                    'question_set' => $locked->fresh(),
                    'version' => $previousVersion,
                    'version_created' => false,
                ];
            }

            $nextVersionNumber = (int) $locked->latest_version_number + 1;
            $brandedCount = count(array_filter($items, static fn (array $item): bool => $item['is_branded']));
            $unbrandedCount = count($items) - $brandedCount;
            $changeSummary = $this->cleanNullableString($data['change_summary'] ?? null, 255)
                ?? $this->describeDiff($previousVersion, $previousByKey, $locale, $items, $nextVersionNumber);

            $project = Project::withTrashed()->whereKey($locked->project_id)->firstOrFail();

            $newVersion = AiVisibilityQuestionSetVersion::query()->create([
                'tenant_id' => $locked->tenant_id,
                'project_id' => $locked->project_id,
                'question_set_id' => $locked->id,
                'version_number' => $nextVersionNumber,
                'locale' => $locale,
                'question_count' => count($items),
                'branded_count' => $brandedCount,
                'unbranded_count' => $unbrandedCount,
                'content_hash' => $contentHash,
                'change_summary' => $changeSummary,
                'created_by' => $userId,
            ]);

            $this->insertVersionItems($project, $locked, $newVersion, $items);

            $locked->update([
                'name' => $name,
                'description' => $description,
                'locale' => $locale,
                'current_version_id' => $newVersion->id,
                'latest_version_number' => $nextVersionNumber,
                'updated_by' => $userId,
            ]);

            return [
                'question_set' => $locked->fresh(),
                'version' => $newVersion->load('items'),
                'version_created' => true,
            ];
        });
    }

    /**
     * 为候选问题提供草稿分层建议（不落库，须经用户人工确认后保存）。
     *
     * @param  list<array{question: string, cluster: ?string, priority: ?string}>  $suggestions
     * @return list<array<string, mixed>>
     */
    public function enrichSuggestions(Project $project, array $suggestions): array
    {
        $brandTerms = $this->brandTerms($project);

        return array_map(function (array $entry) use ($brandTerms): array {
            $question = (string) ($entry['question'] ?? '');
            $cluster = $entry['cluster'] ?? null;
            $rawPriority = strtoupper(trim((string) ($entry['priority'] ?? 'P1')));
            $priority = in_array($rawPriority, AiVisibilityQuestionSetItem::PRIORITIES, true) ? $rawPriority : 'P1';
            $isBranded = $this->containsAnyTerm($question, $brandTerms);

            return [
                'question' => $question,
                'cluster' => $cluster,
                'priority' => $priority,
                'suggested_is_branded' => $isBranded,
                'suggested_brand_type' => $isBranded ? 'branded' : 'unbranded',
                'suggested_intent_tier' => $this->inferIntentTier($question, (string) ($cluster ?? '')),
            ];
        }, $suggestions);
    }

    /**
     * @return list<string>
     */
    public function brandTerms(Project $project): array
    {
        $terms = [];
        $primary = trim((string) ($project->brand_name ?? ''));
        if ($primary !== '') {
            $terms[] = $primary;
        }
        $aliases = data_get($project->settings, 'brand_aliases', []);
        if (is_array($aliases)) {
            foreach ($aliases as $alias) {
                if (is_string($alias) && trim($alias) !== '') {
                    $terms[] = trim($alias);
                }
            }
        }

        return array_values(array_unique($terms));
    }

    /**
     * @param  array<int, mixed>  $rawItems
     * @param  array<string, AiVisibilityQuestionSetItem>  $previousByQuestion
     * @return list<array{
     *   sort_order: int,
     *   item_key: string,
     *   question: string,
     *   is_branded: bool,
     *   intent_tier: string,
     *   priority: string,
     *   source_cluster: ?string
     * }>
     */
    private function normalizeItems(array $rawItems, array $previousByQuestion): array
    {
        $maxQuestions = $this->config->maxCohortQuestions();
        if ($rawItems === [] || count($rawItems) > $maxQuestions) {
            throw ValidationException::withMessages([
                'items' => '固定问集需包含 1 至 '.$maxQuestions.' 条核心问题。',
            ]);
        }

        $normalized = [];
        $seenQuestions = [];
        $usedKeys = [];

        foreach (array_values($rawItems) as $index => $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages([
                    "items.$index" => '问项格式无效。',
                ]);
            }

            $question = trim((string) ($raw['question'] ?? ''));
            if ($question === '') {
                throw ValidationException::withMessages([
                    "items.$index.question" => '问题内容不能为空。',
                ]);
            }
            if (mb_strlen($question) > 500) {
                throw ValidationException::withMessages([
                    "items.$index.question" => '单条问题不能超过 500 个字符。',
                ]);
            }
            if (isset($seenQuestions[$question])) {
                throw ValidationException::withMessages([
                    "items.$index.question" => '同一固定问集中不能包含重复问题。',
                ]);
            }
            $seenQuestions[$question] = true;

            $isBranded = $this->resolveIsBranded($raw, $index);
            $intentTier = strtolower(trim((string) ($raw['intent_tier'] ?? '')));
            if (! in_array($intentTier, AiVisibilityQuestionSetItem::INTENT_TIERS, true)) {
                throw ValidationException::withMessages([
                    "items.$index.intent_tier" => '意图分层必须为 research、comparison 或 purchase。',
                ]);
            }

            $priority = strtoupper(trim((string) ($raw['priority'] ?? 'P1')));
            if ($priority === '') {
                $priority = 'P1';
            }
            if (! in_array($priority, AiVisibilityQuestionSetItem::PRIORITIES, true)) {
                throw ValidationException::withMessages([
                    "items.$index.priority" => '优先级必须为 P0、P1 或 P2。',
                ]);
            }

            $requestedKey = isset($raw['item_key']) ? trim((string) $raw['item_key']) : '';
            if ($requestedKey !== '') {
                if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $requestedKey) !== 1) {
                    throw ValidationException::withMessages([
                        "items.$index.item_key" => 'item_key 仅支持字母、数字、下划线与短横线（最长 64 字符）。',
                    ]);
                }
                if (isset($usedKeys[$requestedKey])) {
                    throw ValidationException::withMessages([
                        "items.$index.item_key" => '同一版本内 item_key 不能重复。',
                    ]);
                }
                $itemKey = $requestedKey;
            } elseif (isset($previousByQuestion[$question]) && ! isset($usedKeys[$previousByQuestion[$question]->item_key])) {
                $itemKey = $previousByQuestion[$question]->item_key;
            } else {
                do {
                    $itemKey = 'q_'.bin2hex(random_bytes(6));
                } while (isset($usedKeys[$itemKey]));
            }
            $usedKeys[$itemKey] = true;

            $normalized[] = [
                'sort_order' => $index,
                'item_key' => $itemKey,
                'question' => $question,
                'is_branded' => $isBranded,
                'intent_tier' => $intentTier,
                'priority' => $priority,
                'source_cluster' => $this->cleanNullableString($raw['source_cluster'] ?? ($raw['cluster'] ?? null), 120),
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function resolveIsBranded(array $raw, int $index): bool
    {
        $hasBool = array_key_exists('is_branded', $raw) && $raw['is_branded'] !== null && $raw['is_branded'] !== '';
        $hasType = array_key_exists('brand_type', $raw) && $raw['brand_type'] !== null && $raw['brand_type'] !== '';

        if (! $hasBool && ! $hasType) {
            throw ValidationException::withMessages([
                "items.$index.is_branded" => '必须明确标注问题是否含品牌提示词（branded / unbranded）。',
            ]);
        }

        $fromBool = null;
        if ($hasBool) {
            $parsed = filter_var($raw['is_branded'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($parsed === null) {
                throw ValidationException::withMessages([
                    "items.$index.is_branded" => 'is_branded 必须为布尔值。',
                ]);
            }
            $fromBool = $parsed;
        }

        $fromType = null;
        if ($hasType) {
            $brandType = strtolower(trim((string) $raw['brand_type']));
            if (! in_array($brandType, AiVisibilityQuestionSetItem::BRAND_TYPES, true)) {
                throw ValidationException::withMessages([
                    "items.$index.brand_type" => 'brand_type 必须为 branded 或 unbranded。',
                ]);
            }
            $fromType = $brandType === 'branded';
        }

        if ($fromBool !== null && $fromType !== null && $fromBool !== $fromType) {
            throw ValidationException::withMessages([
                "items.$index.brand_type" => 'is_branded 与 brand_type 取值冲突。',
            ]);
        }

        return $fromBool ?? $fromType;
    }

    private function normalizeLocale(mixed $raw): string
    {
        $locale = trim((string) ($raw ?? ''));
        if ($locale === '') {
            return AiVisibilityQuestionSet::DEFAULT_LOCALE;
        }
        if (preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,2}$/', $locale) !== 1) {
            throw ValidationException::withMessages([
                'locale' => '语言/地区标识格式无效（示例：zh-CN、en-US）。',
            ]);
        }

        return $locale;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function computeContentHash(string $locale, array $items): string
    {
        $canonical = [
            'locale' => $locale,
            'items' => array_map(static fn (array $item): array => [
                'sort_order' => $item['sort_order'],
                'item_key' => $item['item_key'],
                'question' => $item['question'],
                'is_branded' => $item['is_branded'],
                'intent_tier' => $item['intent_tier'],
                'priority' => $item['priority'],
            ], $items),
        ];

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function insertVersionItems(
        Project $project,
        AiVisibilityQuestionSet $questionSet,
        AiVisibilityQuestionSetVersion $version,
        array $items,
    ): void {
        foreach ($items as $item) {
            AiVisibilityQuestionSetItem::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'question_set_id' => $questionSet->id,
                'question_set_version_id' => $version->id,
                'sort_order' => $item['sort_order'],
                'item_key' => $item['item_key'],
                'question' => $item['question'],
                'is_branded' => $item['is_branded'],
                'intent_tier' => $item['intent_tier'],
                'priority' => $item['priority'],
                'source_cluster' => $item['source_cluster'],
            ]);
        }
    }

    /**
     * @param  array<string, AiVisibilityQuestionSetItem>  $previousByKey
     * @param  list<array<string, mixed>>  $nextItems
     */
    private function describeDiff(
        AiVisibilityQuestionSetVersion $previousVersion,
        array $previousByKey,
        string $nextLocale,
        array $nextItems,
        int $nextVersionNumber,
    ): string {
        $added = 0;
        $modified = 0;
        $seenKeys = [];

        foreach ($nextItems as $item) {
            $key = $item['item_key'];
            $seenKeys[$key] = true;
            if (! isset($previousByKey[$key])) {
                $added++;

                continue;
            }
            $prev = $previousByKey[$key];
            if (
                $prev->question !== $item['question']
                || (bool) $prev->is_branded !== $item['is_branded']
                || $prev->intent_tier !== $item['intent_tier']
                || $prev->priority !== $item['priority']
                || (int) $prev->sort_order !== $item['sort_order']
            ) {
                $modified++;
            }
        }

        $removed = 0;
        foreach ($previousByKey as $oldKey => $_) {
            if (! isset($seenKeys[$oldKey])) {
                $removed++;
            }
        }

        $parts = [];
        if ($previousVersion->locale !== $nextLocale) {
            $parts[] = '语言 '.$previousVersion->locale.' → '.$nextLocale;
        }
        if ($added > 0) {
            $parts[] = '新增 '.$added.' 题';
        }
        if ($modified > 0) {
            $parts[] = '调整 '.$modified.' 题';
        }
        if ($removed > 0) {
            $parts[] = '移除 '.$removed.' 题';
        }

        return '升至 v'.$nextVersionNumber.'（'.($parts !== [] ? implode('、', $parts) : '问集调整').'）';
    }

    /**
     * @param  list<string>  $terms
     */
    private function containsAnyTerm(string $text, array $terms): bool
    {
        foreach ($terms as $term) {
            if ($term !== '' && mb_stripos($text, $term) !== false) {
                return true;
            }
        }

        return false;
    }

    private function inferIntentTier(string $question, string $cluster): string
    {
        $combined = $question.' '.$cluster;
        if (preg_match('/对比|相比|还是|区别|差异|优缺点|哪家好|vs/iu', $combined) === 1) {
            return AiVisibilityQuestionSetItem::INTENT_COMPARISON;
        }
        if (preg_match('/推荐|多少钱|报价|价格|费用|收费|怎么选|选购|值得买|服务商|供应商|合作|购买/iu', $combined) === 1) {
            return AiVisibilityQuestionSetItem::INTENT_PURCHASE;
        }

        return AiVisibilityQuestionSetItem::INTENT_RESEARCH;
    }

    private function cleanNullableString(mixed $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, $maxLength);
    }
}
