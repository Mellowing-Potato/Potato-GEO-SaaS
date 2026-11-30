<?php

namespace App\Services\Reports;

use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Project;
use App\Services\Geo\AiVisibility\AiVisibilityEntityConfigService;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * GEO-02：竞品声量（Share of Voice）与高频信源挖掘（Citation Mining）确定性分析服务。
 *
 * 红线契约：
 *  1. 零额外模型调用：仅对本项目已入库的监测回答与来源做确定性规则统计；
 *  2. 同口径切分：严格按 (question_set_version_id, config_version) 或单批 batch_id 切分，
 *     严禁跨问集版本或跨模型配置混算平均；branded 与 unbranded 严格分列；
 *  3. 分母保护：仅 status=completed、正文非空且实际执行联网搜索的运行进入合格分析分母；
 *     失败、未知/待核对、未执行搜索、空回答分别单列计数，绝不混入分母充当“品牌未提及”；
 *  4. SOV 反误导：同回答内同一实体出现多次只计 1 次命中；总命中分母为 0 时返回 null（无样本），
 *     绝不伪装成 0% 市占率，并显式标注「样本回答声量，非市场份额」；
 *  5. 正文引用 vs 检索参考严格分离：仅当回答正文含可明确对齐的显式 URL 或上游结构化引文锚点时
 *     计入 answer_citations；仅有孤立 [1] 编号或仅有 sources 列表均标为 unverifiable，绝不臆造映射。
 */
final class AiVisibilitySovCitationService
{
    private const MAX_EVIDENCE_PER_ITEM = 10;

    private const EXCERPT_MAX_CHARS = 180;

    public function __construct(
        private readonly AiVisibilityEntityConfigService $entityConfigService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function analyze(
        Project $project,
        ?int $questionSetId = null,
        ?int $questionSetVersionId = null,
        ?string $configVersion = null,
        ?string $batchId = null,
    ): array {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }

        $entityConfig = $this->entityConfigService->resolve($project);
        $entities = $this->buildEntityDescriptors($entityConfig);

        $baseQuery = AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $cleanBatchId = $batchId !== null ? trim($batchId) : '';
        $cleanConfigVersion = $configVersion !== null ? trim($configVersion) : '';

        $unversionedCount = (clone $baseQuery)
            ->where(static function (Builder $q): void {
                $q->whereNull('question_set_version_id')
                    ->orWhereNull('config_version');
            })
            ->count();

        if ($cleanBatchId !== '') {
            $batchQuery = (clone $baseQuery)->where('batch_id', $cleanBatchId);
            if ($questionSetId !== null && $questionSetId > 0) {
                $batchQuery->where('question_set_id', $questionSetId);
            }
            if ($questionSetVersionId !== null && $questionSetVersionId > 0) {
                $batchQuery->where('question_set_version_id', $questionSetVersionId);
            }
            if ($cleanConfigVersion !== '') {
                $batchQuery->where('config_version', $cleanConfigVersion);
            }

            $runs = $batchQuery->get();
        } else {
            $cohortQuery = (clone $baseQuery)
                ->whereNotNull('question_set_version_id')
                ->whereNotNull('config_version');

            if ($questionSetId !== null && $questionSetId > 0) {
                $cohortQuery->where('question_set_id', $questionSetId);
            }
            if ($questionSetVersionId !== null && $questionSetVersionId > 0) {
                $cohortQuery->where('question_set_version_id', $questionSetVersionId);
            }
            if ($cleanConfigVersion !== '') {
                $cohortQuery->where('config_version', $cleanConfigVersion);
            }

            $runs = $cohortQuery->get();
        }

        if ($runs->isEmpty()) {
            return [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'entity_config' => $entityConfig,
                'scope_disclaimer' => '样本回答声量（SOV），仅统计本项目已采集联网回答中的提及占比，非市场份额。',
                'filtered_batch_id' => $cleanBatchId !== '' ? $cleanBatchId : null,
                'unversioned_runs_count' => $unversionedCount,
                'cohorts' => [],
            ];
        }

        $runIds = $runs->pluck('id')->all();

        // 双表显式校验 tenant_id + run_id 归属，防止任何异常跨租户/跨项目信源串入统计。
        $sourcesByRun = AiVisibilitySource::query()
            ->where('tenant_id', $project->tenant_id)
            ->whereIn('run_id', $runIds)
            ->orderBy('rank')
            ->orderBy('id')
            ->get()
            ->groupBy('run_id');

        $versionIds = $runs->pluck('question_set_version_id')->filter()->unique()->values()->all();
        $setIds = $runs->pluck('question_set_id')->filter()->unique()->values()->all();

        $versions = $versionIds !== []
            ? AiVisibilityQuestionSetVersion::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereIn('id', $versionIds)
                ->get()
                ->keyBy('id')
            : collect();

        $sets = $setIds !== []
            ? AiVisibilityQuestionSet::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereIn('id', $setIds)
                ->get()
                ->keyBy('id')
            : collect();

        // 即使单批查看，也按 (question_set_version_id, config_version) 切组，严防异常混合批次跨版本混算。
        $grouped = $runs->groupBy(static function (AiVisibilityRun $run): string {
            if ($run->question_set_version_id === null || $run->config_version === null) {
                return 'unversioned|'.$run->batch_id;
            }

            return $run->question_set_version_id.'|'.$run->config_version;
        });

        $cohorts = [];
        foreach ($grouped as $cohortRuns) {
            /** @var Collection<int, AiVisibilityRun> $cohortRuns */
            $latestRun = $cohortRuns->first();
            $isVersioned = $latestRun->question_set_version_id !== null && $latestRun->config_version !== null;
            $version = $isVersioned ? $versions->get($latestRun->question_set_version_id) : null;
            $set = $isVersioned ? $sets->get($latestRun->question_set_id) : null;

            $evaluatedRuns = $cohortRuns->map(
                fn (AiVisibilityRun $run): array => $this->evaluateSingleRun(
                    run: $run,
                    runSources: $sourcesByRun->get($run->id, collect()),
                    entities: $entities,
                ),
            )->values();

            $unbrandedEvaluated = $evaluatedRuns->filter(
                static fn (array $ev): bool => $ev['is_branded'] === false,
            )->values();
            $brandedEvaluated = $evaluatedRuns->filter(
                static fn (array $ev): bool => $ev['is_branded'] === true,
            )->values();

            $batches = [];
            foreach ($cohortRuns->groupBy('batch_id') as $bId => $batchRuns) {
                /** @var Collection<int, AiVisibilityRun> $batchRuns */
                $sortedBatch = $batchRuns->sortBy('question_index')->values();
                $firstInBatch = $sortedBatch->first();
                $batchEval = $evaluatedRuns->where('batch_id', (string) $bId)->values();
                $batches[] = [
                    'batch_id' => (string) $bId,
                    'created_at' => optional($firstInBatch->created_at)->toIso8601String(),
                    'planned_samples' => (int) ($firstInBatch->planned_samples ?? 1),
                    'denominator' => $this->buildDenominatorSummary($batchEval),
                ];
            }

            $cohortKey = $isVersioned
                ? ($latestRun->question_set_version_id.':'.$latestRun->config_version)
                : ('batch:'.$latestRun->batch_id);

            $cohortCitationMining = $this->buildSourceLeaderboards($evaluatedRuns, $entities);
            $opportunities = $this->buildOpportunities($unbrandedEvaluated, $evaluatedRuns, $entities, $entityConfig);

            $slicePayload = [
                'cohort_key' => $cohortKey,
                'is_versioned_cohort' => $isVersioned,
                'question_set_id' => $latestRun->question_set_id,
                'question_set_name' => $isVersioned
                    ? ($set?->name ?? ('固定问集 #'.$latestRun->question_set_id))
                    : ('单次自由提问批次 '.$latestRun->batch_id),
                'question_set_version_id' => $latestRun->question_set_version_id,
                'version_number' => $version?->version_number,
                'locale' => $latestRun->locale ?? $version?->locale ?? 'zh-CN',
                'config_version' => $latestRun->config_version,
                'visibility_connection_id' => $latestRun->visibility_connection_id,
                'engine_key' => $latestRun->engine_key,
                'engine_label' => $latestRun->engine_label,
                'protocol_version' => $latestRun->protocol_version,
                'entity_config_version' => $entityConfig['entity_config_version'],
                'provider' => $latestRun->provider,
                'model' => $latestRun->model,
                'latest_run_at' => optional($latestRun->created_at)->toIso8601String(),
                'batch_count' => count($batches),
                'batches' => $batches,
                'denominator' => $this->buildDenominatorSummary($evaluatedRuns),
                'strata' => [
                    'unbranded' => $this->buildStratumReport('unbranded', $unbrandedEvaluated, $entities, $entityConfig),
                    'branded' => $this->buildStratumReport('branded', $brandedEvaluated, $entities, $entityConfig),
                ],
                'citation_mining' => $cohortCitationMining,
                'opportunities' => $opportunities,
            ];

            if (! $isVersioned) {
                $unclassifiedEvaluated = $evaluatedRuns->filter(
                    static fn (array $ev): bool => $ev['is_branded'] === null,
                )->values();
                $slicePayload['strata']['unclassified'] = $this->buildStratumReport(
                    'unclassified',
                    $unclassifiedEvaluated,
                    $entities,
                    $entityConfig,
                );
            }

            $cohorts[] = $slicePayload;
        }

        return [
            'project_id' => $project->id,
            'project_name' => $project->name,
            'entity_config' => $entityConfig,
            'scope_disclaimer' => '样本回答声量（SOV），仅统计本项目已采集联网回答中的提及占比，非市场份额。',
            'filtered_batch_id' => $cleanBatchId !== '' ? $cleanBatchId : null,
            'unversioned_runs_count' => $unversionedCount,
            'cohorts' => $cohorts,
        ];
    }

