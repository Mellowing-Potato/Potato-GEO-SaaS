<?php

namespace App\Services\Reports;

use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Project;
use App\Services\Geo\AiVisibility\AiVisibilityConfigurationResolver;
use App\Services\Geo\AiVisibility\AiVisibilityEntityConfigService;
use App\Support\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * GEO-01：同问题跨引擎并排对比只读聚合服务。
 *
 * 红线契约：
 *  1. 零额外模型调用，严格隔离当前租户与当前项目；
 *  2. 明确声明「供应商联网 API 采样，非消费端 App 真实排名，无跨引擎综合评分」，composite_score 恒为 null；
 *  3. 各引擎独立汇报模型、协议版本、完成时间、语言、是否实际搜索、检索参考 vs 正文引用数量与异常原因；
 *  4. 失败、待核对（未知）、未触发搜索、空回答均诚实单列，绝不伪造品牌未提及或混算综合总分。
 */
final class AiVisibilityComparisonService
{
    public const SAMPLING_DISCLAIMER = '供应商联网 API 采样，非消费端 App 真实排名，无跨引擎综合评分';

    private const EXCERPT_MAX_CHARS = 240;

    public function __construct(
        private readonly AiVisibilityEntityConfigService $entityConfigService,
        private readonly AiVisibilityConfigurationResolver $config,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function compare(
        Project $project,
        ?string $comparisonGroupId = null,
        ?int $questionSetVersionId = null,
        ?string $batchId = null,
    ): array {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }

        $cleanGroupId = $comparisonGroupId !== null ? trim($comparisonGroupId) : '';
        $cleanBatchId = $batchId !== null ? trim($batchId) : '';

        if ($questionSetVersionId !== null && $questionSetVersionId > 0) {
            $versionExists = AiVisibilityQuestionSetVersion::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereKey($questionSetVersionId)
                ->exists();
            if (! $versionExists) {
                throw ValidationException::withMessages([
                    'question_set_version_id' => '所选固定问集版本不存在或不属于当前项目。',
                ]);
            }
        }

        $availableGroups = $this->recentComparisonGroups($project);

        $selectedGroupId = $cleanGroupId !== '' ? $cleanGroupId : null;
        if ($selectedGroupId === null && $cleanBatchId === '' && ($questionSetVersionId === null || $questionSetVersionId < 1)) {
            $selectedGroupId = $availableGroups[0]['comparison_group_id'] ?? null;
        }

        $query = AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderBy('question_index')
            ->orderBy('id');

        if ($selectedGroupId !== null) {
            $query->where(static function ($q) use ($selectedGroupId): void {
                $q->where('comparison_group_id', $selectedGroupId)
                    ->orWhere(static function ($fallback) use ($selectedGroupId): void {
                        $fallback->whereNull('comparison_group_id')
                            ->where('batch_id', $selectedGroupId);
                    });
            });
        } elseif ($cleanBatchId !== '') {
            $query->where('batch_id', $cleanBatchId);
        } elseif ($questionSetVersionId !== null && $questionSetVersionId > 0) {
            $query->where('question_set_version_id', $questionSetVersionId);
        }

        $runs = $selectedGroupId === null && $cleanBatchId === '' && ($questionSetVersionId === null || $questionSetVersionId < 1)
            ? collect()
            : $query->get();

        // 若调用方显式指定了 comparison_group_id 或 batch_id 但当前项目下无匹配记录，严格返回 404 防跨项目探测。
        if (($cleanGroupId !== '' || $cleanBatchId !== '') && $runs->isEmpty()) {
            abort(404);
        }

        $entityConfig = $this->entityConfigService->resolve($project);
        $brandTerms = array_values(array_unique(array_filter([
            trim((string) ($entityConfig['brand_name'] ?? '')),
            ...(is_array($entityConfig['brand_aliases'] ?? null) ? $entityConfig['brand_aliases'] : []),
        ], static fn (mixed $t): bool => is_string($t) && trim($t) !== '')));

        $competitorMap = [];
        foreach ($entityConfig['competitors'] ?? [] as $comp) {
            if (! is_array($comp) || trim((string) ($comp['name'] ?? '')) === '') {
                continue;
            }
            $terms = array_values(array_unique(array_filter([
                trim((string) $comp['name']),
                ...(is_array($comp['aliases'] ?? null) ? $comp['aliases'] : []),
            ], static fn (mixed $t): bool => is_string($t) && trim($t) !== '')));
            $competitorMap[(string) $comp['name']] = $terms;
        }

        if ($runs->isEmpty()) {
            return [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'brand_name' => $entityConfig['brand_name'] ?? $project->brand_name,
                'sampling_disclaimer' => self::SAMPLING_DISCLAIMER,
                'composite_score' => null,
                'selected_comparison_group_id' => $selectedGroupId,
                'selected_question_set_version_id' => $questionSetVersionId,
                'available_groups' => $availableGroups,
                'engines' => [],
                'questions' => [],
            ];
        }

        $runIds = $runs->pluck('id')->all();
        $sourcesByRun = AiVisibilitySource::query()
            ->where('tenant_id', $project->tenant_id)
            ->whereIn('run_id', $runIds)
            ->orderBy('rank')
            ->orderBy('id')
            ->get()
            ->groupBy('run_id');

        $versionId = $questionSetVersionId ?? $runs->pluck('question_set_version_id')->filter()->first();
        $version = $versionId
            ? AiVisibilityQuestionSetVersion::query()
                ->with('items')
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->find($versionId)
            : null;
        $set = $version
            ? AiVisibilityQuestionSet::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->find($version->question_set_id)
            : null;

        $enginesMap = [];
        $questionsMap = [];

        if ($version !== null) {
            foreach ($version->items->sortBy('sort_order') as $item) {
                $qKey = 'item:'.$item->item_key;
                $questionsMap[$qKey] = [
                    'question_key' => $item->item_key,
                    'question' => $item->question,
                    'is_branded' => (bool) $item->is_branded,
                    'brand_type' => $item->is_branded ? 'branded' : 'unbranded',
                    'intent_tier' => $item->intent_tier,
                    'by_engine' => [],
                ];
            }
        }

        foreach ($runs as $run) {
            /** @var AiVisibilityRun $run */
            $engineKey = $this->engineKeyOf($run);
            $provider = (string) ($run->provider ?: 'volces');

            if (! isset($enginesMap[$engineKey])) {
                $enginesMap[$engineKey] = [
                    'engine_key' => $engineKey,
                    'engine_label' => $run->engine_label ?: ($this->config->providerLabel($provider).' · '.$run->model),
                    'visibility_connection_id' => $run->visibility_connection_id,
                    'provider' => $provider,
                    'provider_name' => $this->config->providerLabel($provider),
                    'model' => (string) $run->model,
                    'protocol_version' => $run->protocol_version ?: $this->config->defaultProtocolVersion($provider),
                    'locale' => $run->locale ?: ($version?->locale ?? 'zh-CN'),
                    'config_version' => $run->config_version,
                    'planned_count' => 0,
                    'qualified_completed_count' => 0,
                    'no_search_count' => 0,
                    'empty_answer_count' => 0,
                    'failed_count' => 0,
                    'unknown_count' => 0,
                    'in_progress_count' => 0,
                ];
            }

            $evaluated = $this->evaluateRunForComparison(
                run: $run,
                runSources: $sourcesByRun->get($run->id, collect()),
                brandTerms: $brandTerms,
                competitorMap: $competitorMap,
            );

            $enginesMap[$engineKey]['planned_count']++;
            match ($evaluated['outcome']) {
                'qualified' => $enginesMap[$engineKey]['qualified_completed_count']++,
                'no_search' => $enginesMap[$engineKey]['no_search_count']++,
                'empty_answer' => $enginesMap[$engineKey]['empty_answer_count']++,
                'unknown' => $enginesMap[$engineKey]['unknown_count']++,
                'in_progress' => $enginesMap[$engineKey]['in_progress_count']++,
                default => $enginesMap[$engineKey]['failed_count']++,
            };

            $qKey = $run->question_item_key !== null && $run->question_item_key !== ''
                ? 'item:'.$run->question_item_key
                : 'text:'.md5((string) $run->question);

            if (! isset($questionsMap[$qKey])) {
                $questionsMap[$qKey] = [
                    'question_key' => $run->question_item_key ?: substr(md5((string) $run->question), 0, 12),
                    'question' => (string) $run->question,
                    'is_branded' => $run->is_branded,
                    'brand_type' => $run->is_branded === null ? null : ($run->is_branded ? 'branded' : 'unbranded'),
                    'intent_tier' => $run->intent_tier,
                    'by_engine' => [],
                ];
            }

            $questionsMap[$qKey]['by_engine'][$engineKey][] = $evaluated;
        }

        $engines = array_values($enginesMap);
        $questionCards = [];

        foreach ($questionsMap as $qEntry) {
            if ($qEntry['by_engine'] === []) {
                continue;
            }
            $cells = [];
            foreach ($engines as $engineMeta) {
                $eKey = $engineMeta['engine_key'];
                $samples = $qEntry['by_engine'][$eKey] ?? [];
                $primary = $samples !== [] ? end($samples) : null;

                $cells[] = [
                    'engine_key' => $eKey,
                    'engine_label' => $engineMeta['engine_label'],
                    'visibility_connection_id' => $engineMeta['visibility_connection_id'],
                    'provider' => $engineMeta['provider'],
                    'provider_name' => $engineMeta['provider_name'],
                    'model' => $primary['model'] ?? $engineMeta['model'],
                    'protocol_version' => $primary['protocol_version'] ?? $engineMeta['protocol_version'],
                    'locale' => $primary['locale'] ?? $engineMeta['locale'],
                    'config_version' => $primary['config_version'] ?? $engineMeta['config_version'],
                    'sample_count' => count($samples),
                    'run_id' => $primary['run_id'] ?? null,
                    'status' => $primary['status'] ?? 'not_sampled',
                    'outcome' => $primary['outcome'] ?? 'not_sampled',
                    'qualified_completed' => $primary['qualified_completed'] ?? false,
                    'search_performed' => $primary['search_performed'] ?? null,
                    'search_call_count' => $primary['search_call_count'] ?? 0,
                    'completed_at' => $primary['completed_at'] ?? null,
                    'answer_excerpt' => $primary['answer_excerpt'] ?? null,
                    'brand_mentioned' => $primary['brand_mentioned'] ?? null,
                    'matched_brand_terms' => $primary['matched_brand_terms'] ?? [],
                    'competitors_mentioned' => $primary['competitors_mentioned'] ?? [],
                    'retrieval_source_count' => $primary['retrieval_source_count'] ?? 0,
                    'answer_citation_count' => $primary['answer_citation_count'] ?? 0,
                    'citation_status' => $primary['citation_status'] ?? 'not_qualified',
                    'failure_category' => $primary['failure_category'] ?? null,
                    'search_queries' => $primary['search_queries'] ?? [],
                    'missing_reason' => $primary['missing_reason'] ?? ($primary === null ? '该引擎未参与此题采样' : null),
                    'samples' => array_values($samples),
                ];
            }

            $questionCards[] = [
                'question_key' => $qEntry['question_key'],
                'question' => $qEntry['question'],
                'is_branded' => $qEntry['is_branded'],
                'brand_type' => $qEntry['brand_type'],
                'intent_tier' => $qEntry['intent_tier'],
                'cells' => $cells,
            ];
        }

        return [
            'project_id' => $project->id,
            'project_name' => $project->name,
            'brand_name' => $entityConfig['brand_name'] ?? $project->brand_name,
            'brand_evaluated' => $brandTerms !== [],
            'sampling_disclaimer' => self::SAMPLING_DISCLAIMER,
            'composite_score' => null,
            'selected_comparison_group_id' => $selectedGroupId ?? ($runs->first()?->comparison_group_id ?: $runs->first()?->batch_id),
            'selected_question_set_version_id' => $version?->id,
            'question_set' => $version ? [
                'question_set_id' => $version->question_set_id,
                'question_set_name' => $set?->name ?? ('固定问集 #'.$version->question_set_id),
                'question_set_version_id' => $version->id,
                'version_number' => $version->version_number,
                'locale' => $version->locale,
            ] : null,
            'available_groups' => $availableGroups,
            'engines' => $engines,
            'questions' => $questionCards,
        ];
    }

