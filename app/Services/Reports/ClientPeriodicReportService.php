<?php

namespace App\Services\Reports;

use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Article;
use App\Models\ArticlePublication;
use App\Models\ManualPublication;
use App\Models\Project;
use App\Models\ProjectPeriodicReport;
use App\Models\ProjectSiteAudit;
use App\Models\SkillExecution;
use App\Services\Geo\AiVisibility\AiVisibilityEntityConfigService;
use App\Support\ArticleAssetClassifier;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * GEO-06：一键客户周期战报确定性快照聚合服务。
 *
 * 核心红线：
 *  1. 零额外模型调用、零外部网络请求：完全基于本项目已入库证据做确定性聚合；
 *  2. 不可变冻结快照：创建时将统计指标、run IDs、问集/配置/实体版本、样本与信源明细、
 *     已完成工作及同口径对比一次性冻结进 snapshot_payload；重开或重导历史战报只读该快照；
 *  3. 反误导与缺数诚实标注：分母为 0 一律返回 null（展示「缺数 / 无样本」，不做 0% 伪装），
 *     SOV 明确标注为样本回答声量而非市场份额，不画虚构曲线、不编造归因结论；
 *  4. 同口径对比守卫：仅当上期对比快照与本期具有相同 (question_set_version_id, config_version)
 *     时才计算差值并提示「时间上同时变化，不证明单一动作因果」；跨口径一律标 comparable=false；
 *  5. 严格区分真实已公开链接与草稿/未公开：仅合法 http(s) 且终态已发布的记录进入已发布清单。
 */
final class ClientPeriodicReportService
{
    private const MAX_PERIOD_DAYS = 366;

    private const EXCERPT_MAX_CHARS = 220;

    private const MAX_REPRESENTATIVE_EXCERPTS = 8;

    private const MAX_WORK_ITEMS_PER_SECTION = 200;

    public function __construct(
        private readonly AiVisibilityAnalyticsService $analyticsService,
        private readonly AiVisibilitySovCitationService $sovCitationService,
        private readonly AiVisibilityEntityConfigService $entityConfigService,
    ) {}