    // ── 单样本确定性判定 ───────────────────────────────────────────────────

    /**
     * @param  Collection<int, AiVisibilitySource>  $runSources
     * @param  list<array<string, mixed>>  $entities
     * @return array<string, mixed>
     */
    private function evaluateSingleRun(
        AiVisibilityRun $run,
        Collection $runSources,
        array $entities,
    ): array {
        $bucket = $this->classifyRunBucket($run, $runSources);
        $qualified = $bucket === 'qualified';
        $answerText = (string) ($run->answer_text ?? '');

        if (! $qualified) {
            return [
                'run_id' => $run->id,
                'batch_id' => (string) $run->batch_id,
                'question' => (string) $run->question,
                'question_item_key' => $run->question_item_key,
                'is_branded' => $run->is_branded,
                'brand_type' => $run->is_branded === null ? null : ($run->is_branded ? 'branded' : 'unbranded'),
                'intent_tier' => $run->intent_tier,
                'sample_no' => $run->sample_no,
                'status' => $run->status,
                'bucket' => $bucket,
                'qualified' => false,
                'entity_hits' => [],
                'retrieval_sources' => [],
                'answer_citations' => [],
                'citation_verifiable' => false,
                'citation_status' => 'not_qualified',
                'unverifiable_reason' => null,
            ];
        }

        // 1. 实体提及判定（同一回答出现 10 次仍只计 1 次命中）。
        $entityHits = [];
        foreach ($entities as $entity) {
            $key = $entity['key'];
            if ($entity['terms'] === []) {
                $entityHits[$key] = [
                    'mentioned' => false,
                    'matched_terms' => [],
                    'needs_review' => false,
                    'excerpt' => null,
                ];
                continue;
            }
            $entityHits[$key] = $this->matchEntityInAnswer($answerText, $entity['terms']);
        }

        // 2. 检索参考归一化与同回答内按 URL（保留 query 参数）去重。
        $retrievalSources = [];
        $retrievalByUrlKey = [];
        foreach ($runSources as $source) {
            $parsed = $this->canonicalizeUrl((string) $source->url);
            if ($parsed === null) {
                continue;
            }
            $urlKey = $parsed['url_key'];
            if (isset($retrievalByUrlKey[$urlKey])) {
                continue;
            }
            $ownership = $this->classifyHostOwnership($parsed['host'], $entities);
            $entry = [
                'url_key' => $urlKey,
                'url' => $parsed['url'],
                'host' => $parsed['host'],
                'title' => $source->title,
                'site_name' => $source->site_name,
                'snippet' => $source->snippet,
                'citation_key' => $source->citation_key,
                'metadata' => is_array($source->metadata) ? $source->metadata : [],
                'ownership' => $ownership['ownership'],
                'owner_key' => $ownership['owner_key'],
                'owner_name' => $ownership['owner_name'],
            ];
            $retrievalSources[] = $entry;
            $retrievalByUrlKey[$urlKey] = $entry;
        }

        // 3. 正文引用判定：仅认显式 URL 或上游结构化引文锚点，孤立 [1] 与纯检索列表绝不冒充正文引用。
        $citationResult = $this->extractVerifiedAnswerCitations(
            answerText: $answerText,
            runMetadata: is_array($run->metadata) ? $run->metadata : [],
            retrievalSources: $retrievalSources,
            retrievalByUrlKey: $retrievalByUrlKey,
            entities: $entities,
        );

        return [
            'run_id' => $run->id,
            'batch_id' => (string) $run->batch_id,
            'question' => (string) $run->question,
            'question_item_key' => $run->question_item_key,
            'is_branded' => $run->is_branded,
            'brand_type' => $run->is_branded === null ? null : ($run->is_branded ? 'branded' : 'unbranded'),
            'intent_tier' => $run->intent_tier,
            'sample_no' => $run->sample_no,
            'status' => $run->status,
            'bucket' => 'qualified',
            'qualified' => true,
            'answer_text' => $answerText,
            'answer_excerpt' => $this->excerptAround($answerText, null),
            'entity_hits' => $entityHits,
            'retrieval_sources' => $retrievalSources,
            'answer_citations' => $citationResult['answer_citations'],
            'has_orphan_markers' => $citationResult['has_orphan_markers'],
            'orphan_markers' => $citationResult['orphan_markers'],
            'citation_verifiable' => $citationResult['verifiable'],
            'citation_status' => $citationResult['status'],
            'unverifiable_reason' => $citationResult['unverifiable_reason'],
        ];
    }

    /**
     * @param  Collection<int, AiVisibilitySource>  $runSources
     */
    private function classifyRunBucket(AiVisibilityRun $run, Collection $runSources): string
    {
        if (in_array($run->status, [AiVisibilityRun::STATUS_PENDING, AiVisibilityRun::STATUS_RUNNING], true)) {
            return 'in_progress';
        }

        if ($run->status === AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED) {
            return 'unknown';
        }

        if ($run->status !== AiVisibilityRun::STATUS_COMPLETED) {
            return 'failed';
        }

        if (trim((string) ($run->answer_text ?? '')) === '') {
            return 'empty_answer';
        }

        if (! $this->isSearchPerformed($run, $runSources)) {
            return 'no_search';
        }

        return 'qualified';
    }