    /**
     * @param  Collection<int, AiVisibilitySource>  $runSources
     * @param  list<string>  $brandTerms
     * @param  array<string, list<string>>  $competitorMap
     * @return array<string, mixed>
     */
    private function evaluateRunForComparison(
        AiVisibilityRun $run,
        Collection $runSources,
        array $brandTerms,
        array $competitorMap,
    ): array {
        $provider = (string) ($run->provider ?: 'volces');
        $protocolVersion = $run->protocol_version ?: $this->config->defaultProtocolVersion($provider);
        $locale = $run->locale ?: 'zh-CN';
        $answerText = (string) ($run->answer_text ?? '');
        $metadata = is_array($run->metadata) ? $run->metadata : [];

        $searchPerformed = $this->resolveSearchPerformed($run, $runSources, $metadata);
        $outcome = $this->classifyOutcome($run, $answerText, $searchPerformed);
        $qualified = $outcome === 'qualified';

        $retrievalUrls = [];
        foreach ($runSources as $src) {
            $key = $this->canonicalUrlKey((string) $src->url);
            if ($key !== null) {
                $retrievalUrls[$key] = $src;
            }
        }
        $retrievalCount = count($retrievalUrls);

        [$answerCitationCount, $citationStatus] = $qualified
            ? $this->countVerifiedAnswerCitations($answerText, $metadata, $retrievalUrls)
            : [0, 'not_qualified'];

        $matchedBrandTerms = [];
        $competitorsMentioned = [];
        if ($qualified) {
            foreach ($brandTerms as $term) {
                if (mb_stripos($answerText, $term) !== false) {
                    $matchedBrandTerms[] = $term;
                }
            }
            foreach ($competitorMap as $compName => $terms) {
                foreach ($terms as $term) {
                    if (mb_stripos($answerText, $term) !== false) {
                        $competitorsMentioned[] = $compName;
                        break;
                    }
                }
            }
        }

        $missingReason = match ($outcome) {
            'qualified' => null,
            'in_progress' => $run->status === AiVisibilityRun::STATUS_PENDING ? '排队等待执行' : '正在联网采样中',
            'unknown' => $run->error_message ?: '上游响应中断，结果待核对（可通过回执 GET 恢复，绝不自动重发）',
            'no_search' => '上游模型本次未触发实际联网搜索（search_performed=false），不计入合格联网样本',
            'empty_answer' => $run->error_message ?: '上游返回空回答，不计入合格联网样本',
            default => $run->error_message ?: '上游请求失败',
        };

        return [
            'run_id' => $run->id,
            'sample_no' => $run->sample_no ?? 1,
            'model' => (string) $run->model,
            'protocol_version' => $protocolVersion,
            'locale' => $locale,
            'config_version' => $run->config_version,
            'status' => $run->status,
            'outcome' => $outcome,
            'qualified_completed' => $qualified,
            'search_performed' => $searchPerformed,
            'search_call_count' => (int) $run->search_call_count,
            'completed_at' => optional($run->completed_at)?->toIso8601String(),
            'answer_excerpt' => $qualified ? $this->truncateExcerpt($answerText) : null,
            'brand_mentioned' => ($qualified && $brandTerms !== []) ? ($matchedBrandTerms !== []) : null,
            'matched_brand_terms' => $matchedBrandTerms,
            'competitors_mentioned' => $competitorsMentioned,
            'retrieval_source_count' => $retrievalCount,
            'answer_citation_count' => $answerCitationCount,
            'citation_status' => $citationStatus,
            'failure_category' => $metadata['failure_category'] ?? null,
            'search_queries' => $run->searchQueries(),
            'missing_reason' => $missingReason,
        ];
    }