    /**
     * 获取当前项目的可选同口径切片与历史周期战报列表。
     *
     * @return array<string, mixed>
     */
    public function listForProject(Project $project, int $limit = 30): array
    {
        $this->assertTenantOwnership($project);

        $cohortsSummary = $this->analyticsService->cohortsSummary($project);
        $availableCohorts = array_map(static function (array $cohort): array {
            $denom = is_array($cohort['denominator'] ?? null) ? $cohort['denominator'] : [];

            return [
                'cohort_key' => (string) ($cohort['cohort_key'] ?? ''),
                'question_set_id' => $cohort['question_set_id'] ?? null,
                'question_set_name' => $cohort['question_set_name'] ?? null,
                'question_set_version_id' => $cohort['question_set_version_id'] ?? null,
                'version_number' => $cohort['version_number'] ?? null,
                'locale' => $cohort['locale'] ?? 'zh-CN',
                'config_version' => $cohort['config_version'] ?? null,
                'provider' => $cohort['provider'] ?? null,
                'model' => $cohort['model'] ?? null,
                'batch_count' => (int) ($cohort['batch_count'] ?? 0),
                'planned_count' => (int) ($denom['planned_count'] ?? 0),
                'qualified_completed_count' => (int) ($denom['qualified_completed_count'] ?? 0),
                'latest_run_at' => $cohort['latest_run_at'] ?? null,
            ];
        }, $cohortsSummary['cohorts'] ?? []);

        $clampedLimit = min(50, max(1, $limit));
        $reports = ProjectPeriodicReport::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->limit($clampedLimit)
            ->get();

        $latest = $reports->first();

        return [
            'data' => $reports->map(fn (ProjectPeriodicReport $row): array => $this->serializeSummary($row))->values()->all(),
            'latest' => $latest instanceof ProjectPeriodicReport ? $this->serializeDetail($latest) : null,
            'available_cohorts' => array_values($availableCohorts),
            'unversioned_runs_count' => (int) ($cohortsSummary['unversioned_runs_count'] ?? 0),
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'brand_name' => $project->brand_name,
                'brand_url' => $project->brand_url,
            ],
        ];
    }

    /**
     * 冻结当前时刻数据库确定性证据并创建不可变周期战报。
     *
     * @param  array<string, mixed>  $input
     */
    public function createReport(Project $project, array $input, ?int $createdBy = null): ProjectPeriodicReport
    {
        $this->assertTenantOwnership($project);

        [$periodStart, $periodEnd, $startAt, $endExclusiveAt] = $this->parsePeriodWindow(
            (string) ($input['period_start'] ?? ''),
            (string) ($input['period_end'] ?? ''),
        );

        [$requestedSetId, $requestedVersionId, $requestedConfigVersion] = $this->parseRequestedCohort($project, $input);

        $baselineReport = null;
        if (isset($input['baseline_report_id']) && $input['baseline_report_id'] !== null && $input['baseline_report_id'] !== '') {
            $baselineId = (int) $input['baseline_report_id'];
            $baselineReport = ProjectPeriodicReport::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereKey($baselineId)
                ->first();

            if (! $baselineReport instanceof ProjectPeriodicReport) {
                throw ValidationException::withMessages([
                    'baseline_report_id' => ['所选上期对比战报不存在或不属于当前项目。'],
                ]);
            }
        }

        $notesSummary = $this->cleanOptionalText($input['notes_summary'] ?? null, 5000);
        $notesLimitations = $this->cleanOptionalText($input['notes_limitations'] ?? null, 5000);
        $notesNextActions = $this->cleanOptionalText($input['notes_next_actions'] ?? null, 5000);

        $rawTitle = trim((string) ($input['title'] ?? ''));
        $defaultBrandOrProject = trim((string) ($project->brand_name ?: $project->name ?: '客户项目'));
        $title = $rawTitle !== ''
            ? mb_substr($rawTitle, 0, 200, 'UTF-8')
            : mb_substr($defaultBrandOrProject.' 周期战报（'.$periodStart.' 至 '.$periodEnd.'）', 0, 200, 'UTF-8');

        $generatedAt = CarbonImmutable::now('UTC');
        $entityConfig = $this->entityConfigService->resolve($project);

        $monitoringSnapshot = $this->buildMonitoringSnapshot(
            project: $project,
            entityConfig: $entityConfig,
            startAt: $startAt,
            endExclusiveAt: $endExclusiveAt,
            requestedSetId: $requestedSetId,
            requestedVersionId: $requestedVersionId,
            requestedConfigVersion: $requestedConfigVersion,
        );

        $finalSetId = $monitoringSnapshot['cohort']['question_set_id'] ?? null;
        $finalVersionId = $monitoringSnapshot['cohort']['question_set_version_id'] ?? null;
        $finalConfigVersion = $monitoringSnapshot['cohort']['config_version'] ?? null;

        $completedWork = $this->buildCompletedWorkSnapshot(
            project: $project,
            startAt: $startAt,
            endExclusiveAt: $endExclusiveAt,
        );

        $comparison = $this->buildComparisonSnapshot(
            currentMonitoring: $monitoringSnapshot,
            currentVersionId: $finalVersionId,
            currentConfigVersion: $finalConfigVersion,
            baselineReport: $baselineReport,
        );

        $snapshotPayload = [
            'schema_version' => 'geo06_snapshot_v1',
            'rule_version' => ProjectPeriodicReport::RULE_VERSION,
            'generated_at' => $generatedAt->toIso8601String(),
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'brand_name' => $entityConfig['brand_name'] !== '' ? $entityConfig['brand_name'] : $project->brand_name,
                'brand_url' => self::sanitizeHttpUrl($project->brand_url),
            ],
            'period' => [
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'window_start_utc' => $startAt->toIso8601String(),
                'window_end_exclusive_utc' => $endExclusiveAt->toIso8601String(),
            ],
            'disclaimers' => [
                'sov_scope' => '样本回答声量（SOV）仅统计本项目已采集联网回答中的实体提及命中占比，绝非市场份额或真实行业市占率。',
                'api_sampling_boundary' => '监测样本来自模型供应商官方联网 API 采样，受采样时间、地区与模型版本影响，不代表消费端 App 全量排名。',
                'no_fabricated_effect' => '本战报完全基于项目已入库记录确定性汇总（0 次额外模型调用）；无数据直接标注「缺数 / 无样本」，不做 0% 伪装，不编造因果归因或虚构趋势曲线。',
                'publication_boundary' => '「真实已公开链接」仅计入状态已完成且具备合法 http(s) 公开地址的发布记录；草稿、仅接收或无公开链接一律单列为「草稿/未公开」。',
            ],
            'monitoring' => $monitoringSnapshot,
            'completed_work' => $completedWork,
            'comparison' => $comparison,
            'notes' => [
                'summary' => $notesSummary,
                'limitations' => $notesLimitations,
                'next_actions' => $notesNextActions,
            ],
        ];

        return ProjectPeriodicReport::query()->create([
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'created_by' => $createdBy,
            'title' => $title,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'question_set_id' => $finalSetId,
            'question_set_version_id' => $finalVersionId,
            'config_version' => $finalConfigVersion,
            'baseline_report_id' => $baselineReport?->id,
            'rule_version' => ProjectPeriodicReport::RULE_VERSION,
            'snapshot_payload' => $snapshotPayload,
            'notes_summary' => $notesSummary,
            'notes_limitations' => $notesLimitations,
            'notes_next_actions' => $notesNextActions,
            'generated_at' => $generatedAt,
        ]);
    }

    /**
     * 序列化战报列表摘要（全部核心数字直接读自冻结的 snapshot_payload）。
     *
     * @return array<string, mixed>
     */
    public function serializeSummary(ProjectPeriodicReport $report): array
    {
        $payload = is_array($report->snapshot_payload) ? $report->snapshot_payload : [];
        $monitoring = is_array($payload['monitoring'] ?? null) ? $payload['monitoring'] : [];
        $denom = is_array($monitoring['denominator'] ?? null) ? $monitoring['denominator'] : [];
        $cohort = is_array($monitoring['cohort'] ?? null) ? $monitoring['cohort'] : [];
        $work = is_array($payload['completed_work'] ?? null) ? $payload['completed_work'] : [];
        $comparison = is_array($payload['comparison'] ?? null) ? $payload['comparison'] : [];

        return [
            'id' => $report->id,
            'project_id' => $report->project_id,
            'title' => $report->title,
            'period_start' => $report->period_start?->format('Y-m-d') ?? ($payload['period']['period_start'] ?? null),
            'period_end' => $report->period_end?->format('Y-m-d') ?? ($payload['period']['period_end'] ?? null),
            'question_set_id' => $report->question_set_id,
            'question_set_version_id' => $report->question_set_version_id,
            'version_number' => $cohort['version_number'] ?? null,
            'question_set_name' => $cohort['question_set_name'] ?? null,
            'config_version' => $report->config_version,
            'entity_config_version' => $monitoring['entity_config']['entity_config_version'] ?? null,
            'baseline_report_id' => $report->baseline_report_id,
            'rule_version' => $report->rule_version,
            'monitoring_status' => $monitoring['status'] ?? 'missing_data',
            'monitoring_status_label' => $monitoring['status_label'] ?? '监测缺数 / 无样本',
            'planned_count' => (int) ($denom['planned_count'] ?? 0),
            'qualified_completed_count' => (int) ($denom['qualified_completed_count'] ?? 0),
            'coverage_rate' => $denom['coverage_rate'] ?? null,
            'verified_public_links_count' => (int) ($work['publications']['verified_public_count'] ?? 0),
            'draft_or_unpublished_count' => (int) ($work['publications']['draft_or_unpublished_count'] ?? 0),
            'completed_skills_count' => (int) ($work['skill_executions']['completed_count'] ?? 0),
            'site_audits_count' => (int) ($work['site_audits']['total_count'] ?? 0),
            'has_baseline' => (bool) ($comparison['has_baseline'] ?? false),
            'comparable' => (bool) ($comparison['comparable'] ?? false),
            'generated_at' => $report->generated_at?->toIso8601String() ?? ($payload['generated_at'] ?? null),
        ];
    }

    /**
     * 序列化完整冻结战报详情（严格只读 snapshot_payload，绝不二次查询实时表）。
     *
     * @return array<string, mixed>
     */
    public function serializeDetail(ProjectPeriodicReport $report): array
    {
        return [
            ...$this->serializeSummary($report),
            'notes_summary' => $report->notes_summary,
            'notes_limitations' => $report->notes_limitations,
            'notes_next_actions' => $report->notes_next_actions,
            'snapshot_payload' => is_array($report->snapshot_payload) ? $report->snapshot_payload : [],
        ];
    }

    /**
     * 严格校验并返回合法的 http/https 绝对 URL；任何危险协议（如 javascript:/data:/file:）或无 host 字符串一律返回 null。
     */
    public static function sanitizeHttpUrl(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F\s]/', $trimmed) === 1) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower(trim((string) $parts['host'], '.'));
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $port = isset($parts['port']) ? ':'.(int) $parts['port'] : '';
        $path = (string) ($parts['path'] ?? '');
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';
        $fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#'.$parts['fragment'] : '';

        return $scheme.'://'.$host.$port.$path.$query.$fragment;
    }

    // ── 内部构建：监测快照 ──────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $entityConfig
     * @return array<string, mixed>
     */
    private function buildMonitoringSnapshot(
        Project $project,
        array $entityConfig,
        CarbonImmutable $startAt,
        CarbonImmutable $endExclusiveAt,
        ?int $requestedSetId,
        ?int $requestedVersionId,
        ?string $requestedConfigVersion,
    ): array {
        $periodRuns = AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('created_at', '>=', $startAt)
            ->where('created_at', '<', $endExclusiveAt)
            ->orderByDesc('created_at')
            ->orderBy('question_index')
            ->orderBy('id')
            ->get();

        $unversionedRuns = $periodRuns->filter(static fn (AiVisibilityRun $r): bool => $r->question_set_version_id === null
            || $r->config_version === null
            || trim((string) $r->config_version) === ''
        )->values();

        $versionedRuns = $periodRuns->filter(static fn (AiVisibilityRun $r): bool => $r->question_set_version_id !== null
            && $r->config_version !== null
            && trim((string) $r->config_version) !== ''
        )->values();

        $selectedRuns = collect();
        $selectedSetId = $requestedSetId;
        $selectedVersionId = $requestedVersionId;
        $selectedConfigVersion = $requestedConfigVersion;
        $excludedOtherCohortCount = 0;

        if ($requestedVersionId !== null && $requestedConfigVersion !== null) {
            $selectedRuns = $versionedRuns->filter(
                static fn (AiVisibilityRun $r): bool => (int) $r->question_set_version_id === $requestedVersionId
                    && (string) $r->config_version === $requestedConfigVersion,
            )->values();
            $excludedOtherCohortCount = $versionedRuns->count() - $selectedRuns->count();
        } else {
            $groupedByCohort = $versionedRuns->groupBy(
                static fn (AiVisibilityRun $r): string => $r->question_set_version_id.'|'.$r->config_version,
            );

            if ($groupedByCohort->count() > 1) {
                throw ValidationException::withMessages([
                    'cohort_key' => ['所选周期内存在多个不同口径的监测切片（不同问集版本或模型配置），严禁混算平均；请先选择一个固定同口径切片。'],
                ]);
            }

            if ($groupedByCohort->count() === 1) {
                /** @var Collection<int, AiVisibilityRun> $onlyGroup */
                $onlyGroup = $groupedByCohort->first();
                $firstRun = $onlyGroup->first();
                $selectedRuns = $onlyGroup->values();
                $selectedSetId = $firstRun->question_set_id;
                $selectedVersionId = (int) $firstRun->question_set_version_id;
                $selectedConfigVersion = (string) $firstRun->config_version;
            }
        }

        $frozenEntityMeta = $this->compactEntityConfig($entityConfig);

        $versionModel = $selectedVersionId !== null
            ? AiVisibilityQuestionSetVersion::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereKey($selectedVersionId)
                ->first()
            : null;

        if ($selectedSetId === null && $versionModel !== null) {
            $selectedSetId = $versionModel->question_set_id;
        }

        $setModel = $selectedSetId !== null
            ? AiVisibilityQuestionSet::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereKey($selectedSetId)
                ->first()
            : null;

        if ($selectedRuns->isEmpty()) {
            $isUnversionedOnly = $selectedVersionId === null && $unversionedRuns->isNotEmpty();

            return [
                'has_data' => false,
                'status' => $isUnversionedOnly ? 'unversioned_only' : 'missing_data',
                'status_label' => $isUnversionedOnly
                    ? '监测缺数（本期仅有非固定问集自由提问，不混入同口径声量）'
                    : '监测缺数 / 无样本',
                'run_ids' => [],
                'batch_ids' => [],
                'unversioned_runs_in_period_count' => $unversionedRuns->count(),
                'excluded_other_cohort_runs_count' => $excludedOtherCohortCount,
                'cohort' => [
                    'cohort_key' => ($selectedVersionId !== null && $selectedConfigVersion !== null)
                        ? ($selectedVersionId.':'.$selectedConfigVersion)
                        : null,
                    'question_set_id' => $selectedSetId,
                    'question_set_name' => $setModel?->name,
                    'question_set_version_id' => $selectedVersionId,
                    'version_number' => $versionModel?->version_number,
                    'locale' => $versionModel?->locale,
                    'config_version' => $selectedConfigVersion,
                    'provider' => null,
                    'model' => null,
                ],
                'entity_config' => $frozenEntityMeta,
                'denominator' => $this->emptyDenominator(),
                'strata' => [
                    'unbranded' => $this->emptyStratum('unbranded', $entityConfig),
                    'branded' => $this->emptyStratum('branded', $entityConfig),
                ],
                'citation_leaderboards' => [
                    'qualified_runs_count' => 0,
                    'verifiable_runs_count' => 0,
                    'retrieval_hosts' => [],
                    'answer_citation_hosts' => [],
                    'hosts' => [],
                    'urls' => [],
                ],
                'opportunities' => [
                    'status' => 'missing_data',
                    'disclaimer' => '本期无固定问集监测样本，暂不生成信源缺口机会项。',
                    'items' => [],
                ],
                'representative_excerpts' => [],
                'samples' => [],
                'source_rows' => [],
            ];
        }

        $runIds = $selectedRuns->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();
        $batchIds = $selectedRuns->pluck('batch_id')->map(static fn ($b): string => (string) $b)->unique()->values()->all();

        $sourcesByRun = AiVisibilitySource::query()
            ->where('tenant_id', $project->tenant_id)
            ->whereIn('run_id', $runIds)
            ->orderBy('rank')
            ->orderBy('id')
            ->get()
            ->groupBy('run_id');

        $cohortSlice = $this->resolvePeriodCohortSlice(
            project: $project,
            selectedRuns: $selectedRuns,
            questionSetId: $selectedSetId,
            questionSetVersionId: (int) $selectedVersionId,
            configVersion: (string) $selectedConfigVersion,
            batchIds: $batchIds,
        );

        [$samples, $sourceRows, $excerpts] = $this->buildFrozenRunAndSourceDetails(
            selectedRuns: $selectedRuns,
            sourcesByRun: $sourcesByRun,
            entityConfig: $entityConfig,
        );

        $latestRun = $selectedRuns->first();
        $citationMining = is_array($cohortSlice['citation_mining'] ?? null)
            ? $cohortSlice['citation_mining']
            : ['qualified_runs_count' => 0, 'verifiable_runs_count' => 0, 'hosts' => [], 'urls' => []];

        $hosts = array_values($citationMining['hosts'] ?? []);
        $retrievalHosts = array_values(array_filter(
            $hosts,
            static fn (array $h): bool => (int) ($h['retrieval_run_count'] ?? 0) > 0,
        ));
        usort($retrievalHosts, static fn (array $a, array $b): int => ($b['retrieval_run_count'] <=> $a['retrieval_run_count']) ?: strcmp((string) $a['host'], (string) $b['host']));

        $answerCitationHosts = array_values(array_filter(
            $hosts,
            static fn (array $h): bool => (int) ($h['answer_citation_run_count'] ?? 0) > 0,
        ));
        usort($answerCitationHosts, static fn (array $a, array $b): int => ($b['answer_citation_run_count'] <=> $a['answer_citation_run_count']) ?: strcmp((string) $a['host'], (string) $b['host']));

        $denom = $cohortSlice['denominator'] ?? $this->emptyDenominator();
        $qualifiedTotal = (int) ($denom['qualified_completed_count'] ?? 0);

        return [
            'has_data' => true,
            'status' => $qualifiedTotal > 0 ? 'ready' : 'no_qualified_samples',
            'status_label' => $qualifiedTotal > 0
                ? '已冻结同口径监测样本'
                : '本期已发起采样但有效合格联网样本为 0（缺数）',
            'run_ids' => $runIds,
            'batch_ids' => $batchIds,
            'unversioned_runs_in_period_count' => $unversionedRuns->count(),
            'excluded_other_cohort_runs_count' => $excludedOtherCohortCount,
            'cohort' => [
                'cohort_key' => $selectedVersionId.':'.$selectedConfigVersion,
                'question_set_id' => $selectedSetId,
                'question_set_name' => $cohortSlice['question_set_name'] ?? $setModel?->name ?? ('固定问集 #'.$selectedSetId),
                'question_set_version_id' => $selectedVersionId,
                'version_number' => $cohortSlice['version_number'] ?? $versionModel?->version_number,
                'locale' => $cohortSlice['locale'] ?? $latestRun->locale ?? $versionModel?->locale ?? 'zh-CN',
                'config_version' => $selectedConfigVersion,
                'provider' => $cohortSlice['provider'] ?? $latestRun->provider,
                'model' => $cohortSlice['model'] ?? $latestRun->model,
            ],
            'entity_config' => $frozenEntityMeta,
            'denominator' => $denom,
            'strata' => [
                'unbranded' => $cohortSlice['strata']['unbranded'] ?? $this->emptyStratum('unbranded', $entityConfig),
                'branded' => $cohortSlice['strata']['branded'] ?? $this->emptyStratum('branded', $entityConfig),
            ],
            'citation_leaderboards' => [
                'qualified_runs_count' => (int) ($citationMining['qualified_runs_count'] ?? 0),
                'verifiable_runs_count' => (int) ($citationMining['verifiable_runs_count'] ?? 0),
                'retrieval_hosts' => array_slice($retrievalHosts, 0, 25),
                'answer_citation_hosts' => array_slice($answerCitationHosts, 0, 25),
                'hosts' => array_slice($hosts, 0, 30),
                'urls' => array_slice(array_values($citationMining['urls'] ?? []), 0, 30),
            ],
            'opportunities' => $cohortSlice['opportunities'] ?? [
                'status' => 'none',
                'disclaimer' => '',
                'items' => [],
            ],
            'representative_excerpts' => $excerpts,
            'samples' => $samples,
            'source_rows' => $sourceRows,
        ];
    }

    /**
     * 只读调用 AiVisibilitySovCitationService 获取当前周期内所选同口径运行切片的聚合结果。
     *
     * - 若该同口径在全项目的运行集合恰好等于本期运行集合，或本期仅含单个完整批次，直接复用单次 analyze()；
     * - 若同口径在周期外也有历史批次且本期包含多个完整批次，对本期各独立 batch 分别调用 analyze() 后做确定性无损归并。
     *
     * @param  Collection<int, AiVisibilityRun>  $selectedRuns
     * @param  list<string>  $batchIds
     * @return array<string, mixed>
     */
    private function resolvePeriodCohortSlice(
        Project $project,
        Collection $selectedRuns,
        ?int $questionSetId,
        int $questionSetVersionId,
        string $configVersion,
        array $batchIds,
    ): array {
        $selectedIdsSorted = $selectedRuns->pluck('id')->map(static fn ($id): int => (int) $id)->sort()->values()->all();

        $allCohortIdsSorted = AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('question_set_version_id', $questionSetVersionId)
            ->where('config_version', $configVersion)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->sort()
            ->values()
            ->all();

        if ($allCohortIdsSorted === $selectedIdsSorted) {
            $analyzed = $this->sovCitationService->analyze(
                project: $project,
                questionSetId: $questionSetId,
                questionSetVersionId: $questionSetVersionId,
                configVersion: $configVersion,
            );

            return $analyzed['cohorts'][0] ?? [];
        }

        if (count($batchIds) === 1) {
            $batchRunIdsSorted = AiVisibilityRun::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->where('batch_id', $batchIds[0])
                ->where('question_set_version_id', $questionSetVersionId)
                ->where('config_version', $configVersion)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->sort()
                ->values()
                ->all();

            if ($batchRunIdsSorted === $selectedIdsSorted) {
                $analyzed = $this->sovCitationService->analyze(
                    project: $project,
                    questionSetId: $questionSetId,
                    questionSetVersionId: $questionSetVersionId,
                    configVersion: $configVersion,
                    batchId: $batchIds[0],
                );

                return $analyzed['cohorts'][0] ?? [];
            }
        }

        $batchSlices = [];
        foreach ($batchIds as $batchId) {
            $analyzed = $this->sovCitationService->analyze(
                project: $project,
                questionSetId: $questionSetId,
                questionSetVersionId: $questionSetVersionId,
                configVersion: $configVersion,
                batchId: $batchId,
            );
            if (! empty($analyzed['cohorts'][0])) {
                $batchSlices[] = $analyzed['cohorts'][0];
            }
        }

        return $batchSlices !== [] ? $this->mergeDisjointBatchSlices($batchSlices) : [];
    }

    /**
     * 归并同一 (question_set_version_id, config_version) 下互不重叠的多个批次切片。
     * 因为每个 run 只归属唯一 batch_id，各批次的回答计数可精确线性相加并重算比率。
     *
     * @param  list<array<string, mixed>>  $slices
     * @return array<string, mixed>
     */
    private function mergeDisjointBatchSlices(array $slices): array
    {
        $first = $slices[0];
        $denom = $this->sumDenominators(array_column($slices, 'denominator'));

        $unbrandedSlices = array_map(static fn (array $s): array => $s['strata']['unbranded'] ?? [], $slices);
        $brandedSlices = array_map(static fn (array $s): array => $s['strata']['branded'] ?? [], $slices);

        $batches = [];
        foreach ($slices as $s) {
            foreach ($s['batches'] ?? [] as $b) {
                $batches[] = $b;
            }
        }

        return [
            ...$first,
            'batch_count' => count($batches),
            'batches' => $batches,
            'denominator' => $denom,
            'strata' => [
                'unbranded' => $this->mergeStratumSlices('unbranded', $unbrandedSlices),
                'branded' => $this->mergeStratumSlices('branded', $brandedSlices),
            ],
            'citation_mining' => $this->mergeLeaderboardSlices(array_column($slices, 'citation_mining')),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $denoms
     * @return array<string, mixed>
     */
    private function sumDenominators(array $denoms): array
    {
        $planned = 0;
        $qualified = 0;
        $failed = 0;
        $unknown = 0;
        $noSearch = 0;
        $emptyAnswer = 0;
        $inProgress = 0;

        foreach ($denoms as $d) {
            $planned += (int) ($d['planned_count'] ?? 0);
            $qualified += (int) ($d['qualified_completed_count'] ?? 0);
            $failed += (int) ($d['failed_count'] ?? 0);
            $unknown += (int) ($d['unknown_count'] ?? 0);
            $noSearch += (int) ($d['no_search_count'] ?? 0);
            $emptyAnswer += (int) ($d['empty_answer_count'] ?? 0);
            $inProgress += (int) ($d['in_progress_count'] ?? 0);
        }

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
     * @param  list<array<string, mixed>>  $stratumSlices
     * @return array<string, mixed>
     */
    private function mergeStratumSlices(string $stratum, array $stratumSlices): array
    {
        $first = $stratumSlices[0] ?? [];
        $denominator = $this->sumDenominators(array_column($stratumSlices, 'denominator'));
        $qualifiedCount = $denominator['qualified_completed_count'];

        $verifiableCount = 0;
        $unverifiableCount = 0;
        $orphanCount = 0;
        $noAnchorCount = 0;
        $totalEntityMentions = 0;

        foreach ($stratumSlices as $s) {
            $cit = $s['citations'] ?? [];
            $verifiableCount += (int) ($cit['verifiable_runs_count'] ?? 0);
            $unverifiableCount += (int) ($cit['unverifiable_runs_count'] ?? 0);
            $orphanCount += (int) ($cit['unverifiable_breakdown']['orphan_markers_count'] ?? 0);
            $noAnchorCount += (int) ($cit['unverifiable_breakdown']['sources_without_inline_anchors_count'] ?? 0);
            $totalEntityMentions += (int) ($s['sov']['total_entity_mentions'] ?? 0);
        }

        $templateEntities = $first['sov']['entities'] ?? [];
        $mergedEntities = [];

        foreach ($templateEntities as $idx => $baseEnt) {
            $key = $baseEnt['entity_key'];
            $configured = (bool) ($baseEnt['configured'] ?? false);
            $hasDomains = ($baseEnt['domains'] ?? []) !== [];

            $mentionedSum = 0;
            $ambiguousSum = 0;
            $retrievalSum = 0;
            $citationSum = 0;
            $verifiableCitationSum = 0;
            $evidence = [];

            foreach ($stratumSlices as $s) {
                $ent = collect($s['sov']['entities'] ?? [])->firstWhere('entity_key', $key) ?? ($s['sov']['entities'][$idx] ?? []);
                $mentionedSum += (int) ($ent['mentioned_runs_count'] ?? 0);
                $ambiguousSum += (int) ($ent['ambiguous_mentions_count'] ?? 0);
                $retrievalSum += (int) ($ent['retrieval_domain_runs_count'] ?? 0);
                $citationSum += (int) ($ent['answer_citation_runs_count'] ?? 0);
                $sVerifiable = (int) ($s['citations']['verifiable_runs_count'] ?? 0);
                if ($hasDomains && $sVerifiable > 0 && isset($ent['answer_citation_rate']) && $ent['answer_citation_rate'] !== null) {
                    $verifiableCitationSum += (int) round(((float) $ent['answer_citation_rate']) * $sVerifiable);
                }
                foreach ($ent['evidence_runs'] ?? [] as $ev) {
                    if (count($evidence) < 10) {
                        $evidence[] = $ev;
                    }
                }
            }

            $mergedEntities[] = [
                ...$baseEnt,
                'mentioned_runs_count' => $configured ? $mentionedSum : null,
                'mention_rate' => ($configured && $qualifiedCount > 0) ? round($mentionedSum / $qualifiedCount, 4) : null,
                'sov' => ($configured && $totalEntityMentions > 0) ? round($mentionedSum / $totalEntityMentions, 4) : null,
                'ambiguous_mentions_count' => $ambiguousSum,
                'retrieval_domain_runs_count' => $hasDomains ? $retrievalSum : null,
                'retrieval_domain_rate' => ($hasDomains && $qualifiedCount > 0) ? round($retrievalSum / $qualifiedCount, 4) : null,
                'answer_citation_runs_count' => $hasDomains ? $citationSum : null,
                'answer_citation_rate' => ($hasDomains && $verifiableCount > 0) ? round($verifiableCitationSum / $verifiableCount, 4) : null,
                'evidence_runs' => $evidence,
            ];
        }

        $brandRow = collect($mergedEntities)->firstWhere('entity_key', 'brand');
        $brandDomainsConfirmed = (bool) ($first['citations']['brand_domains_confirmed'] ?? false);

        return [
            'stratum' => $stratum,
            'denominator' => $denominator,
            'sov' => [
                'scope_disclaimer' => '样本回答声量（SOV），非市场份额',
                'entity_config_version' => $first['sov']['entity_config_version'] ?? null,
                'qualified_runs_count' => $qualifiedCount,
                'total_entity_mentions' => $totalEntityMentions,
                'entities' => $mergedEntities,
            ],
            'citations' => [
                'qualified_runs_count' => $qualifiedCount,
                'verifiable_runs_count' => $verifiableCount,
                'unverifiable_runs_count' => $unverifiableCount,
                'unverifiable_breakdown' => [
                    'orphan_markers_count' => $orphanCount,
                    'sources_without_inline_anchors_count' => $noAnchorCount,
                ],
                'brand_domains_confirmed' => $brandDomainsConfirmed,
                'brand_cited_runs_count' => $brandDomainsConfirmed ? ($brandRow['answer_citation_runs_count'] ?? 0) : null,
                'brand_answer_citation_rate' => $brandDomainsConfirmed ? ($brandRow['answer_citation_rate'] ?? null) : null,
                'brand_retrieval_runs_count' => $brandDomainsConfirmed ? ($brandRow['retrieval_domain_runs_count'] ?? 0) : null,
                'brand_retrieval_rate' => $brandDomainsConfirmed ? ($brandRow['retrieval_domain_rate'] ?? null) : null,
            ],
            'sources' => $this->mergeLeaderboardSlices(array_column($stratumSlices, 'sources')),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $boards
     * @return array<string, mixed>
     */
    private function mergeLeaderboardSlices(array $boards): array
    {
        $qualifiedCount = 0;
        $verifiableCount = 0;
        $hostMap = [];
        $urlMap = [];

        foreach ($boards as $board) {
            $qualifiedCount += (int) ($board['qualified_runs_count'] ?? 0);
            $verifiableCount += (int) ($board['verifiable_runs_count'] ?? 0);

            foreach ($board['hosts'] ?? [] as $h) {
                $host = (string) ($h['host'] ?? '');
                if ($host === '') {
                    continue;
                }
                if (! isset($hostMap[$host])) {
                    $hostMap[$host] = $h;
                } else {
                    $hostMap[$host]['retrieval_run_count'] += (int) ($h['retrieval_run_count'] ?? 0);
                    $hostMap[$host]['answer_citation_run_count'] += (int) ($h['answer_citation_run_count'] ?? 0);
                    $hostMap[$host]['unbranded_retrieval_run_count'] += (int) ($h['unbranded_retrieval_run_count'] ?? 0);
                    $hostMap[$host]['branded_retrieval_run_count'] += (int) ($h['branded_retrieval_run_count'] ?? 0);
                }
                $hostMap[$host]['retrieval_rate'] = $qualifiedCount > 0
                    ? round($hostMap[$host]['retrieval_run_count'] / $qualifiedCount, 4)
                    : null;
                $hostMap[$host]['answer_citation_rate'] = $verifiableCount > 0
                    ? round($hostMap[$host]['answer_citation_run_count'] / $verifiableCount, 4)
                    : null;
            }

            foreach ($board['urls'] ?? [] as $u) {
                $url = (string) ($u['url'] ?? '');
                if ($url === '') {
                    continue;
                }
                if (! isset($urlMap[$url])) {
                    $urlMap[$url] = $u;
                } else {
                    $urlMap[$url]['retrieval_run_count'] += (int) ($u['retrieval_run_count'] ?? 0);
                    $urlMap[$url]['answer_citation_run_count'] += (int) ($u['answer_citation_run_count'] ?? 0);
                    $urlMap[$url]['unbranded_retrieval_run_count'] += (int) ($u['unbranded_retrieval_run_count'] ?? 0);
                    $urlMap[$url]['branded_retrieval_run_count'] += (int) ($u['branded_retrieval_run_count'] ?? 0);
                }
                $urlMap[$url]['retrieval_rate'] = $qualifiedCount > 0
                    ? round($urlMap[$url]['retrieval_run_count'] / $qualifiedCount, 4)
                    : null;
                $urlMap[$url]['answer_citation_rate'] = $verifiableCount > 0
                    ? round($urlMap[$url]['answer_citation_run_count'] / $verifiableCount, 4)
                    : null;
            }
        }

        $hosts = array_values($hostMap);
        usort($hosts, static fn (array $a, array $b): int => (($b['answer_citation_run_count'] * 2 + $b['retrieval_run_count']) <=> ($a['answer_citation_run_count'] * 2 + $a['retrieval_run_count'])) ?: strcmp($a['host'], $b['host']));

        $urls = array_values($urlMap);
        usort($urls, static fn (array $a, array $b): int => (($b['answer_citation_run_count'] * 2 + $b['retrieval_run_count']) <=> ($a['answer_citation_run_count'] * 2 + $a['retrieval_run_count'])) ?: strcmp($a['url'], $b['url']));

        return [
            'qualified_runs_count' => $qualifiedCount,
            'verifiable_runs_count' => $verifiableCount,
            'hosts' => $hosts,
            'urls' => $urls,
        ];
    }

    /**
     * 为 CSV/JSON 明细导出与 HTML 代表回答摘录冻结逐 run 与逐信源记录。
     *
     * @param  Collection<int, AiVisibilityRun>  $selectedRuns
     * @param  Collection<int, Collection<int, AiVisibilitySource>>  $sourcesByRun
     * @param  array<string, mixed>  $entityConfig
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>}
     */
    private function buildFrozenRunAndSourceDetails(
        Collection $selectedRuns,
        Collection $sourcesByRun,
        array $entityConfig,
    ): array {
        $brandTerms = $entityConfig['brand_terms'] ?? [];
        $brandDomains = $entityConfig['brand_domains'] ?? [];
        $competitors = $entityConfig['competitors'] ?? [];

        $samples = [];
        $sourceRows = [];
        $qualifiedCandidates = [];

        foreach ($selectedRuns as $run) {
            /** @var Collection<int, AiVisibilitySource> $runSources */
            $runSources = $sourcesByRun->get($run->id, collect());
            $bucket = $this->classifyRunBucket($run, $runSources);
            $qualified = $bucket === 'qualified';
            $answerText = (string) ($run->answer_text ?? '');
            $brandType = $run->is_branded === null ? null : ($run->is_branded ? 'branded' : 'unbranded');

            $brandMentioned = null;
            $competitorsMentioned = [];
            $excerpt = null;
            $retrievalItems = [];
            $citationItems = [];
            $citationStatus = 'not_qualified';

            if ($qualified) {
                $brandMatch = $brandTerms !== [] ? $this->firstMatchedTerm($answerText, $brandTerms) : null;
                $brandMentioned = $brandTerms !== [] ? ($brandMatch !== null) : null;
                foreach ($competitors as $comp) {
                    $cTerms = $comp['terms'] ?? [];
                    if ($cTerms !== [] && $this->firstMatchedTerm($answerText, $cTerms) !== null) {
                        $competitorsMentioned[] = (string) $comp['name'];
                    }
                }
                $excerpt = $this->makeExcerpt($answerText, $brandMatch);

                $retrievalByUrl = [];
                foreach ($runSources as $src) {
                    $safeUrl = self::sanitizeHttpUrl($src->url);
                    if ($safeUrl === null) {
                        continue;
                    }
                    $urlKey = $this->stripFragment($safeUrl);
                    if (isset($retrievalByUrl[$urlKey])) {
                        continue;
                    }
                    $host = strtolower(trim((string) parse_url($urlKey, PHP_URL_HOST), '.'));
                    $owner = $this->resolveHostOwner($host, $entityConfig['brand_name'] ?? '', $brandDomains, $competitors);
                    $retrievalByUrl[$urlKey] = [
                        'url_key' => $urlKey,
                        'url' => $urlKey,
                        'host' => $host,
                        'title' => $src->title ? mb_substr(trim((string) $src->title), 0, 200, 'UTF-8') : null,
                        'site_name' => $src->site_name ? mb_substr(trim((string) $src->site_name), 0, 120, 'UTF-8') : null,
                        'ownership' => $owner['ownership'],
                        'owner_name' => $owner['owner_name'],
                        'metadata' => is_array($src->metadata) ? $src->metadata : [],
                    ];
                }
                $retrievalItems = array_values($retrievalByUrl);

                [$citationByUrl, $citationStatus] = $this->extractRunCitations(
                    answerText: $answerText,
                    runMetadata: is_array($run->metadata) ? $run->metadata : [],
                    retrievalByUrl: $retrievalByUrl,
                    brandName: (string) ($entityConfig['brand_name'] ?? ''),
                    brandDomains: $brandDomains,
                    competitors: $competitors,
                );
                $citationItems = array_values($citationByUrl);

                $allUrlKeys = array_unique([...array_keys($retrievalByUrl), ...array_keys($citationByUrl)]);
                foreach ($allUrlKeys as $urlKey) {
                    $inRet = isset($retrievalByUrl[$urlKey]);
                    $inCit = isset($citationByUrl[$urlKey]);
                    $meta = $citationByUrl[$urlKey] ?? $retrievalByUrl[$urlKey];
                    $role = ($inRet && $inCit)
                        ? 'retrieval_and_citation'
                        : ($inCit ? 'answer_citation_only' : 'retrieval_only');

                    $sourceRows[] = [
                        'run_id' => $run->id,
                        'batch_id' => (string) $run->batch_id,
                        'sample_no' => $run->sample_no,
                        'brand_type' => $brandType,
                        'intent_tier' => $run->intent_tier,
                        'question' => (string) $run->question,
                        'source_role' => $role,
                        'in_retrieval' => $inRet,
                        'in_answer_citation' => $inCit,
                        'ownership' => $meta['ownership'],
                        'owner_name' => $meta['owner_name'],
                        'host' => $meta['host'],
                        'url' => $meta['url'],
                        'title' => $meta['title'] ?? null,
                        'answer_excerpt' => $excerpt,
                        'recorded_at' => optional($run->completed_at ?? $run->created_at)->toIso8601String(),
                    ];
                }

                $qualifiedCandidates[] = [
                    'run_id' => $run->id,
                    'batch_id' => (string) $run->batch_id,
                    'sample_no' => $run->sample_no,
                    'brand_type' => $brandType,
                    'intent_tier' => $run->intent_tier,
                    'question' => (string) $run->question,
                    'brand_mentioned' => $brandMentioned,
                    'competitors_mentioned' => $competitorsMentioned,
                    'citation_status' => $citationStatus,
                    'answer_excerpt' => $excerpt,
                    'verified_citation_urls' => array_slice(array_map(static fn (array $c): array => [
                        'url' => $c['url'],
                        'host' => $c['host'],
                        'title' => $c['title'] ?? null,
                        'ownership' => $c['ownership'],
                    ], $citationItems), 0, 5),
                    'retrieval_source_urls' => array_slice(array_map(static fn (array $s): array => [
                        'url' => $s['url'],
                        'host' => $s['host'],
                        'title' => $s['title'] ?? null,
                        'ownership' => $s['ownership'],
                    ], $retrievalItems), 0, 5),
                    'completed_at' => optional($run->completed_at ?? $run->created_at)->toIso8601String(),
                ];
            }

            $samples[] = [
                'run_id' => $run->id,
                'batch_id' => (string) $run->batch_id,
                'question_index' => $run->question_index,
                'question_item_key' => $run->question_item_key,
                'sample_no' => $run->sample_no,
                'planned_samples' => $run->planned_samples,
                'brand_type' => $brandType,
                'intent_tier' => $run->intent_tier,
                'question' => (string) $run->question,
                'status' => $run->status,
                'bucket' => $bucket,
                'qualified' => $qualified,
                'brand_mentioned' => $brandMentioned,
                'competitors_mentioned' => $competitorsMentioned,
                'citation_status' => $citationStatus,
                'retrieval_source_count' => count($retrievalItems),
                'answer_citation_count' => count($citationItems),
                'search_call_count' => (int) $run->search_call_count,
                'provider' => $run->provider,
                'model' => $run->model,
                'locale' => $run->locale,
                'config_version' => $run->config_version,
                'answer_excerpt' => $excerpt,
                'error_message' => $run->error_message ? mb_substr((string) $run->error_message, 0, 300, 'UTF-8') : null,
                'created_at' => optional($run->created_at)->toIso8601String(),
                'completed_at' => optional($run->completed_at)?->toIso8601String(),
            ];
        }

        // 代表回答摘录：客观覆盖非品牌词命中、非品牌词缺席（机会证据）与品牌词样本，不单挑美化样本。
        $unbrandedHit = array_filter($qualifiedCandidates, static fn (array $c): bool => $c['brand_type'] === 'unbranded' && $c['brand_mentioned'] === true);
        $unbrandedGap = array_filter($qualifiedCandidates, static fn (array $c): bool => $c['brand_type'] === 'unbranded' && $c['brand_mentioned'] !== true);
        $brandedAny = array_filter($qualifiedCandidates, static fn (array $c): bool => $c['brand_type'] === 'branded');
        $otherAny = array_filter($qualifiedCandidates, static fn (array $c): bool => $c['brand_type'] === null);

        $orderedExcerpts = [];
        $seenRunIds = [];
        foreach ([
            array_slice(array_values($unbrandedHit), 0, 3),
            array_slice(array_values($unbrandedGap), 0, 3),
            array_slice(array_values($brandedAny), 0, 2),
            $qualifiedCandidates,
            array_values($otherAny),
        ] as $group) {
            foreach ($group as $candidate) {
                if (count($orderedExcerpts) >= self::MAX_REPRESENTATIVE_EXCERPTS) {
                    break 2;
                }
                if (isset($seenRunIds[$candidate['run_id']])) {
                    continue;
                }
                $seenRunIds[$candidate['run_id']] = true;
                $orderedExcerpts[] = $candidate;
            }
        }

        return [$samples, $sourceRows, $orderedExcerpts];
    }

    // ── 内部构建：本期已完成工作（严格区分真实已发布 vs 草稿/未公开）────────

    /**
     * @return array<string, mixed>
     */
    private function buildCompletedWorkSnapshot(
        Project $project,
        CarbonImmutable $startAt,
        CarbonImmutable $endExclusiveAt,
    ): array {
        $tenantId = (int) $project->tenant_id;
        $projectId = (int) $project->id;

        // 1. 已完成技能执行（status = completed）
        $completedExecutions = SkillExecution::query()
            ->where('tenant_id', $tenantId)
            ->where('project_id', $projectId)
            ->where('status', 'completed')
            ->where('created_at', '>=', $startAt)
            ->where('created_at', '<', $endExclusiveAt)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $bySkill = [];
        foreach ($completedExecutions as $exec) {
            $skillKey = (string) ($exec->skill_id ?: 'unknown');
            if (! isset($bySkill[$skillKey])) {
                $bySkill[$skillKey] = [
                    'skill_id' => $skillKey,
                    'skill_name' => (string) ($exec->skill_name ?: $skillKey),
                    'count' => 0,
                ];
            }
            $bySkill[$skillKey]['count']++;
        }

        // 2. 官网技术体检快照（ProjectSiteAudit）
        $siteAudits = ProjectSiteAudit::query()
            ->where('tenant_id', $tenantId)
            ->where('project_id', $projectId)
            ->where('audited_at', '>=', $startAt)
            ->where('audited_at', '<', $endExclusiveAt)
            ->orderByDesc('audited_at')
            ->orderByDesc('id')
            ->get();

        $verdictCounts = [
            ProjectSiteAudit::VERDICT_READY => 0,
            ProjectSiteAudit::VERDICT_ATTENTION => 0,
            ProjectSiteAudit::VERDICT_BLOCKED => 0,
        ];
        foreach ($siteAudits as $audit) {
            $v = (string) $audit->verdict;
            $verdictCounts[$v] = ($verdictCounts[$v] ?? 0) + 1;
        }

        // 3. 内容产出（仅当前项目的非废弃文章资产，不含技能报告归档行）
        $candidateArticles = Article::query()
            ->where('tenant_id', $tenantId)
            ->where('project_id', $projectId)
            ->where('status', '!=', Article::STATUS_RECYCLED)
            ->where(static function ($q) use ($startAt, $endExclusiveAt): void {
                $q->where(static function ($inner) use ($startAt, $endExclusiveAt): void {
                    $inner->where('created_at', '>=', $startAt)->where('created_at', '<', $endExclusiveAt);
                })->orWhere(static function ($inner) use ($startAt, $endExclusiveAt): void {
                    $inner->where('updated_at', '>=', $startAt)->where('updated_at', '<', $endExclusiveAt);
                });
            })
            ->with('skillExecution:id,skill_id')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get()
            ->filter(static fn (Article $article): bool => ArticleAssetClassifier::isArticle($article))
            ->values();

        $createdCount = 0;
        $updatedCount = 0;
        $statusBreakdown = [
            'draft' => 0,
            'editing' => 0,
            'pending' => 0,
            'approved' => 0,
            'published_local' => 0,
        ];
        $articleItems = [];

        foreach ($candidateArticles as $article) {
            $createdInPeriod = $article->created_at !== null
                && $article->created_at->greaterThanOrEqualTo($startAt)
                && $article->created_at->lessThan($endExclusiveAt);

            if ($createdInPeriod) {
                $createdCount++;
            } else {
                $updatedCount++;
            }

            $st = (string) $article->status;
            if ($st === Article::STATUS_PUBLISHED) {
                $statusBreakdown['published_local']++;
            } elseif (isset($statusBreakdown[$st])) {
                $statusBreakdown[$st]++;
            } else {
                $statusBreakdown['draft']++;
            }

            if (count($articleItems) < self::MAX_WORK_ITEMS_PER_SECTION) {
                $articleItems[] = [
                    'id' => $article->id,
                    'title' => (string) $article->title,
                    'content_type' => (string) $article->content_type,
                    'status' => $st,
                    'status_label' => $article->status_label,
                    'activity_type' => $createdInPeriod ? 'created' : 'updated',
                    'word_count' => (int) $article->word_count,
                    'created_at' => optional($article->created_at)->toIso8601String(),
                    'updated_at' => optional($article->updated_at)->toIso8601String(),
                ];
            }
        }

        $draftOrPendingArticlesCount = $statusBreakdown['draft']
            + $statusBreakdown['editing']
            + $statusBreakdown['pending']
            + $statusBreakdown['approved'];

        // 4. 真实已公开链接 vs 草稿/未公开（ManualPublication + ArticlePublication）
        $verifiedPublicLinks = [];
        $draftOrUnpublishedItems = [];
        $failedOrCancelledCount = 0;

        $manualPubs = ManualPublication::query()
            ->where('tenant_id', $tenantId)
            ->whereHas('article', static function ($q) use ($tenantId, $projectId): void {
                $q->where('tenant_id', $tenantId)->where('project_id', $projectId);
            })
            ->with('article:id,project_id,title')
            ->orderByDesc('id')
            ->get();

        foreach ($manualPubs as $mp) {
            $effectiveAt = $mp->status === ManualPublication::STATUS_COMPLETED
                ? ($mp->completed_at ?? $mp->status_changed_at ?? $mp->updated_at ?? $mp->created_at)
                : ($mp->draft_synced_at ?? $mp->status_changed_at ?? $mp->updated_at ?? $mp->created_at);

            if ($effectiveAt === null || $effectiveAt->lessThan($startAt) || ! $effectiveAt->lessThan($endExclusiveAt)) {
                continue;
            }

            $platformLabel = $mp->custom_platform
                ? trim((string) $mp->custom_platform)
                : (string) ($mp->platform ?: 'manual');
            $articleTitle = (string) ($mp->article?->title ?? ('文章 #'.$mp->article_id));

            if ($mp->status === ManualPublication::STATUS_COMPLETED) {
                $publicUrl = self::sanitizeHttpUrl($mp->completion_url);
                if ($publicUrl !== null) {
                    $verifiedPublicLinks[] = [
                        'source_model' => 'manual_publication',
                        'record_id' => $mp->id,
                        'article_id' => $mp->article_id,
                        'article_title' => $articleTitle,
                        'channel_or_platform' => $platformLabel,
                        'public_url' => $publicUrl,
                        'published_at' => $effectiveAt->toIso8601String(),
                    ];
                } else {
                    $draftOrUnpublishedItems[] = [
                        'source_model' => 'manual_publication',
                        'record_id' => $mp->id,
                        'article_id' => $mp->article_id,
                        'article_title' => $articleTitle,
                        'channel_or_platform' => $platformLabel,
                        'status' => $mp->status,
                        'reason_label' => '缺少合法 http(s) 公开链接，不计入已发布',
                        'recorded_at' => $effectiveAt->toIso8601String(),
                    ];
                }

                continue;
            }

            if (in_array($mp->status, [
                ManualPublication::STATUS_FAILED,
                ManualPublication::STATUS_CANCELLED,
                ManualPublication::STATUS_SKIPPED,
            ], true)) {
                $failedOrCancelledCount++;

                continue;
            }

            // draft / ready / in_progress（含仅同步平台草稿箱 draft_url 的记录）一律归入草稿/未公开
            $hasDraftReceipt = trim((string) ($mp->draft_url ?? '')) !== '';
            $draftOrUnpublishedItems[] = [
                'source_model' => 'manual_publication',
                'record_id' => $mp->id,
                'article_id' => $mp->article_id,
                'article_title' => $articleTitle,
                'channel_or_platform' => $platformLabel,
                'status' => $mp->status,
                'reason_label' => $hasDraftReceipt
                    ? '仅保存平台草稿箱（draft_url），尚未公开发布'
                    : '人工发布待办/草稿中，尚未登记公开链接',
                'recorded_at' => $effectiveAt->toIso8601String(),
            ];
        }

        $articlePubs = ArticlePublication::query()
            ->where('tenant_id', $tenantId)
            ->whereHas('article', static function ($q) use ($tenantId, $projectId): void {
                $q->where('tenant_id', $tenantId)->where('project_id', $projectId);
            })
            ->with(['article:id,project_id,title', 'channel:id,name,type'])
            ->orderByDesc('id')
            ->get();

        foreach ($articlePubs as $ap) {
            $effectiveAt = $ap->status === ArticlePublication::STATUS_PUBLISHED
                ? ($ap->published_at ?? $ap->last_attempted_at ?? $ap->updated_at ?? $ap->created_at)
                : ($ap->last_attempted_at ?? $ap->updated_at ?? $ap->created_at);

            if ($effectiveAt === null || $effectiveAt->lessThan($startAt) || ! $effectiveAt->lessThan($endExclusiveAt)) {
                continue;
            }

            $channelLabel = (string) ($ap->channel?->name ?: ($ap->channel?->type ?: 'channel'));
            $articleTitle = (string) ($ap->article?->title ?? ('文章 #'.$ap->article_id));

            if ($ap->status === ArticlePublication::STATUS_PUBLISHED) {
                $publicUrl = self::sanitizeHttpUrl($ap->remote_url);
                if ($publicUrl !== null) {
                    $verifiedPublicLinks[] = [
                        'source_model' => 'article_publication',
                        'record_id' => $ap->id,
                        'article_id' => $ap->article_id,
                        'article_title' => $articleTitle,
                        'channel_or_platform' => $channelLabel,
                        'public_url' => $publicUrl,
                        'published_at' => $effectiveAt->toIso8601String(),
                    ];
                } else {
                    $draftOrUnpublishedItems[] = [
                        'source_model' => 'article_publication',
                        'record_id' => $ap->id,
                        'article_id' => $ap->article_id,
                        'article_title' => $articleTitle,
                        'channel_or_platform' => $channelLabel,
                        'status' => $ap->status,
                        'reason_label' => '缺少合法 http(s) 远端公开链接，不计入已发布',
                        'recorded_at' => $effectiveAt->toIso8601String(),
                    ];
                }

                continue;
            }

            if (in_array($ap->status, [
                ArticlePublication::STATUS_FAILED,
                ArticlePublication::STATUS_TAKEDOWN,
            ], true)) {
                $failedOrCancelledCount++;

                continue;
            }

            // queued / publishing / accepted 均属未公开草稿或待定接收态，严禁冒充已发布
            $reason = $ap->status === ArticlePublication::STATUS_ACCEPTED
                ? '远端仅接收草稿/待审（accepted），无已确认公开页面'
                : '分发排队或推送中，尚未公开发布';

            $draftOrUnpublishedItems[] = [
                'source_model' => 'article_publication',
                'record_id' => $ap->id,
                'article_id' => $ap->article_id,
                'article_title' => $articleTitle,
                'channel_or_platform' => $channelLabel,
                'status' => $ap->status,
                'reason_label' => $reason,
                'recorded_at' => $effectiveAt->toIso8601String(),
            ];
        }

        return [
            'skill_executions' => [
                'completed_count' => $completedExecutions->count(),
                'by_skill' => array_values($bySkill),
                'items' => $completedExecutions->take(self::MAX_WORK_ITEMS_PER_SECTION)->map(static fn (SkillExecution $e): array => [
                    'id' => $e->id,
                    'skill_id' => (string) $e->skill_id,
                    'skill_name' => (string) ($e->skill_name ?: $e->skill_id),
                    'category' => $e->category,
                    'stage_index' => $e->stage_index,
                    'created_at' => optional($e->created_at)->toIso8601String(),
                ])->values()->all(),
            ],
            'site_audits' => [
                'total_count' => $siteAudits->count(),
                'verdict_counts' => $verdictCounts,
                'items' => $siteAudits->take(self::MAX_WORK_ITEMS_PER_SECTION)->map(static function (ProjectSiteAudit $audit): array {
                    $crawl = is_array($audit->crawl_facts) ? $audit->crawl_facts : [];
                    $robots = is_array($audit->robots_diagnosis) ? $audit->robots_diagnosis : [];
                    $jsonLd = is_array($audit->json_ld_diagnosis) ? $audit->json_ld_diagnosis : [];

                    return [
                        'id' => $audit->id,
                        'requested_url' => self::sanitizeHttpUrl($audit->requested_url) ?? (string) $audit->requested_url,
                        'final_url' => self::sanitizeHttpUrl($audit->final_url),
                        'http_status' => $audit->http_status,
                        'verdict' => $audit->verdict,
                        'has_noindex' => (bool) ($crawl['indexability']['has_noindex'] ?? false),
                        'canonical_status' => (string) ($crawl['canonical']['status'] ?? 'unknown'),
                        'search_bots_status' => (string) ($robots['search_status'] ?? 'unknown'),
                        'training_bots_status' => (string) ($robots['training_status'] ?? 'unknown'),
                        'json_ld_status' => (string) ($jsonLd['status'] ?? 'unknown'),
                        'audited_at' => optional($audit->audited_at)->toIso8601String(),
                    ];
                })->values()->all(),
            ],
            'articles' => [
                'created_count' => $createdCount,
                'updated_count' => $updatedCount,
                'draft_or_pending_count' => $draftOrPendingArticlesCount,
                'status_breakdown' => $statusBreakdown,
                'items' => $articleItems,
            ],
            'publications' => [
                'verified_public_count' => count($verifiedPublicLinks),
                'draft_or_unpublished_count' => count($draftOrUnpublishedItems),
                'failed_or_cancelled_count' => $failedOrCancelledCount,
                'verified_public_links' => array_slice($verifiedPublicLinks, 0, self::MAX_WORK_ITEMS_PER_SECTION),
                'draft_or_unpublished_items' => array_slice($draftOrUnpublishedItems, 0, self::MAX_WORK_ITEMS_PER_SECTION),
            ],
        ];
    }

    // ── 内部构建：同口径跨期对比守卫 ────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $currentMonitoring
     * @return array<string, mixed>
     */
    private function buildComparisonSnapshot(
        array $currentMonitoring,
        ?int $currentVersionId,
        ?string $currentConfigVersion,
        ?ProjectPeriodicReport $baselineReport,
    ): array {
        $causalityDisclaimer = '时间上同时变化，不证明单一动作因果；监测数据仍受模型供应商联网检索波动影响。';

        if (! $baselineReport instanceof ProjectPeriodicReport) {
            return [
                'has_baseline' => false,
                'baseline_report_id' => null,
                'baseline_title' => null,
                'baseline_period' => null,
                'baseline_cohort' => null,
                'comparable' => false,
                'entity_config_same' => null,
                'incomparable_reason_code' => 'no_baseline_selected',
                'reason' => '未指定上期对比战报快照，本期仅展示当期冻结数据。',
                'causality_disclaimer' => $causalityDisclaimer,
                'deltas' => null,
            ];
        }

        $basePayload = is_array($baselineReport->snapshot_payload) ? $baselineReport->snapshot_payload : [];
        $baseMonitoring = is_array($basePayload['monitoring'] ?? null) ? $basePayload['monitoring'] : [];
        $baseVersionId = $baselineReport->question_set_version_id;
        $baseConfigVersion = $baselineReport->config_version;
        $baseEntityVersion = $baseMonitoring['entity_config']['entity_config_version'] ?? null;
        $currentEntityVersion = $currentMonitoring['entity_config']['entity_config_version'] ?? null;

        $baselineMeta = [
            'has_baseline' => true,
            'baseline_report_id' => $baselineReport->id,
            'baseline_title' => $baselineReport->title,
            'baseline_period' => [
                'period_start' => $baselineReport->period_start?->format('Y-m-d') ?? ($basePayload['period']['period_start'] ?? ''),
                'period_end' => $baselineReport->period_end?->format('Y-m-d') ?? ($basePayload['period']['period_end'] ?? ''),
            ],
            'baseline_cohort' => [
                'question_set_version_id' => $baseVersionId,
                'version_number' => $baseMonitoring['cohort']['version_number'] ?? null,
                'config_version' => $baseConfigVersion,
                'entity_config_version' => $baseEntityVersion,
            ],
            'entity_config_same' => ($baseEntityVersion !== null && $currentEntityVersion !== null)
                ? ($baseEntityVersion === $currentEntityVersion)
                : null,
            'causality_disclaimer' => $causalityDisclaimer,
        ];

        if ($currentVersionId === null || $currentConfigVersion === null || $currentConfigVersion === '') {
            return [
                ...$baselineMeta,
                'comparable' => false,
                'incomparable_reason_code' => 'current_missing_cohort',
                'reason' => '本期战报缺少固定问集同口径版本（question_set_version_id / config_version），不可与上期做差值对比。',
                'deltas' => null,
            ];
        }

        if ($baseVersionId === null || $baseConfigVersion === null || $baseConfigVersion === '') {
            return [
                ...$baselineMeta,
                'comparable' => false,
                'incomparable_reason_code' => 'baseline_missing_cohort',
                'reason' => '所选上期战报缺少固定问集同口径版本（question_set_version_id / config_version），不可做差值对比。',
                'deltas' => null,
            ];
        }

        if ((int) $baseVersionId !== (int) $currentVersionId) {
            return [
                ...$baselineMeta,
                'comparable' => false,
                'incomparable_reason_code' => 'question_set_version_mismatch',
                'reason' => sprintf(
                    '上期固定问集版本（#%d）与本期固定问集版本（#%d）不同，严禁跨问集强行做减法。',
                    $baseVersionId,
                    $currentVersionId,
                ),
                'deltas' => null,
            ];
        }

        if ((string) $baseConfigVersion !== (string) $currentConfigVersion) {
            return [
                ...$baselineMeta,
                'comparable' => false,
                'incomparable_reason_code' => 'config_version_mismatch',
                'reason' => sprintf(
                    '上期采样模型配置版本（%s）与本期模型配置版本（%s）不同，严禁跨配置强行做减法。',
                    $baseConfigVersion,
                    $currentConfigVersion,
                ),
                'deltas' => null,
            ];
        }

        $currDenom = $currentMonitoring['denominator'] ?? [];
        $baseDenom = $baseMonitoring['denominator'] ?? [];

        return [
            ...$baselineMeta,
            'comparable' => true,
            'incomparable_reason_code' => null,
            'reason' => '上期与本期具备相同的固定问集版本与采样模型配置（question_set_version_id + config_version），允许同口径对比。',
            'deltas' => [
                'denominator' => [
                    'planned_count' => $this->metricDiffInt($baseDenom['planned_count'] ?? null, $currDenom['planned_count'] ?? null),
                    'qualified_completed_count' => $this->metricDiffInt($baseDenom['qualified_completed_count'] ?? null, $currDenom['qualified_completed_count'] ?? null),
                    'coverage_rate' => $this->metricDiffRate($baseDenom['coverage_rate'] ?? null, $currDenom['coverage_rate'] ?? null),
                    'missing_rate' => $this->metricDiffRate($baseDenom['missing_rate'] ?? null, $currDenom['missing_rate'] ?? null),
                ],
                'unbranded' => $this->buildStratumDeltas(
                    $baseMonitoring['strata']['unbranded'] ?? [],
                    $currentMonitoring['strata']['unbranded'] ?? [],
                ),
                'branded' => $this->buildStratumDeltas(
                    $baseMonitoring['strata']['branded'] ?? [],
                    $currentMonitoring['strata']['branded'] ?? [],
                ),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $baseStratum
     * @param  array<string, mixed>  $currStratum
     * @return array<string, mixed>
     */
    private function buildStratumDeltas(array $baseStratum, array $currStratum): array
    {
        $baseBrand = collect($baseStratum['sov']['entities'] ?? [])->firstWhere('entity_key', 'brand') ?? [];
        $currBrand = collect($currStratum['sov']['entities'] ?? [])->firstWhere('entity_key', 'brand') ?? [];
        $baseCit = $baseStratum['citations'] ?? [];
        $currCit = $currStratum['citations'] ?? [];

        return [
            'qualified_runs_count' => $this->metricDiffInt(
                $baseStratum['denominator']['qualified_completed_count'] ?? null,
                $currStratum['denominator']['qualified_completed_count'] ?? null,
            ),
            'brand_mention_rate' => $this->metricDiffRate(
                $baseBrand['mention_rate'] ?? null,
                $currBrand['mention_rate'] ?? null,
            ),
            'brand_sov' => $this->metricDiffRate(
                $baseBrand['sov'] ?? null,
                $currBrand['sov'] ?? null,
            ),
            'brand_retrieval_rate' => $this->metricDiffRate(
                $baseCit['brand_retrieval_rate'] ?? null,
                $currCit['brand_retrieval_rate'] ?? null,
            ),
            'brand_answer_citation_rate' => $this->metricDiffRate(
                $baseCit['brand_answer_citation_rate'] ?? null,
                $currCit['brand_answer_citation_rate'] ?? null,
            ),
        ];
    }

    /**
     * @return array{baseline: ?int, current: ?int, delta: ?int}
     */
    private function metricDiffInt(mixed $baseline, mixed $current): array
    {
        $b = $baseline !== null ? (int) $baseline : null;
        $c = $current !== null ? (int) $current : null;

        return [
            'baseline' => $b,
            'current' => $c,
            'delta' => ($b !== null && $c !== null) ? ($c - $b) : null,
        ];
    }

    /**
     * 分母为 0 导致任一方为 null 时，delta 严格返回 null（绝不把「无样本」当作 0% 相减）。
     *
     * @return array{baseline: ?float, current: ?float, delta: ?float}
     */
    private function metricDiffRate(mixed $baseline, mixed $current): array
    {
        $b = $baseline !== null ? round((float) $baseline, 4) : null;
        $c = $current !== null ? round((float) $current, 4) : null;

        return [
            'baseline' => $b,
            'current' => $c,
            'delta' => ($b !== null && $c !== null) ? round($c - $b, 4) : null,
        ];
    }

    // ── 输入校验与纯函数辅助 ────────────────────────────────────────────────

    private function assertTenantOwnership(Project $project): void
    {
        $tenantId = TenantContext::id();
        if ($tenantId === null || (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }
    }

    /**
     * @return array{0: string, 1: string, 2: CarbonImmutable, 3: CarbonImmutable}
     */
    private function parsePeriodWindow(string $rawStart, string $rawEnd): array
    {
        $startStr = trim($rawStart);
        $endStr = trim($rawEnd);

        $startDate = CarbonImmutable::createFromFormat('!Y-m-d', $startStr, 'UTC');
        if (! $startDate instanceof CarbonImmutable || $startDate->format('Y-m-d') !== $startStr) {
            throw ValidationException::withMessages([
                'period_start' => ['请填写格式有效的周期开始日期（YYYY-MM-DD）。'],
            ]);
        }

        $endDate = CarbonImmutable::createFromFormat('!Y-m-d', $endStr, 'UTC');
        if (! $endDate instanceof CarbonImmutable || $endDate->format('Y-m-d') !== $endStr) {
            throw ValidationException::withMessages([
                'period_end' => ['请填写格式有效的周期结束日期（YYYY-MM-DD）。'],
            ]);
        }

        if ($endDate->lessThan($startDate)) {
            throw ValidationException::withMessages([
                'period_end' => ['周期结束日期不能早于开始日期。'],
            ]);
        }

        if ($startDate->diffInDays($endDate) > self::MAX_PERIOD_DAYS) {
            throw ValidationException::withMessages([
                'period_end' => ['单份周期战报的时间跨度不能超过 '.self::MAX_PERIOD_DAYS.' 天。'],
            ]);
        }

        return [
            $startStr,
            $endStr,
            $startDate->startOfDay(),
            $endDate->addDay()->startOfDay(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: ?int, 1: ?int, 2: ?string}
     */
    private function parseRequestedCohort(Project $project, array $input): array
    {
        $cohortKey = isset($input['cohort_key']) ? trim((string) $input['cohort_key']) : '';
        $versionId = isset($input['question_set_version_id']) && $input['question_set_version_id'] !== ''
            ? (int) $input['question_set_version_id']
            : null;
        $configVersion = isset($input['config_version']) ? trim((string) $input['config_version']) : '';
        $setId = isset($input['question_set_id']) && $input['question_set_id'] !== ''
            ? (int) $input['question_set_id']
            : null;

        if ($cohortKey !== '') {
            $parts = explode(':', $cohortKey, 2);
            if (count($parts) !== 2 || ! ctype_digit($parts[0]) || trim($parts[1]) === '') {
                throw ValidationException::withMessages([
                    'cohort_key' => ['同口径切片标识格式无效。'],
                ]);
            }
            $parsedVer = (int) $parts[0];
            $parsedCfg = trim($parts[1]);

            if ($versionId !== null && $versionId !== $parsedVer) {
                throw ValidationException::withMessages([
                    'cohort_key' => ['cohort_key 与 question_set_version_id 不一致。'],
                ]);
            }
            if ($configVersion !== '' && $configVersion !== $parsedCfg) {
                throw ValidationException::withMessages([
                    'cohort_key' => ['cohort_key 与 config_version 不一致。'],
                ]);
            }

            $versionId = $parsedVer;
            $configVersion = $parsedCfg;
        }

        if (($versionId !== null && $configVersion === '') || ($versionId === null && $configVersion !== '')) {
            throw ValidationException::withMessages([
                'config_version' => ['指定同口径切片时，固定问集版本（question_set_version_id）与配置版本（config_version）必须同时提供。'],
            ]);
        }

        if ($versionId !== null) {
            $version = AiVisibilityQuestionSetVersion::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereKey($versionId)
                ->first();

            if (! $version instanceof AiVisibilityQuestionSetVersion) {
                throw ValidationException::withMessages([
                    'question_set_version_id' => ['所选固定问集版本不存在或不属于当前项目。'],
                ]);
            }

            if ($setId !== null && (int) $version->question_set_id !== $setId) {
                throw ValidationException::withMessages([
                    'question_set_id' => ['固定问集 ID 与所选问集版本不匹配。'],
                ]);
            }

            $setId = (int) $version->question_set_id;
        }

        return [$setId, $versionId, $configVersion !== '' ? $configVersion : null];
    }

    private function cleanOptionalText(mixed $value, int $maxChars): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, $maxChars, 'UTF-8');
    }

    /**
     * @param  array<string, mixed>  $entityConfig
     * @return array<string, mixed>
     */
    private function compactEntityConfig(array $entityConfig): array
    {
        return [
            'entity_config_version' => (string) ($entityConfig['entity_config_version'] ?? ''),
            'confirmed' => (bool) ($entityConfig['confirmed'] ?? false),
            'brand_name' => (string) ($entityConfig['brand_name'] ?? ''),
            'brand_aliases' => array_values($entityConfig['brand_aliases'] ?? []),
            'brand_domains' => array_values($entityConfig['brand_domains'] ?? []),
            'competitors' => array_values(array_map(static fn (array $c): array => [
                'key' => $c['key'],
                'name' => $c['name'],
                'aliases' => array_values($c['aliases'] ?? []),
                'domains' => array_values($c['domains'] ?? []),
            ], $entityConfig['competitors'] ?? [])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyDenominator(): array
    {
        return [
            'planned_count' => 0,
            'qualified_completed_count' => 0,
            'failed_count' => 0,
            'unknown_count' => 0,
            'no_search_count' => 0,
            'empty_answer_count' => 0,
            'in_progress_count' => 0,
            'missing_count' => 0,
            'coverage_rate' => null,
            'missing_rate' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $entityConfig
     * @return array<string, mixed>
     */
    private function emptyStratum(string $stratum, array $entityConfig): array
    {
        $brandTerms = $entityConfig['brand_terms'] ?? [];
        $brandConfigured = $brandTerms !== [];
        $brandDomains = $entityConfig['brand_domains'] ?? [];

        $entities = [[
            'entity_key' => 'brand',
            'entity_type' => 'brand',
            'name' => ($entityConfig['brand_name'] ?? '') !== '' ? $entityConfig['brand_name'] : '本品牌（未设置）',
            'aliases' => $entityConfig['brand_aliases'] ?? [],
            'domains' => $brandDomains,
            'configured' => $brandConfigured,
            'mentioned_runs_count' => $brandConfigured ? 0 : null,
            'mention_rate' => null,
            'sov' => null,
            'ambiguous_mentions_count' => 0,
            'retrieval_domain_runs_count' => $brandDomains !== [] ? 0 : null,
            'retrieval_domain_rate' => null,
            'answer_citation_runs_count' => $brandDomains !== [] ? 0 : null,
            'answer_citation_rate' => null,
            'evidence_runs' => [],
        ]];

        foreach ($entityConfig['competitors'] ?? [] as $comp) {
            $cDomains = $comp['domains'] ?? [];
            $entities[] = [
                'entity_key' => $comp['key'],
                'entity_type' => 'competitor',
                'name' => $comp['name'],
                'aliases' => $comp['aliases'] ?? [],
                'domains' => $cDomains,
                'configured' => ($comp['terms'] ?? []) !== [],
                'mentioned_runs_count' => ($comp['terms'] ?? []) !== [] ? 0 : null,
                'mention_rate' => null,
                'sov' => null,
                'ambiguous_mentions_count' => 0,
                'retrieval_domain_runs_count' => $cDomains !== [] ? 0 : null,
                'retrieval_domain_rate' => null,
                'answer_citation_runs_count' => $cDomains !== [] ? 0 : null,
                'answer_citation_rate' => null,
                'evidence_runs' => [],
            ];
        }

        return [
            'stratum' => $stratum,
            'denominator' => $this->emptyDenominator(),
            'sov' => [
                'scope_disclaimer' => '样本回答声量（SOV），非市场份额',
                'entity_config_version' => $entityConfig['entity_config_version'] ?? null,
                'qualified_runs_count' => 0,
                'total_entity_mentions' => 0,
                'entities' => $entities,
            ],
            'citations' => [
                'qualified_runs_count' => 0,
                'verifiable_runs_count' => 0,
                'unverifiable_runs_count' => 0,
                'unverifiable_breakdown' => [
                    'orphan_markers_count' => 0,
                    'sources_without_inline_anchors_count' => 0,
                ],
                'brand_domains_confirmed' => $brandDomains !== [],
                'brand_cited_runs_count' => $brandDomains !== [] ? 0 : null,
                'brand_answer_citation_rate' => null,
                'brand_retrieval_runs_count' => $brandDomains !== [] ? 0 : null,
                'brand_retrieval_rate' => null,
            ],
            'sources' => [
                'qualified_runs_count' => 0,
                'verifiable_runs_count' => 0,
                'hosts' => [],
                'urls' => [],
            ],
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
        $meta = is_array($run->metadata) ? $run->metadata : [];
        $searched = array_key_exists('search_performed', $meta)
            ? ($meta['search_performed'] === true)
            : ((int) $run->search_call_count > 0 || $run->searchQueries() !== [] || $runSources->isNotEmpty());

        return $searched ? 'qualified' : 'no_search';
    }

    /**
     * @param  list<string>  $terms
     */
    private function firstMatchedTerm(string $text, array $terms): ?string
    {
        foreach ($terms as $term) {
            if ($term === '') {
                continue;
            }
            $quoted = preg_quote($term, '/');
            $prefix = preg_match('/^[A-Za-z0-9]/', $term) === 1 ? '(?<![A-Za-z0-9])' : '';
            $suffix = preg_match('/[A-Za-z0-9]$/', $term) === 1 ? '(?![A-Za-z0-9])' : '';
            if (preg_match('/'.$prefix.$quoted.$suffix.'/iu', $text) === 1) {
                return $term;
            }
        }

        return null;
    }

    private function makeExcerpt(string $text, ?string $needle): string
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

                return ($start > 0 ? '…' : '').$slice.(($start + self::EXCERPT_MAX_CHARS) < $len ? '…' : '');
            }
        }

        return mb_substr($clean, 0, self::EXCERPT_MAX_CHARS, 'UTF-8').'…';
    }

    private function stripFragment(string $url): string
    {
        $hashPos = strpos($url, '#');

        return $hashPos !== false ? substr($url, 0, $hashPos) : $url;
    }

    /**
     * @param  list<string>  $brandDomains
     * @param  list<array<string, mixed>>  $competitors
     * @return array{ownership: string, owner_name: string}
     */
    private function resolveHostOwner(string $host, string $brandName, array $brandDomains, array $competitors): array
    {
        if ($brandDomains !== [] && $this->entityConfigService->hostMatchesDomains($host, $brandDomains)) {
            return [
                'ownership' => 'brand',
                'owner_name' => $brandName !== '' ? $brandName : '本品牌',
            ];
        }
        foreach ($competitors as $comp) {
            $cDomains = $comp['domains'] ?? [];
            if ($cDomains !== [] && $this->entityConfigService->hostMatchesDomains($host, $cDomains)) {
                return [
                    'ownership' => 'competitor',
                    'owner_name' => (string) $comp['name'],
                ];
            }
        }

        return [
            'ownership' => 'third_party',
            'owner_name' => '第三方来源',
        ];
    }

    /**
     * @param  array<string, mixed>  $runMetadata
     * @param  array<string, array<string, mixed>>  $retrievalByUrl
     * @param  list<string>  $brandDomains
     * @param  list<array<string, mixed>>  $competitors
     * @return array{0: array<string, array<string, mixed>>, 1: string}
     */
    private function extractRunCitations(
        string $answerText,
        array $runMetadata,
        array $retrievalByUrl,
        string $brandName,
        array $brandDomains,
        array $competitors,
    ): array {
        $citations = [];

        if (preg_match_all('/https?:\/\/[^\s<>"\'`\x{3000}]+/iu', $answerText, $matches) > 0) {
            foreach ($matches[0] as $candidate) {
                $cleaned = preg_replace('/[。，、；：！？》】”’.,;:!?\]}>)]+$/u', '', trim($candidate)) ?? trim($candidate);
                $safe = self::sanitizeHttpUrl($cleaned);
                if ($safe === null) {
                    continue;
                }
                $key = $this->stripFragment($safe);
                if (isset($citations[$key])) {
                    continue;
                }
                $host = strtolower(trim((string) parse_url($key, PHP_URL_HOST), '.'));
                $owner = $retrievalByUrl[$key] ?? $this->resolveHostOwner($host, $brandName, $brandDomains, $competitors);
                $citations[$key] = [
                    'url_key' => $key,
                    'url' => $key,
                    'host' => $host,
                    'title' => $retrievalByUrl[$key]['title'] ?? null,
                    'ownership' => $owner['ownership'],
                    'owner_name' => $owner['owner_name'],
                ];
            }
        }

        $textByteLen = strlen($answerText);
        foreach ($retrievalByUrl as $key => $src) {
            $meta = $src['metadata'] ?? [];
            $hasSpan = isset($meta['start_index'], $meta['end_index'])
                && is_int($meta['start_index'])
                && is_int($meta['end_index'])
                && $meta['start_index'] >= 0
                && $meta['end_index'] > $meta['start_index']
                && $meta['end_index'] <= $textByteLen;
            if (($hasSpan || ($meta['inline_cited'] ?? null) === true) && ! isset($citations[$key])) {
                $citations[$key] = $src;
            }
        }

        if (is_array($runMetadata['answer_citations'] ?? null)) {
            foreach ($runMetadata['answer_citations'] as $item) {
                $rawUrl = is_array($item) ? (string) ($item['url'] ?? '') : '';
                $safe = self::sanitizeHttpUrl($rawUrl);
                if ($safe === null) {
                    continue;
                }
                $key = $this->stripFragment($safe);
                if (isset($citations[$key])) {
                    continue;
                }
                $host = strtolower(trim((string) parse_url($key, PHP_URL_HOST), '.'));
                $owner = $retrievalByUrl[$key] ?? $this->resolveHostOwner($host, $brandName, $brandDomains, $competitors);
                $citations[$key] = [
                    'url_key' => $key,
                    'url' => $key,
                    'host' => $host,
                    'title' => isset($item['title']) ? mb_substr(trim((string) $item['title']), 0, 200, 'UTF-8') : ($retrievalByUrl[$key]['title'] ?? null),
                    'ownership' => $owner['ownership'],
                    'owner_name' => $owner['owner_name'],
                ];
            }
        }

        $strippedLinks = preg_replace('/\[[^\]]*\]\(\s*https?:\/\/[^\s)]+\s*\)/iu', ' ', $answerText) ?? $answerText;
        $hasOrphan = preg_match('/\[\d{1,3}\]/u', $strippedLinks) === 1;
        $structuredSupported = ($runMetadata['structured_citations_supported'] ?? false) === true;

        if ($citations === []) {
            if ($hasOrphan || ($retrievalByUrl !== [] && ! $structuredSupported)) {
                return [[], 'unverifiable'];
            }

            return [[], 'verified_none'];
        }

        $brandCited = collect($citations)->contains(static fn (array $c): bool => $c['ownership'] === 'brand');
        if (! $brandCited && $hasOrphan && $retrievalByUrl !== []) {
            return [$citations, 'unverifiable'];
        }

        return [$citations, 'verified'];
    }
}