    /**
     * @param  Collection<int, AiVisibilitySource>  $runSources
     */
    private function isSearchPerformed(AiVisibilityRun $run, Collection $runSources): bool
    {
        if ($run->search_performed === false) {
            return false;
        }
        if ($run->search_performed === true) {
            return true;
        }
        $metadata = is_array($run->metadata) ? $run->metadata : [];
        if (array_key_exists('search_performed', $metadata) && $metadata['search_performed'] === false) {
            return false;
        }
        if (($metadata['search_performed'] ?? null) === true) {
            return true;
        }
        if ((int) $run->search_call_count > 0) {
            return true;
        }
        if ($run->searchQueries() !== []) {
            return true;
        }
        if ($runSources->isNotEmpty()) {
            return true;
        }

        return false;
    }

    // ── 分层指标、SOV 与信源榜聚合 ────────────────────────────────────────

    /**
     * @param  Collection<int, array<string, mixed>>  $evaluatedRuns
     * @return array<string, mixed>
     */
    private function buildDenominatorSummary(Collection $evaluatedRuns): array
    {
        $planned = $evaluatedRuns->count();
        $qualified = $evaluatedRuns->where('bucket', 'qualified')->count();
        $failed = $evaluatedRuns->where('bucket', 'failed')->count();
        $unknown = $evaluatedRuns->where('bucket', 'unknown')->count();
        $noSearch = $evaluatedRuns->where('bucket', 'no_search')->count();
        $emptyAnswer = $evaluatedRuns->where('bucket', 'empty_answer')->count();
        $inProgress = $evaluatedRuns->where('bucket', 'in_progress')->count();
        $missing = $failed + $unknown + $noSearch + $emptyAnswer;

        return [
            'planned_count' => $planned,
            'qualified_completed_count' => $qualified,
            'failed_count' => $failed,
            'unknown_count' => $unknown,
            'no_search_count' => $noSearch,
            'empty_answer_count' => $emptyAnswer,
            'in_progress_count' => $inProgress,
            'missing_count' => $missing,
            'coverage_rate' => $planned > 0 ? round($qualified / $planned, 4) : null,
            'missing_rate' => $planned > 0 ? round($missing / $planned, 4) : null,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $stratumRuns
     * @param  list<array<string, mixed>>  $entities
     * @param  array<string, mixed>  $entityConfig
     * @return array<string, mixed>
     */
    private function buildStratumReport(
        string $stratum,
        Collection $stratumRuns,
        array $entities,
        array $entityConfig,
    ): array {
        $denominator = $this->buildDenominatorSummary($stratumRuns);
        $qualifiedRuns = $stratumRuns->where('qualified', true)->values();
        $qualifiedCount = $qualifiedRuns->count();

        $verifiableRuns = $qualifiedRuns->where('citation_verifiable', true)->values();
        $verifiableCount = $verifiableRuns->count();
        $unverifiableRuns = $qualifiedRuns->where('citation_verifiable', false)->values();
        $unverifiableCount = $unverifiableRuns->count();

        $orphanMarkersCount = $unverifiableRuns->where('unverifiable_reason', 'orphan_markers')->count();
        $sourcesWithoutAnchorsCount = $unverifiableRuns->where('unverifiable_reason', 'sources_without_inline_anchors')->count();

        // 先计算每个实体的提及命中数（每条合格回答最多计 1 次命中）。
        $rawEntityCounts = [];
        $totalEntityMentions = 0;

        foreach ($entities as $entity) {
            $key = $entity['key'];
            $configured = $entity['terms'] !== [];
            if (! $configured) {
                $rawEntityCounts[$key] = [
                    'configured' => false,
                    'mentioned_count' => 0,
                    'ambiguous_count' => 0,
                    'evidence' => [],
                ];
                continue;
            }

            $mentionedCount = 0;
            $ambiguousCount = 0;
            $evidence = [];

            foreach ($qualifiedRuns as $ev) {
                $hit = $ev['entity_hits'][$key] ?? null;
                if (! $hit || ! $hit['mentioned']) {
                    continue;
                }
                $mentionedCount++;
                if ($hit['needs_review']) {
                    $ambiguousCount++;
                }
                if (count($evidence) < self::MAX_EVIDENCE_PER_ITEM) {
                    $evidence[] = [
                        'run_id' => $ev['run_id'],
                        'question' => $ev['question'],
                        'sample_no' => $ev['sample_no'],
                        'brand_type' => $ev['brand_type'],
                        'intent_tier' => $ev['intent_tier'],
                        'matched_terms' => $hit['matched_terms'],
                        'needs_review' => $hit['needs_review'],
                        'answer_excerpt' => $hit['excerpt'] ?? $ev['answer_excerpt'],
                    ];
                }
            }

            $totalEntityMentions += $mentionedCount;
            $rawEntityCounts[$key] = [
                'configured' => true,
                'mentioned_count' => $mentionedCount,
                'ambiguous_count' => $ambiguousCount,
                'evidence' => $evidence,
            ];
        }

        $entityRows = [];
        foreach ($entities as $entity) {
            $key = $entity['key'];
            $stats = $rawEntityCounts[$key];
            $hasDomains = $entity['domains'] !== [];

            $retrievalDomainRuns = 0;
            $answerCitationDomainRuns = 0;
            $verifiableAnswerCitationDomainRuns = 0;

            if ($hasDomains) {
                foreach ($qualifiedRuns as $ev) {
                    $inRet = collect($ev['retrieval_sources'])->contains(
                        static fn (array $src): bool => $src['owner_key'] === $key,
                    );
                    if ($inRet) {
                        $retrievalDomainRuns++;
                    }
                    $inCit = collect($ev['answer_citations'])->contains(
                        static fn (array $cit): bool => $cit['owner_key'] === $key,
                    );
                    if ($inCit) {
                        $answerCitationDomainRuns++;
                        if ($ev['citation_verifiable']) {
                            $verifiableAnswerCitationDomainRuns++;
                        }
                    }
                }
            }

            $mentionedVal = $stats['configured'] ? $stats['mentioned_count'] : null;

            $entityRows[] = [
                'entity_key' => $key,
                'entity_type' => $entity['type'],
                'name' => $entity['name'],
                'aliases' => $entity['aliases'],
                'domains' => $entity['domains'],
                'configured' => $stats['configured'],
                'mentioned_runs_count' => $mentionedVal,
                'mention_rate' => ($stats['configured'] && $qualifiedCount > 0)
                    ? round($stats['mentioned_count'] / $qualifiedCount, 4)
                    : null,
                // 分母为 0 时严格返回 null（界面显示“无样本”，绝不显示 0% 市占率）。
                'sov' => ($stats['configured'] && $totalEntityMentions > 0)
                    ? round($stats['mentioned_count'] / $totalEntityMentions, 4)
                    : null,
                'ambiguous_mentions_count' => $stats['ambiguous_count'],
                'has_ambiguity_warning' => $entity['ambiguity_warnings'] !== [] || $stats['ambiguous_count'] > 0,
                'ambiguity_warnings' => $entity['ambiguity_warnings'],
                'retrieval_domain_runs_count' => $hasDomains ? $retrievalDomainRuns : null,
                'retrieval_domain_rate' => ($hasDomains && $qualifiedCount > 0)
                    ? round($retrievalDomainRuns / $qualifiedCount, 4)
                    : null,
                'answer_citation_runs_count' => $hasDomains ? $answerCitationDomainRuns : null,
                'answer_citation_rate' => ($hasDomains && $verifiableCount > 0)
                    ? round($verifiableAnswerCitationDomainRuns / $verifiableCount, 4)
                    : null,
                'evidence_runs' => $stats['evidence'],
            ];
        }

        $brandRow = collect($entityRows)->firstWhere('entity_key', 'brand');
        $brandDomainsConfirmed = ($entityConfig['brand_domains'] ?? []) !== [];

        return [
            'stratum' => $stratum,
            'denominator' => $denominator,
            'sov' => [
                'scope_disclaimer' => '样本回答声量（SOV），非市场份额',
                'entity_config_version' => $entityConfig['entity_config_version'],
                'qualified_runs_count' => $qualifiedCount,
                'total_entity_mentions' => $totalEntityMentions,
                'entities' => $entityRows,
            ],
            'citations' => [
                'qualified_runs_count' => $qualifiedCount,
                'verifiable_runs_count' => $verifiableCount,
                'unverifiable_runs_count' => $unverifiableCount,
                'unverifiable_breakdown' => [
                    'orphan_markers_count' => $orphanMarkersCount,
                    'sources_without_inline_anchors_count' => $sourcesWithoutAnchorsCount,
                ],
                'brand_domains_confirmed' => $brandDomainsConfirmed,
                'brand_cited_runs_count' => $brandDomainsConfirmed ? ($brandRow['answer_citation_runs_count'] ?? 0) : null,
                'brand_answer_citation_rate' => $brandDomainsConfirmed ? ($brandRow['answer_citation_rate'] ?? null) : null,
                'brand_retrieval_runs_count' => $brandDomainsConfirmed ? ($brandRow['retrieval_domain_runs_count'] ?? 0) : null,
                'brand_retrieval_rate' => $brandDomainsConfirmed ? ($brandRow['retrieval_domain_rate'] ?? null) : null,
            ],
            'sources' => $this->buildSourceLeaderboards($stratumRuns, $entities),
        ];
    }

    /**
     * 分别统计每条完整 URL（保留 query 参数）与精确 host 在多少个不同合格回答中作为
     * 「检索参考（retrieval_sources）」或「正文引用（answer_citations）」出现。
     *
     * @param  Collection<int, array<string, mixed>>  $evaluatedRuns
     * @param  list<array<string, mixed>>  $entities
     * @return array{qualified_runs_count: int, verifiable_runs_count: int, hosts: list<array<string, mixed>>, urls: list<array<string, mixed>>}
     */
    private function buildSourceLeaderboards(Collection $evaluatedRuns, array $entities): array
    {
        $qualifiedRuns = $evaluatedRuns->where('qualified', true)->values();
        $qualifiedCount = $qualifiedRuns->count();
        $verifiableCount = $qualifiedRuns->where('citation_verifiable', true)->count();

        $hostBuckets = [];
        $urlBuckets = [];

        foreach ($qualifiedRuns as $ev) {
            $runId = $ev['run_id'];
            $isBranded = $ev['is_branded'];

            $runRetrievalByUrl = [];
            foreach ($ev['retrieval_sources'] as $src) {
                $runRetrievalByUrl[$src['url_key']] = $src;
            }

            $runCitationsByUrl = [];
            foreach ($ev['answer_citations'] as $cit) {
                $runCitationsByUrl[$cit['url_key']] = $cit;
            }

            $allUrlKeysInRun = array_unique([
                ...array_keys($runRetrievalByUrl),
                ...array_keys($runCitationsByUrl),
            ]);

            $seenHostsRetrieval = [];
            $seenHostsCitation = [];
            $seenHostsAny = [];

            foreach ($allUrlKeysInRun as $urlKey) {
                $inRetrieval = isset($runRetrievalByUrl[$urlKey]);
                $inCitation = isset($runCitationsByUrl[$urlKey]);
                $meta = $runCitationsByUrl[$urlKey] ?? $runRetrievalByUrl[$urlKey];
                $host = $meta['host'];

                if (! isset($urlBuckets[$urlKey])) {
                    $urlBuckets[$urlKey] = [
                        'url' => $meta['url'],
                        'host' => $host,
                        'title' => $meta['title'] ?? null,
                        'site_name' => $meta['site_name'] ?? null,
                        'ownership' => $meta['ownership'],
                        'owner_key' => $meta['owner_key'],
                        'owner_name' => $meta['owner_name'],
                        'retrieval_run_count' => 0,
                        'answer_citation_run_count' => 0,
                        'unbranded_retrieval_run_count' => 0,
                        'branded_retrieval_run_count' => 0,
                        'questions_map' => [],
                        'evidence_runs' => [],
                    ];
                } else {
                    if ($urlBuckets[$urlKey]['title'] === null && ! empty($meta['title'])) {
                        $urlBuckets[$urlKey]['title'] = $meta['title'];
                    }
                    if ($urlBuckets[$urlKey]['site_name'] === null && ! empty($meta['site_name'])) {
                        $urlBuckets[$urlKey]['site_name'] = $meta['site_name'];
                    }
                }

                if ($inRetrieval) {
                    $urlBuckets[$urlKey]['retrieval_run_count']++;
                    if ($isBranded === false) {
                        $urlBuckets[$urlKey]['unbranded_retrieval_run_count']++;
                    } elseif ($isBranded === true) {
                        $urlBuckets[$urlKey]['branded_retrieval_run_count']++;
                    }
                    $seenHostsRetrieval[$host] = true;
                }
                if ($inCitation) {
                    $urlBuckets[$urlKey]['answer_citation_run_count']++;
                    $seenHostsCitation[$host] = true;
                }

                $qKey = ($ev['question_item_key'] ?: md5($ev['question'])).'|'.$ev['question'];
                $urlBuckets[$urlKey]['questions_map'][$qKey] = [
                    'question' => $ev['question'],
                    'question_item_key' => $ev['question_item_key'],
                    'is_branded' => $ev['is_branded'],
                    'brand_type' => $ev['brand_type'],
                    'intent_tier' => $ev['intent_tier'],
                ];

                if (count($urlBuckets[$urlKey]['evidence_runs']) < self::MAX_EVIDENCE_PER_ITEM) {
                    $urlBuckets[$urlKey]['evidence_runs'][] = [
                        'run_id' => $runId,
                        'question' => $ev['question'],
                        'brand_type' => $ev['brand_type'],
                        'intent_tier' => $ev['intent_tier'],
                        'sample_no' => $ev['sample_no'],
                        'in_retrieval' => $inRetrieval,
                        'in_answer_citation' => $inCitation,
                        'alignment_method' => $inCitation ? ($runCitationsByUrl[$urlKey]['alignment_method'] ?? 'explicit_url') : null,
                        'citation_status' => $ev['citation_status'],
                        'source_snippet' => $runRetrievalByUrl[$urlKey]['snippet'] ?? null,
                        'answer_excerpt' => $inCitation
                            ? ($runCitationsByUrl[$urlKey]['excerpt'] ?? $ev['answer_excerpt'])
                            : $ev['answer_excerpt'],
                    ];
                }

                if (! isset($hostBuckets[$host])) {
                    $ownership = $this->classifyHostOwnership($host, $entities);
                    $hostBuckets[$host] = [
                        'host' => $host,
                        'ownership' => $ownership['ownership'],
                        'owner_key' => $ownership['owner_key'],
                        'owner_name' => $ownership['owner_name'],
                        'retrieval_run_count' => 0,
                        'answer_citation_run_count' => 0,
                        'unbranded_retrieval_run_count' => 0,
                        'branded_retrieval_run_count' => 0,
                        'unique_urls_map' => [],
                        'questions_map' => [],
                        'evidence_by_run' => [],
                    ];
                }

                $hostBuckets[$host]['unique_urls_map'][$urlKey] = true;
                $hostBuckets[$host]['questions_map'][$qKey] = [
                    'question' => $ev['question'],
                    'question_item_key' => $ev['question_item_key'],
                    'is_branded' => $ev['is_branded'],
                    'brand_type' => $ev['brand_type'],
                    'intent_tier' => $ev['intent_tier'],
                ];

                $seenHostsAny[$host][] = [
                    'url' => $meta['url'],
                    'in_retrieval' => $inRetrieval,
                    'in_answer_citation' => $inCitation,
                    'snippet' => $runRetrievalByUrl[$urlKey]['snippet'] ?? null,
                    'excerpt' => $inCitation
                        ? ($runCitationsByUrl[$urlKey]['excerpt'] ?? $ev['answer_excerpt'])
                        : $ev['answer_excerpt'],
                ];
            }

            foreach (array_keys($seenHostsRetrieval) as $host) {
                $hostBuckets[$host]['retrieval_run_count']++;
                if ($isBranded === false) {
                    $hostBuckets[$host]['unbranded_retrieval_run_count']++;
                } elseif ($isBranded === true) {
                    $hostBuckets[$host]['branded_retrieval_run_count']++;
                }
            }
            foreach (array_keys($seenHostsCitation) as $host) {
                $hostBuckets[$host]['answer_citation_run_count']++;
            }
            foreach ($seenHostsAny as $host => $hostRunUrls) {
                if (count($hostBuckets[$host]['evidence_by_run']) >= self::MAX_EVIDENCE_PER_ITEM) {
                    continue;
                }
                $firstSnippet = collect($hostRunUrls)->pluck('snippet')->filter()->first();
                $firstExcerpt = collect($hostRunUrls)->pluck('excerpt')->filter()->first() ?? $ev['answer_excerpt'];
                $hostBuckets[$host]['evidence_by_run'][] = [
                    'run_id' => $runId,
                    'question' => $ev['question'],
                    'brand_type' => $ev['brand_type'],
                    'intent_tier' => $ev['intent_tier'],
                    'sample_no' => $ev['sample_no'],
                    'in_retrieval' => isset($seenHostsRetrieval[$host]),
                    'in_answer_citation' => isset($seenHostsCitation[$host]),
                    'citation_status' => $ev['citation_status'],
                    'urls' => array_values(array_unique(array_column($hostRunUrls, 'url'))),
                    'source_snippet' => $firstSnippet,
                    'answer_excerpt' => $firstExcerpt,
                ];
            }
        }

        $hosts = array_values(array_map(static function (array $row) use ($qualifiedCount, $verifiableCount): array {
            return [
                'host' => $row['host'],
                'ownership' => $row['ownership'],
                'owner_key' => $row['owner_key'],
                'owner_name' => $row['owner_name'],
                'retrieval_run_count' => $row['retrieval_run_count'],
                'retrieval_rate' => $qualifiedCount > 0 ? round($row['retrieval_run_count'] / $qualifiedCount, 4) : null,
                'answer_citation_run_count' => $row['answer_citation_run_count'],
                'answer_citation_rate' => $verifiableCount > 0 ? round($row['answer_citation_run_count'] / $verifiableCount, 4) : null,
                'unbranded_retrieval_run_count' => $row['unbranded_retrieval_run_count'],
                'branded_retrieval_run_count' => $row['branded_retrieval_run_count'],
                'unique_url_count' => count($row['unique_urls_map']),
                'covered_questions' => array_values($row['questions_map']),
                'evidence_runs' => $row['evidence_by_run'],
            ];
        }, $hostBuckets));

        usort($hosts, static function (array $a, array $b): int {
            $scoreA = ($a['answer_citation_run_count'] * 2) + $a['retrieval_run_count'];
            $scoreB = ($b['answer_citation_run_count'] * 2) + $b['retrieval_run_count'];
            if ($scoreA !== $scoreB) {
                return $scoreB <=> $scoreA;
            }
            if ($a['answer_citation_run_count'] !== $b['answer_citation_run_count']) {
                return $b['answer_citation_run_count'] <=> $a['answer_citation_run_count'];
            }
            if ($a['retrieval_run_count'] !== $b['retrieval_run_count']) {
                return $b['retrieval_run_count'] <=> $a['retrieval_run_count'];
            }

            return strcmp($a['host'], $b['host']);
        });

        $urls = array_values(array_map(static function (array $row) use ($qualifiedCount, $verifiableCount): array {
            return [
                'url' => $row['url'],
                'host' => $row['host'],
                'title' => $row['title'],
                'site_name' => $row['site_name'],
                'ownership' => $row['ownership'],
                'owner_key' => $row['owner_key'],
                'owner_name' => $row['owner_name'],
                'retrieval_run_count' => $row['retrieval_run_count'],
                'retrieval_rate' => $qualifiedCount > 0 ? round($row['retrieval_run_count'] / $qualifiedCount, 4) : null,
                'answer_citation_run_count' => $row['answer_citation_run_count'],
                'answer_citation_rate' => $verifiableCount > 0 ? round($row['answer_citation_run_count'] / $verifiableCount, 4) : null,
                'unbranded_retrieval_run_count' => $row['unbranded_retrieval_run_count'],
                'branded_retrieval_run_count' => $row['branded_retrieval_run_count'],
                'covered_questions' => array_values($row['questions_map']),
                'evidence_runs' => $row['evidence_runs'],
            ];
        }, $urlBuckets));

        usort($urls, static function (array $a, array $b): int {
            $scoreA = ($a['answer_citation_run_count'] * 2) + $a['retrieval_run_count'];
            $scoreB = ($b['answer_citation_run_count'] * 2) + $b['retrieval_run_count'];
            if ($scoreA !== $scoreB) {
                return $scoreB <=> $scoreA;
            }
            if ($a['answer_citation_run_count'] !== $b['answer_citation_run_count']) {
                return $b['answer_citation_run_count'] <=> $a['answer_citation_run_count'];
            }
            if ($a['retrieval_run_count'] !== $b['retrieval_run_count']) {
                return $b['retrieval_run_count'] <=> $a['retrieval_run_count'];
            }

            return strcmp($a['url'], $b['url']);
        });

        return [
            'qualified_runs_count' => $qualifiedCount,
            'verifiable_runs_count' => $verifiableCount,
            'hosts' => $hosts,
            'urls' => $urls,
        ];
    }

    /**
     * 基于「高频第三方信源 + 本品牌未提及的目标非品牌问题」生成可执行内容机会清单。
     * 不伪造站点权威评分，不建议自动投稿或批量刷屏。
     *
     * @param  Collection<int, array<string, mixed>>  $unbrandedEvaluated
     * @param  Collection<int, array<string, mixed>>  $allCohortEvaluated
     * @param  list<array<string, mixed>>  $entities
     * @param  array<string, mixed>  $entityConfig
     * @return array<string, mixed>
     */
    private function buildOpportunities(
        Collection $unbrandedEvaluated,
        Collection $allCohortEvaluated,
        array $entities,
        array $entityConfig,
    ): array {
        $brandEntity = collect($entities)->firstWhere('key', 'brand');
        $brandConfigured = $brandEntity !== null && $brandEntity['terms'] !== [];

        if (! $brandConfigured) {
            return [
                'status' => 'brand_not_configured',
                'disclaimer' => '请先确认本品牌名称与别名，系统即可识别本品牌缺席的非品牌问题与高频第三方信源。',
                'items' => [],
            ];
        }

        $gapRuns = $unbrandedEvaluated->filter(static function (array $ev): bool {
            if (! $ev['qualified']) {
                return false;
            }
            $brandHit = $ev['entity_hits']['brand'] ?? null;

            return ! ($brandHit['mentioned'] ?? false);
        })->values();

        if ($gapRuns->isEmpty()) {
            return [
                'status' => 'no_unbranded_gaps',
                'disclaimer' => '当前口径下暂无「本品牌未提及」的合格非品牌词样本，无需生成缺口机会项。',
                'items' => [],
            ];
        }

        // 统计全口径下每个第三方 host 出现的总合格回答数（供参考频次）。
        $cohortThirdPartyHostRuns = [];
        foreach ($allCohortEvaluated->where('qualified', true) as $ev) {
            $hostsInRun = [];
            foreach ([...$ev['retrieval_sources'], ...$ev['answer_citations']] as $item) {
                if ($item['ownership'] === 'third_party') {
                    $hostsInRun[$item['host']] = true;
                }
            }
            foreach (array_keys($hostsInRun) as $h) {
                $cohortThirdPartyHostRuns[$h] = ($cohortThirdPartyHostRuns[$h] ?? 0) + 1;
            }
        }

        $competitorNamesByKey = [];
        foreach ($entities as $ent) {
            if ($ent['type'] === 'competitor') {
                $competitorNamesByKey[$ent['key']] = $ent['name'];
            }
        }

        $byHost = [];
        foreach ($gapRuns as $ev) {
            $runId = $ev['run_id'];
            $mentionedCompetitors = [];
            foreach ($competitorNamesByKey as $cKey => $cName) {
                if (($ev['entity_hits'][$cKey]['mentioned'] ?? false) === true) {
                    $mentionedCompetitors[$cKey] = $cName;
                }
            }

            $thirdPartyInRun = [];
            foreach ($ev['retrieval_sources'] as $src) {
                if ($src['ownership'] === 'third_party') {
                    $thirdPartyInRun[$src['url_key']] = [
                        'url' => $src['url'],
                        'host' => $src['host'],
                        'title' => $src['title'],
                        'snippet' => $src['snippet'],
                        'in_retrieval' => true,
                        'in_answer_citation' => false,
                    ];
                }
            }
            foreach ($ev['answer_citations'] as $cit) {
                if ($cit['ownership'] === 'third_party') {
                    $existing = $thirdPartyInRun[$cit['url_key']] ?? [
                        'url' => $cit['url'],
                        'host' => $cit['host'],
                        'title' => $cit['title'],
                        'snippet' => null,
                        'in_retrieval' => false,
                        'in_answer_citation' => false,
                    ];
                    $existing['in_answer_citation'] = true;
                    $thirdPartyInRun[$cit['url_key']] = $existing;
                }
            }

            $hostsSeenThisRun = [];
            foreach ($thirdPartyInRun as $urlKey => $uMeta) {
                $host = $uMeta['host'];
                if (! isset($byHost[$host])) {
                    $byHost[$host] = [
                        'host' => $host,
                        'gap_run_count' => 0,
                        'gap_answer_citation_count' => 0,
                        'urls_map' => [],
                        'target_questions_map' => [],
                        'competitors_present_map' => [],
                        'evidence_runs' => [],
                    ];
                }

                if (! isset($byHost[$host]['urls_map'][$urlKey])) {
                    $byHost[$host]['urls_map'][$urlKey] = [
                        'url' => $uMeta['url'],
                        'title' => $uMeta['title'],
                        'gap_retrieval_runs' => 0,
                        'gap_answer_citation_runs' => 0,
                    ];
                }
                if ($uMeta['in_retrieval']) {
                    $byHost[$host]['urls_map'][$urlKey]['gap_retrieval_runs']++;
                }
                if ($uMeta['in_answer_citation']) {
                    $byHost[$host]['urls_map'][$urlKey]['gap_answer_citation_runs']++;
                }

                $hostsSeenThisRun[$host] = [
                    'has_citation' => ($hostsSeenThisRun[$host]['has_citation'] ?? false) || $uMeta['in_answer_citation'],
                    'urls' => [...($hostsSeenThisRun[$host]['urls'] ?? []), $uMeta['url']],
                    'snippet' => ($hostsSeenThisRun[$host]['snippet'] ?? null) ?: $uMeta['snippet'],
                ];
            }

            foreach ($hostsSeenThisRun as $host => $hRun) {
                $byHost[$host]['gap_run_count']++;
                if ($hRun['has_citation']) {
                    $byHost[$host]['gap_answer_citation_count']++;
                }
                $qKey = ($ev['question_item_key'] ?: md5($ev['question'])).'|'.$ev['question'];
                $byHost[$host]['target_questions_map'][$qKey] = [
                    'question' => $ev['question'],
                    'question_item_key' => $ev['question_item_key'],
                    'intent_tier' => $ev['intent_tier'],
                ];
                foreach ($mentionedCompetitors as $cKey => $cName) {
                    $byHost[$host]['competitors_present_map'][$cKey] = $cName;
                }
                if (count($byHost[$host]['evidence_runs']) < self::MAX_EVIDENCE_PER_ITEM) {
                    $byHost[$host]['evidence_runs'][] = [
                        'run_id' => $runId,
                        'question' => $ev['question'],
                        'intent_tier' => $ev['intent_tier'],
                        'sample_no' => $ev['sample_no'],
                        'urls' => array_values(array_unique($hRun['urls'])),
                        'competitors_mentioned' => array_values($mentionedCompetitors),
                        'source_snippet' => $hRun['snippet'],
                        'answer_excerpt' => $ev['answer_excerpt'],
                    ];
                }
            }
        }

        if ($byHost === []) {
            return [
                'status' => 'no_third_party_sources_in_gaps',
                'disclaimer' => '本品牌未提及的非品牌回答中未返回第三方来源链接。',
                'items' => [],
            ];
        }

        $items = [];
        foreach ($byHost as $host => $row) {
            $competitorsPresent = array_values($row['competitors_present_map']);
            $actions = [
                '人工核实该第三方来源页面的原文事实、评选标准或参数口径，确认是否存在「'.$entityConfig['brand_name'].'」公开信息缺失或过期记录。',
                '围绕下方未提及本品牌的非品牌问题，在本项目知识库与官网公开页面补充可验证的技术参数、适用场景与客户案例证据。',
            ];
            if ($competitorsPresent !== []) {
                $actions[] = '同题回答已提及竞品（'.implode('、', $competitorsPresent).'），建议客观对照双方的适用边界与可公开交付事实，修订对比型说明文档。';
            }

            $topUrls = array_values($row['urls_map']);
            usort($topUrls, static fn (array $a, array $b): int => ($b['gap_answer_citation_runs'] + $b['gap_retrieval_runs']) <=> ($a['gap_answer_citation_runs'] + $a['gap_retrieval_runs']));

            $items[] = [
                'host' => $host,
                'authority_score' => null,
                'gap_run_count' => $row['gap_run_count'],
                'gap_answer_citation_count' => $row['gap_answer_citation_count'],
                'cohort_total_run_count' => $cohortThirdPartyHostRuns[$host] ?? $row['gap_run_count'],
                'target_questions' => array_values($row['target_questions_map']),
                'competitors_present' => $competitorsPresent,
                'top_urls' => array_slice($topUrls, 0, 8),
                'recommended_actions' => $actions,
                'evidence_runs' => $row['evidence_runs'],
            ];
        }

        usort($items, static function (array $a, array $b): int {
            if ($a['gap_run_count'] !== $b['gap_run_count']) {
                return $b['gap_run_count'] <=> $a['gap_run_count'];
            }
            if ($a['cohort_total_run_count'] !== $b['cohort_total_run_count']) {
                return $b['cohort_total_run_count'] <=> $a['cohort_total_run_count'];
            }

            return strcmp($a['host'], $b['host']);
        });

        return [
            'status' => 'ready',
            'disclaimer' => '机会清单仅按本项目样本频次与品牌缺席问题确定性整理，不代表站点权威评分，不提供自动投稿或制造引用。',
            'items' => $items,
        ];
    }

    // ── 正文引用对齐、实体匹配与 URL 解析细节 ─────────────────────────────

    /**
     * @param  array<string, mixed>  $runMetadata
     * @param  list<array<string, mixed>>  $retrievalSources
     * @param  array<string, array<string, mixed>>  $retrievalByUrlKey
     * @param  list<array<string, mixed>>  $entities
     * @return array{
     *   answer_citations: list<array<string, mixed>>,
     *   has_orphan_markers: bool,
     *   orphan_markers: list<string>,
     *   verifiable: bool,
     *   status: string,
     *   unverifiable_reason: ?string
     * }
     */
    private function extractVerifiedAnswerCitations(
        string $answerText,
        array $runMetadata,
        array $retrievalSources,
        array $retrievalByUrlKey,
        array $entities,
    ): array {
        $citationsByKey = [];

        // A. 回答正文中显式出现的 URL（含 Markdown 链接与裸 URL，保留 query 参数）。
        foreach ($this->extractExplicitUrlsFromText($answerText) as $explicit) {
            $parsed = $this->canonicalizeUrl($explicit['url']);
            if ($parsed === null) {
                continue;
            }
            $urlKey = $parsed['url_key'];
            if (isset($citationsByKey[$urlKey])) {
                continue;
            }
            $matchedRetrieval = $retrievalByUrlKey[$urlKey] ?? null;
            $ownership = $matchedRetrieval
                ? [
                    'ownership' => $matchedRetrieval['ownership'],
                    'owner_key' => $matchedRetrieval['owner_key'],
                    'owner_name' => $matchedRetrieval['owner_name'],
                ]
                : $this->classifyHostOwnership($parsed['host'], $entities);

            $citationsByKey[$urlKey] = [
                'url_key' => $urlKey,
                'url' => $parsed['url'],
                'host' => $parsed['host'],
                'title' => $matchedRetrieval['title'] ?? null,
                'site_name' => $matchedRetrieval['site_name'] ?? null,
                'alignment_method' => 'explicit_url',
                'ownership' => $ownership['ownership'],
                'owner_key' => $ownership['owner_key'],
                'owner_name' => $ownership['owner_name'],
                'excerpt' => $this->excerptAround($answerText, $explicit['raw']),
            ];
        }

        // B. 上游结构化引文锚点（如含合法字符区间的 start_index/end_index 或显式 inline_cited 标记）。
        $textByteLen = strlen($answerText);
        foreach ($retrievalSources as $src) {
            $meta = $src['metadata'] ?? [];
            $hasValidSpan = isset($meta['start_index'], $meta['end_index'])
                && is_int($meta['start_index'])
                && is_int($meta['end_index'])
                && $meta['start_index'] >= 0
                && $meta['end_index'] > $meta['start_index']
                && $meta['end_index'] <= $textByteLen;
            $hasExplicitInlineFlag = ($meta['inline_cited'] ?? null) === true;

            if (! $hasValidSpan && ! $hasExplicitInlineFlag) {
                continue;
            }

            $urlKey = $src['url_key'];
            if (isset($citationsByKey[$urlKey])) {
                continue;
            }

            $citationsByKey[$urlKey] = [
                'url_key' => $urlKey,
                'url' => $src['url'],
                'host' => $src['host'],
                'title' => $src['title'],
                'site_name' => $src['site_name'],
                'alignment_method' => 'structured_anchor',
                'ownership' => $src['ownership'],
                'owner_key' => $src['owner_key'],
                'owner_name' => $src['owner_name'],
                'excerpt' => $this->excerptAround($answerText, null),
            ];
        }

        if (is_array($runMetadata['answer_citations'] ?? null)) {
            foreach ($runMetadata['answer_citations'] as $structuredItem) {
                $rawUrl = is_array($structuredItem) ? (string) ($structuredItem['url'] ?? '') : '';
                $parsed = $this->canonicalizeUrl($rawUrl);
                if ($parsed === null || isset($citationsByKey[$parsed['url_key']])) {
                    continue;
                }
                $matchedRetrieval = $retrievalByUrlKey[$parsed['url_key']] ?? null;
                $ownership = $this->classifyHostOwnership($parsed['host'], $entities);
                $citationsByKey[$parsed['url_key']] = [
                    'url_key' => $parsed['url_key'],
                    'url' => $parsed['url'],
                    'host' => $parsed['host'],
                    'title' => $structuredItem['title'] ?? ($matchedRetrieval['title'] ?? null),
                    'site_name' => $matchedRetrieval['site_name'] ?? null,
                    'alignment_method' => 'structured_anchor',
                    'ownership' => $ownership['ownership'],
                    'owner_key' => $ownership['owner_key'],
                    'owner_name' => $ownership['owner_name'],
                    'excerpt' => $this->excerptAround($answerText, null),
                ];
            }
        }

        $answerCitations = array_values($citationsByKey);

        // C. 检测剥除显式 Markdown 链接后的孤立 [1]/[2] 数字角标。
        $strippedMarkdownLinks = preg_replace('/\[[^\]]*\]\(\s*https?:\/\/[^\s)]+\s*\)/iu', ' ', $answerText) ?? $answerText;
        $orphanMarkers = [];
        if (preg_match_all('/\[\d{1,3}\]/u', $strippedMarkdownLinks, $matches) > 0) {
            $orphanMarkers = array_values(array_unique($matches[0]));
        }
        $hasOrphanMarkers = $orphanMarkers !== [];
        $structuredProtocol = ($runMetadata['structured_citations_supported'] ?? false) === true;

        if ($answerCitations === []) {
            if ($hasOrphanMarkers) {
                return [
                    'answer_citations' => [],
                    'has_orphan_markers' => true,
                    'orphan_markers' => $orphanMarkers,
                    'verifiable' => false,
                    'status' => 'unverifiable',
                    'unverifiable_reason' => 'orphan_markers',
                ];
            }

            if ($retrievalSources !== [] && ! $structuredProtocol) {
                return [
                    'answer_citations' => [],
                    'has_orphan_markers' => false,
                    'orphan_markers' => [],
                    'verifiable' => false,
                    'status' => 'unverifiable',
                    'unverifiable_reason' => 'sources_without_inline_anchors',
                ];
            }

            return [
                'answer_citations' => [],
                'has_orphan_markers' => false,
                'orphan_markers' => [],
                'verifiable' => true,
                'status' => 'verified_none',
                'unverifiable_reason' => null,
            ];
        }

        // 存在已对齐显式正文引用时：若未命中本品牌且正文仍残留无法对齐的孤立 [n] 角标（且有检索源），
        // 不能断言该孤立角标一定未指向本品牌，因此对正文引用率分母保持保守的 unverifiable。
        $brandAlreadyCited = collect($answerCitations)->contains(
            static fn (array $c): bool => $c['owner_key'] === 'brand',
        );
        if (! $brandAlreadyCited && $hasOrphanMarkers && $retrievalSources !== []) {
            return [
                'answer_citations' => $answerCitations,
                'has_orphan_markers' => true,
                'orphan_markers' => $orphanMarkers,
                'verifiable' => false,
                'status' => 'unverifiable',
                'unverifiable_reason' => 'orphan_markers',
            ];
        }

        return [
            'answer_citations' => $answerCitations,
            'has_orphan_markers' => $hasOrphanMarkers,
            'orphan_markers' => $orphanMarkers,
            'verifiable' => true,
            'status' => 'verified',
            'unverifiable_reason' => null,
        ];
    }

    /**
     * @return list<array{url: string, raw: string}>
     */
    private function extractExplicitUrlsFromText(string $text): array
    {
        if (! str_contains($text, 'http://') && ! str_contains($text, 'https://')) {
            return [];
        }

        $found = [];
        if (preg_match_all('/https?:\/\/[^\s<>"\'`\x{3000}]+/iu', $text, $matches) > 0) {
            foreach ($matches[0] as $rawCandidate) {
                $cleaned = $this->cleanExtractedUrl($rawCandidate);
                if ($cleaned !== null) {
                    $found[] = [
                        'url' => $cleaned,
                        'raw' => $cleaned,
                    ];
                }
            }
        }

        return $found;
    }

    private function cleanExtractedUrl(string $candidate): ?string
    {
        $url = trim($candidate);

        for ($i = 0; $i < 6; $i++) {
            $next = preg_replace('/[。，、；：！？》】”’.,;:!?\]}>]+$/u', '', $url) ?? $url;
            while (str_ends_with($next, ')') && substr_count($next, ')') > substr_count($next, '(')) {
                $next = substr($next, 0, -1);
            }
            while (str_ends_with($next, '）') && mb_substr_count($next, '）') > mb_substr_count($next, '（')) {
                $next = mb_substr($next, 0, -1);
            }
            if ($next === $url) {
                break;
            }
            $url = $next;
        }

        return $url !== '' ? $url : null;
    }

    /**
     * 规范化 URL 并保留完整 query 参数（仅剥除 #fragment）。
     *
     * @return array{url_key: string, url: string, host: string}|null
     */
    private function canonicalizeUrl(string $rawUrl): ?array
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            return null;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts) || ! isset($parts['host'])) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower(trim((string) $parts['host'], '.'));
        if ($host === '') {
            return null;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = (string) ($parts['path'] ?? '');
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';

        $canonical = $scheme.'://'.$host.$port.$path.$query;

        return [
            'url_key' => $canonical,
            'url' => $canonical,
            'host' => $host,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $entities
     * @return array{ownership: string, owner_key: ?string, owner_name: string}
     */
    private function classifyHostOwnership(string $host, array $entities): array
    {
        foreach ($entities as $entity) {
            if ($entity['domains'] !== [] && $this->entityConfigService->hostMatchesDomains($host, $entity['domains'])) {
                return [
                    'ownership' => $entity['type'] === 'brand' ? 'brand' : 'competitor',
                    'owner_key' => $entity['key'],
                    'owner_name' => $entity['name'],
                ];
            }
        }

        return [
            'ownership' => 'third_party',
            'owner_key' => null,
            'owner_name' => '第三方来源',
        ];
    }

    /**
     * @param  list<array{term: string, ambiguous: bool}>  $termEntries
     * @return array{mentioned: bool, matched_terms: list<string>, needs_review: bool, excerpt: ?string}
     */
    private function matchEntityInAnswer(string $answerText, array $termEntries): array
    {
        $matchedTerms = [];
        $hasUnambiguous = false;
        $firstMatchedTerm = null;

        foreach ($termEntries as $entry) {
            $term = $entry['term'];
            if ($term === '') {
                continue;
            }
            if ($this->textContainsEntityTerm($answerText, $term)) {
                $matchedTerms[] = $term;
                $firstMatchedTerm ??= $term;
                if (! $entry['ambiguous']) {
                    $hasUnambiguous = true;
                }
            }
        }

        if ($matchedTerms === []) {
            return [
                'mentioned' => false,
                'matched_terms' => [],
                'needs_review' => false,
                'excerpt' => null,
            ];
        }

        return [
            'mentioned' => true,
            'matched_terms' => $matchedTerms,
            'needs_review' => ! $hasUnambiguous,
            'excerpt' => $this->excerptAround($answerText, $firstMatchedTerm),
        ];
    }

    private function textContainsEntityTerm(string $text, string $term): bool
    {
        $quoted = preg_quote($term, '/');
        $prefix = preg_match('/^[A-Za-z0-9]/', $term) === 1 ? '(?<![A-Za-z0-9])' : '';
        $suffix = preg_match('/[A-Za-z0-9]$/', $term) === 1 ? '(?![A-Za-z0-9])' : '';

        return preg_match('/'.$prefix.$quoted.$suffix.'/iu', $text) === 1;
    }

    private function excerptAround(string $text, ?string $needle): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        $len = mb_strlen($clean, 'UTF-8');
        if ($len <= self::EXCERPT_MAX_CHARS) {
            return $clean;
        }

        if ($needle !== null && $needle !== '') {
            $pos = mb_stripos($clean, $needle, 0, 'UTF-8');
            if ($pos !== false) {
                $half = (int) floor((self::EXCERPT_MAX_CHARS - mb_strlen($needle, 'UTF-8')) / 2);
                $start = max(0, $pos - max(20, $half));
                $slice = mb_substr($clean, $start, self::EXCERPT_MAX_CHARS, 'UTF-8');
                $prefix = $start > 0 ? '…' : '';
                $suffix = ($start + self::EXCERPT_MAX_CHARS) < $len ? '…' : '';

                return $prefix.$slice.$suffix;
            }
        }

        return mb_substr($clean, 0, self::EXCERPT_MAX_CHARS, 'UTF-8').'…';
    }

    /**
     * @param  array<string, mixed>  $entityConfig
     * @return list<array<string, mixed>>
     */
    private function buildEntityDescriptors(array $entityConfig): array
    {
        $brandTermsRaw = $entityConfig['brand_terms'] ?? [];
        $descriptors = [[
            'key' => 'brand',
            'type' => 'brand',
            'name' => $entityConfig['brand_name'] !== '' ? $entityConfig['brand_name'] : '本品牌（未设置）',
            'aliases' => $entityConfig['brand_aliases'] ?? [],
            'domains' => $entityConfig['brand_domains'] ?? [],
            'ambiguity_warnings' => $entityConfig['brand_ambiguity_warnings'] ?? [],
            'terms' => array_map(fn (string $t): array => [
                'term' => $t,
                'ambiguous' => $this->entityConfigService->ambiguityReason($t) !== null,
            ], $brandTermsRaw),
        ]];

        foreach ($entityConfig['competitors'] ?? [] as $comp) {
            $compTerms = $comp['terms'] ?? [];
            $descriptors[] = [
                'key' => $comp['key'],
                'type' => 'competitor',
                'name' => $comp['name'],
                'aliases' => $comp['aliases'] ?? [],
                'domains' => $comp['domains'] ?? [],
                'ambiguity_warnings' => $comp['ambiguity_warnings'] ?? [],
                'terms' => array_map(fn (string $t): array => [
                    'term' => $t,
                    'ambiguous' => $this->entityConfigService->ambiguityReason($t) !== null,
                ], $compTerms),
            ];
        }

        return $descriptors;
    }
}