    /**
     * @param  Collection<int, AiVisibilitySource>  $runSources
     * @param  array<string, mixed>  $metadata
     */
    private function resolveSearchPerformed(
        AiVisibilityRun $run,
        Collection $runSources,
        array $metadata,
    ): bool {
        if ($run->search_performed !== null) {
            return (bool) $run->search_performed;
        }
        if (array_key_exists('search_performed', $metadata) && is_bool($metadata['search_performed'])) {
            return $metadata['search_performed'];
        }

        return (int) $run->search_call_count > 0
            || $run->searchQueries() !== []
            || $runSources->isNotEmpty();
    }

    private function classifyOutcome(AiVisibilityRun $run, string $answerText, bool $searchPerformed): string
    {
        if (in_array($run->status, [AiVisibilityRun::STATUS_PENDING, AiVisibilityRun::STATUS_RUNNING], true)) {
            return 'in_progress';
        }
        if ($run->status === AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED) {
            return 'unknown';
        }
        $failureCategory = is_array($run->metadata) ? ($run->metadata['failure_category'] ?? null) : null;
        if ($failureCategory === 'search_not_performed') {
            return 'no_search';
        }
        if ($failureCategory === 'empty_answer') {
            return 'empty_answer';
        }
        if ($run->status !== AiVisibilityRun::STATUS_COMPLETED) {
            return 'failed';
        }
        if (trim($answerText) === '') {
            return 'empty_answer';
        }
        if (! $searchPerformed) {
            return 'no_search';
        }

        return 'qualified';
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, AiVisibilitySource>  $retrievalUrls
     * @return array{0: int, 1: string}
     */
    private function countVerifiedAnswerCitations(
        string $answerText,
        array $metadata,
        array $retrievalUrls,
    ): array {
        $citedKeys = [];

        if (preg_match_all('/https?:\/\/[^\s<>"\'`\x{3000}]+/iu', $answerText, $matches) > 0) {
            foreach ($matches[0] as $rawUrl) {
                $cleaned = rtrim($rawUrl, ".,;:!?)]}>\"'，。；：！？）】》」』");
                $key = $this->canonicalUrlKey($cleaned);
                if ($key !== null) {
                    $citedKeys[$key] = true;
                }
            }
        }

        $byteLen = strlen($answerText);
        foreach ($retrievalUrls as $key => $src) {
            $srcMeta = is_array($src->metadata) ? $src->metadata : [];
            $hasSpan = isset($srcMeta['start_index'], $srcMeta['end_index'])
                && is_int($srcMeta['start_index'])
                && is_int($srcMeta['end_index'])
                && $srcMeta['start_index'] >= 0
                && $srcMeta['end_index'] > $srcMeta['start_index']
                && $srcMeta['end_index'] <= $byteLen;
            if ($hasSpan || ($srcMeta['inline_cited'] ?? null) === true) {
                $citedKeys[$key] = true;
            }
        }

        if (is_array($metadata['answer_citations'] ?? null)) {
            foreach ($metadata['answer_citations'] as $cit) {
                if (! is_array($cit)) {
                    continue;
                }
                $key = $this->canonicalUrlKey((string) ($cit['url'] ?? ''));
                if ($key !== null) {
                    $citedKeys[$key] = true;
                }
            }
        }

        $count = count($citedKeys);
        $stripped = preg_replace('/\[[^\]]*\]\(\s*https?:\/\/[^\s)]+\s*\)/iu', ' ', $answerText) ?? $answerText;
        $hasOrphanMarkers = preg_match('/\[\d{1,3}\]/u', $stripped) === 1;
        $structured = ($metadata['structured_citations_supported'] ?? false) === true;

        if ($count === 0) {
            if ($hasOrphanMarkers || ($retrievalUrls !== [] && ! $structured)) {
                return [0, 'unverifiable'];
            }

            return [0, 'verified_none'];
        }

        return [$count, 'verified'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentComparisonGroups(Project $project): array
    {
        $recentRuns = AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get([
                'id',
                'batch_id',
                'comparison_group_id',
                'question_set_version_id',
                'visibility_connection_id',
                'engine_key',
                'engine_label',
                'provider',
                'model',
                'created_at',
            ]);

        if ($recentRuns->isEmpty()) {
            return [];
        }

        $grouped = $recentRuns->groupBy(static fn (AiVisibilityRun $run): string => (string) ($run->comparison_group_id ?: $run->batch_id));
        $versionIds = $recentRuns->pluck('question_set_version_id')->filter()->unique()->values()->all();
        $versions = $versionIds !== []
            ? AiVisibilityQuestionSetVersion::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereIn('id', $versionIds)
                ->get()
                ->keyBy('id')
            : collect();

        $out = [];
        foreach ($grouped->take(15) as $groupId => $groupRuns) {
            /** @var Collection<int, AiVisibilityRun> $groupRuns */
            $first = $groupRuns->first();
            $version = $first->question_set_version_id ? $versions->get($first->question_set_version_id) : null;
            $engines = $groupRuns
                ->map(fn (AiVisibilityRun $r): string => $r->engine_label ?: ($this->config->providerLabel((string) $r->provider).' · '.$r->model))
                ->unique()
                ->values()
                ->all();

            $out[] = [
                'comparison_group_id' => (string) $groupId,
                'batch_id' => (string) $first->batch_id,
                'created_at' => optional($first->created_at)?->toIso8601String(),
                'question_set_version_id' => $first->question_set_version_id,
                'version_number' => $version?->version_number,
                'engine_count' => count($engines),
                'engines' => $engines,
                'run_count' => $groupRuns->count(),
            ];
        }

        return $out;
    }

    private function engineKeyOf(AiVisibilityRun $run): string
    {
        if (is_string($run->engine_key) && trim($run->engine_key) !== '') {
            return trim($run->engine_key);
        }
        if ($run->visibility_connection_id !== null) {
            return 'conn:'.$run->visibility_connection_id;
        }

        return ((string) ($run->provider ?: 'volces')).':'.((string) $run->model);
    }

    private function canonicalUrlKey(string $rawUrl): ?string
    {
        $url = trim($rawUrl);
        if ($url === '') {
            return null;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host'])) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = (string) ($parts['path'] ?? '');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return $scheme.'://'.$host.$port.$path.$query;
    }

    private function truncateExcerpt(string $text): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
        if (mb_strlen($collapsed) <= self::EXCERPT_MAX_CHARS) {
            return $collapsed;
        }

        return mb_substr($collapsed, 0, self::EXCERPT_MAX_CHARS).'…';
    }
}
