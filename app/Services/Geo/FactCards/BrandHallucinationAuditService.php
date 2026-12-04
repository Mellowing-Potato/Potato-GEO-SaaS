<?php

namespace App\Services\Geo\FactCards;

use App\Models\AiVisibilityRun;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\ProjectFactAuditRun;
use App\Models\ProjectFactConflict;
use App\Services\Geo\AiVisibility\AiVisibilityEntityConfigService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * GEO-05：品牌幻觉确定性规则核查引擎（一期零模型费用、不可变核查快照与人工复核）。
 *
 * 红线契约：
 *  1. 零额外模型调用、零外部网络请求：仅对本项目已入库的 AiVisibilityRun 回答做确定性规则比对；
 *  2. 严格真值门槛：仅已人工审批、具备有效证据且未过期的事实卡参与自动判错；
 *     草稿、过期、缺证据或因 R6 清空降级为 needs_revalidation 的卡片一律跳过；
 *  3. 严格分母口径：仅 status=completed 且正文非空的回答进入核查分母；失败/未知/空回答单列跳过；
 *  4. 绝不将「未提及」判为错误：未提到品牌或该事实记为 not_mentioned（未覆盖）；证据不足或歧义记为
 *     needs_verification（待核实）；仅与已审批事实直接冲突才标 suspected_error（疑似错误），最终由人确认；
 *  5. 纠偏产物仅面向客户自有页面/资料修订建议，绝不自动对外申诉或伪造第三方信源。
 */
final class BrandHallucinationAuditService
{
    private const MAX_RUNS_PER_AUDIT = 200;

    private const EXCERPT_MAX_CHARS = 320;

    public function __construct(
        private readonly AiVisibilityEntityConfigService $entityConfigService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listAuditRuns(Project $project, int $limit = 20): array
    {
        $this->assertTenantOwnership($project);
        $safeLimit = min(50, max(1, $limit));

        $runs = ProjectFactAuditRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->with('creator:id,name,email')
            ->orderByDesc('audited_at')
            ->orderByDesc('id')
            ->limit($safeLimit)
            ->get();

        return [
            'data' => $runs->map(fn (ProjectFactAuditRun $run) => $this->serializeAuditRunSummary($run))->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function runDeterministicAudit(Project $project, array $filters = [], ?int $actorId = null): ProjectFactAuditRun
    {
        $this->assertTenantOwnership($project);
        $now = CarbonImmutable::now();

        $entityConfig = $this->entityConfigService->resolve($project);

        $allCards = ProjectBrandFactCard::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderBy('id')
            ->get();

        $activeFacts = [];
        $skippedFacts = [];
        foreach ($allCards as $card) {
            if ($card->isActiveGroundTruth($now)) {
                $activeFacts[] = $card;
            } else {
                $skippedFacts[] = [
                    'id' => (int) $card->id,
                    'subject' => (string) $card->subject,
                    'predicate' => (string) $card->predicate,
                    'reason' => $this->skippedFactReason($card, $now),
                ];
            }
        }

        $runsQuery = AiVisibilityRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $questionSetId = isset($filters['question_set_id']) && (int) $filters['question_set_id'] > 0
            ? (int) $filters['question_set_id']
            : null;
        $questionSetVersionId = isset($filters['question_set_version_id']) && (int) $filters['question_set_version_id'] > 0
            ? (int) $filters['question_set_version_id']
            : null;
        $configVersion = isset($filters['config_version']) && trim((string) $filters['config_version']) !== ''
            ? trim((string) $filters['config_version'])
            : null;
        $batchId = isset($filters['batch_id']) && trim((string) $filters['batch_id']) !== ''
            ? trim((string) $filters['batch_id'])
            : null;
        $engineKey = isset($filters['engine_key']) && trim((string) $filters['engine_key']) !== ''
            ? trim((string) $filters['engine_key'])
            : null;

        if ($questionSetId !== null) {
            $runsQuery->where('question_set_id', $questionSetId);
        }
        if ($questionSetVersionId !== null) {
            $runsQuery->where('question_set_version_id', $questionSetVersionId);
        }
        if ($configVersion !== null) {
            $runsQuery->where('config_version', $configVersion);
        }
        if ($batchId !== null) {
            $runsQuery->where('batch_id', $batchId);
        }
        if ($engineKey !== null) {
            $runsQuery->where('engine_key', $engineKey);
        }

        $candidateRuns = $runsQuery->limit(self::MAX_RUNS_PER_AUDIT)->get();

        $checkedRuns = [];
        $skippedRunBreakdown = [
            'failed' => 0,
            'reconciliation_required' => 0,
            'pending_or_running' => 0,
            'empty_answer' => 0,
        ];

        foreach ($candidateRuns as $run) {
            if ($run->status === AiVisibilityRun::STATUS_FAILED) {
                $skippedRunBreakdown['failed']++;
                continue;
            }
            if ($run->status === AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED) {
                $skippedRunBreakdown['reconciliation_required']++;
                continue;
            }
            if ($run->status !== AiVisibilityRun::STATUS_COMPLETED) {
                $skippedRunBreakdown['pending_or_running']++;
                continue;
            }
            if (trim((string) ($run->answer_text ?? '')) === '') {
                $skippedRunBreakdown['empty_answer']++;
                continue;
            }
            $checkedRuns[] = $run;
        }

        $skippedRunsCount = array_sum($skippedRunBreakdown);
        $suspectedCount = 0;
        $needsVerificationCount = 0;
        $notMentionedCount = 0;
        $consistentCount = 0;
        $conflictPayloads = [];

        foreach ($activeFacts as $fact) {
            $factSnapshot = $this->snapshotFact($fact);
            foreach ($checkedRuns as $run) {
                $eval = $this->evaluateFactAgainstRun($fact, $run, $entityConfig, $project);
                switch ($eval['verdict']) {
                    case ProjectFactConflict::VERDICT_SUSPECTED_ERROR:
                        $suspectedCount++;
                        break;
                    case ProjectFactConflict::VERDICT_NEEDS_VERIFICATION:
                        $needsVerificationCount++;
                        break;
                    case ProjectFactConflict::VERDICT_NOT_MENTIONED:
                        $notMentionedCount++;
                        break;
                    default:
                        $consistentCount++;
                        break;
                }

                $conflictPayloads[] = [
                    'tenant_id' => $project->tenant_id,
                    'project_id' => $project->id,
                    'fact_card_id' => $fact->id,
                    'fact_version_number' => (int) $fact->version_number,
                    'visibility_run_id' => $run->id,
                    'verdict' => $eval['verdict'],
                    'rule_code' => $eval['rule_code'],
                    'confidence_level' => $eval['confidence_level'],
                    'answer_excerpt' => $eval['answer_excerpt'],
                    'observed_claim' => $eval['observed_claim'],
                    'expected_fact_snapshot' => $factSnapshot,
                    'remediation_target_url' => $eval['remediation_target_url'],
                    'remediation_suggestion' => $eval['remediation_suggestion'],
                    'human_status' => ProjectFactConflict::HUMAN_PENDING,
                ];
            }
        }

        $factsSnapshot = array_map(fn (ProjectBrandFactCard $card) => $this->snapshotFact($card), $activeFacts);

        $summaryPayload = [
            'audit_mode' => ProjectFactAuditRun::AUDIT_MODE_DETERMINISTIC,
            'rule_version' => ProjectFactAuditRun::RULE_VERSION,
            'model_calls_made' => 0,
            'skipped_runs_breakdown' => $skippedRunBreakdown,
            'skipped_facts' => $skippedFacts,
            'disclaimers' => [
                'deterministic_boundary' => '本次核查为确定性规则比对（0 次额外模型调用），仅针对官网域名、数字单位、资质与显式禁用误述做可复算检查，不替代人工语义终审。',
                'no_false_error' => '回答中未提及品牌或对应属性统一计入“未覆盖（not_mentioned）”，绝不判定为错误；信息不足或歧义计入“待核实（needs_verification）”。',
                'remediation_boundary' => '纠偏建议仅面向客户自有官网页面、说明文档与知识库内容完善，绝不自动对外申诉或伪造第三方信源，也不冒充搜索引擎官方认可。',
            ],
        ];

        return DB::transaction(function () use (
            $project,
            $actorId,
            $questionSetId,
            $questionSetVersionId,
            $configVersion,
            $batchId,
            $engineKey,
            $checkedRuns,
            $skippedRunsCount,
            $activeFacts,
            $skippedFacts,
            $suspectedCount,
            $needsVerificationCount,
            $notMentionedCount,
            $consistentCount,
            $factsSnapshot,
            $summaryPayload,
            $now,
            $conflictPayloads,
        ): ProjectFactAuditRun {
            $auditRun = ProjectFactAuditRun::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'created_by' => $actorId,
                'audit_mode' => ProjectFactAuditRun::AUDIT_MODE_DETERMINISTIC,
                'rule_version' => ProjectFactAuditRun::RULE_VERSION,
                'question_set_id' => $questionSetId,
                'question_set_version_id' => $questionSetVersionId,
                'config_version' => $configVersion,
                'batch_id' => $batchId,
                'engine_key' => $engineKey,
                'checked_runs_count' => count($checkedRuns),
                'skipped_runs_count' => $skippedRunsCount,
                'active_facts_count' => count($activeFacts),
                'expired_or_unapproved_facts_count' => count($skippedFacts),
                'suspected_conflict_count' => $suspectedCount,
                'needs_verification_count' => $needsVerificationCount,
                'not_mentioned_count' => $notMentionedCount,
                'consistent_count' => $consistentCount,
                'facts_snapshot' => $factsSnapshot,
                'summary_payload' => $summaryPayload,
                'audited_at' => $now,
            ]);

            foreach ($conflictPayloads as $row) {
                $row['audit_run_id'] = $auditRun->id;
                ProjectFactConflict::query()->create($row);
            }

            return $auditRun->fresh(['creator:id,name,email']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeAuditRunDetail(
        Project $project,
        ProjectFactAuditRun $auditRun,
        ?string $verdictFilter = null,
        ?string $humanStatusFilter = null,
    ): array {
        $this->assertAuditRunBelongsToProject($project, $auditRun);

        $query = ProjectFactConflict::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('audit_run_id', $auditRun->id)
            ->with([
                'visibilityRun:id,question,engine_key,engine_label,provider,model,batch_id,created_at',
                'reviewer:id,name,email',
            ])
            ->orderByRaw("CASE verdict WHEN 'suspected_error' THEN 1 WHEN 'needs_verification' THEN 2 WHEN 'consistent' THEN 3 ELSE 4 END")
            ->orderBy('id');

        if ($verdictFilter !== null && $verdictFilter !== '' && $verdictFilter !== 'all') {
            if ($verdictFilter === 'actionable') {
                $query->whereIn('verdict', [
                    ProjectFactConflict::VERDICT_SUSPECTED_ERROR,
                    ProjectFactConflict::VERDICT_NEEDS_VERIFICATION,
                ]);
            } elseif (in_array($verdictFilter, ProjectFactConflict::VERDICTS, true)) {
                $query->where('verdict', $verdictFilter);
            }
        }

        if ($humanStatusFilter !== null && $humanStatusFilter !== '' && $humanStatusFilter !== 'all') {
            if (in_array($humanStatusFilter, ProjectFactConflict::HUMAN_STATUSES, true)) {
                $query->where('human_status', $humanStatusFilter);
            }
        }

        $conflicts = $query->get();

        return array_merge($this->serializeAuditRunSummary($auditRun), [
            'facts_snapshot' => $auditRun->facts_snapshot ?? [],
            'summary_payload' => $auditRun->summary_payload ?? [],
            'conflicts' => $conflicts->map(fn (ProjectFactConflict $c) => $this->serializeConflict($c))->values()->all(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function reviewConflict(
        Project $project,
        ProjectFactConflict $conflict,
        array $input,
        int $reviewerId,
    ): ProjectFactConflict {
        $this->assertTenantOwnership($project);
        if ((int) $conflict->tenant_id !== (int) $project->tenant_id || (int) $conflict->project_id !== (int) $project->id) {
            abort(404);
        }

        $status = trim((string) ($input['human_status'] ?? ''));
        if (! in_array($status, ProjectFactConflict::HUMAN_STATUSES, true)) {
            throw ValidationException::withMessages([
                'human_status' => '人工复核状态无效。',
            ]);
        }

        $targetUrl = $conflict->remediation_target_url;
        if (array_key_exists('remediation_target_url', $input)) {
            $rawUrl = trim((string) ($input['remediation_target_url'] ?? ''));
            if ($rawUrl === '') {
                $targetUrl = null;
            } else {
                $parts = parse_url($rawUrl);
                $scheme = strtolower((string) ($parts['scheme'] ?? ''));
                $host = trim((string) ($parts['host'] ?? ''));
                if (preg_match('/[\x00-\x1F\x7F\s]/', $rawUrl) === 1
                    || ! in_array($scheme, ['http', 'https'], true)
                    || $host === ''
                    || isset($parts['user'])
                    || isset($parts['pass'])) {
                    throw ValidationException::withMessages([
                        'remediation_target_url' => '建议修改页面 URL 必须是有效的公开 http(s) 地址。',
                    ]);
                }
                $targetUrl = $rawUrl;
            }
        }

        $updates = [
            'human_status' => $status,
            'reviewed_by' => $reviewerId,
            'reviewed_at' => CarbonImmutable::now(),
            'remediation_target_url' => $targetUrl,
        ];

        if (array_key_exists('human_note', $input)) {
            $note = trim((string) ($input['human_note'] ?? ''));
            $updates['human_note'] = $note !== '' ? $note : null;
        }
        if (array_key_exists('remediation_suggestion', $input)) {
            $suggestion = trim((string) ($input['remediation_suggestion'] ?? ''));
            $updates['remediation_suggestion'] = $suggestion !== '' ? $suggestion : null;
        }

        $conflict->update($updates);

        return $conflict->fresh([
            'visibilityRun:id,question,engine_key,engine_label,provider,model,batch_id,created_at',
            'reviewer:id,name,email',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeAuditRunSummary(ProjectFactAuditRun $run): array
    {
        return [
            'id' => (int) $run->id,
            'project_id' => (int) $run->project_id,
            'audit_mode' => (string) $run->audit_mode,
            'rule_version' => (string) $run->rule_version,
            'question_set_id' => $run->question_set_id,
            'question_set_version_id' => $run->question_set_version_id,
            'config_version' => $run->config_version,
            'batch_id' => $run->batch_id,
            'engine_key' => $run->engine_key,
            'checked_runs_count' => (int) $run->checked_runs_count,
            'skipped_runs_count' => (int) $run->skipped_runs_count,
            'active_facts_count' => (int) $run->active_facts_count,
            'expired_or_unapproved_facts_count' => (int) $run->expired_or_unapproved_facts_count,
            'suspected_conflict_count' => (int) $run->suspected_conflict_count,
            'needs_verification_count' => (int) $run->needs_verification_count,
            'not_mentioned_count' => (int) $run->not_mentioned_count,
            'consistent_count' => (int) $run->consistent_count,
            'audited_at' => $run->audited_at?->toIso8601String(),
            'created_by_name' => $run->creator ? (string) ($run->creator->name ?: $run->creator->email) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeConflict(ProjectFactConflict $conflict): array
    {
        return [
            'id' => (int) $conflict->id,
            'audit_run_id' => (int) $conflict->audit_run_id,
            'fact_card_id' => $conflict->fact_card_id,
            'fact_version_number' => (int) $conflict->fact_version_number,
            'visibility_run_id' => $conflict->visibility_run_id,
            'verdict' => (string) $conflict->verdict,
            'verdict_label' => self::verdictLabel((string) $conflict->verdict),
            'rule_code' => (string) $conflict->rule_code,
            'confidence_level' => (string) $conflict->confidence_level,
            'answer_excerpt' => $conflict->answer_excerpt,
            'observed_claim' => $conflict->observed_claim,
            'expected_fact_snapshot' => $conflict->expected_fact_snapshot ?? [],
            'remediation_target_url' => $conflict->remediation_target_url,
            'remediation_suggestion' => $conflict->remediation_suggestion,
            'human_status' => (string) $conflict->human_status,
            'human_status_label' => self::humanStatusLabel((string) $conflict->human_status),
            'human_note' => $conflict->human_note,
            'reviewed_by' => $conflict->reviewed_by,
            'reviewer_name' => $conflict->reviewer ? (string) ($conflict->reviewer->name ?: $conflict->reviewer->email) : null,
            'reviewed_at' => $conflict->reviewed_at?->toIso8601String(),
            'visibility_run' => $conflict->visibilityRun ? [
                'id' => (int) $conflict->visibilityRun->id,
                'question' => (string) $conflict->visibilityRun->question,
                'engine_key' => $conflict->visibilityRun->engine_key,
                'engine_label' => $conflict->visibilityRun->engine_label,
                'provider' => (string) $conflict->visibilityRun->provider,
                'model' => (string) $conflict->visibilityRun->model,
                'batch_id' => $conflict->visibilityRun->batch_id,
                'created_at' => $conflict->visibilityRun->created_at?->toIso8601String(),
            ] : null,
        ];
    }

    public static function verdictLabel(string $verdict): string
    {
        return match ($verdict) {
            ProjectFactConflict::VERDICT_SUSPECTED_ERROR => '疑似错误（待人工确认）',
            ProjectFactConflict::VERDICT_NEEDS_VERIFICATION => '待核实（证据不足/有歧义）',
            ProjectFactConflict::VERDICT_CONSISTENT => '规则一致',
            default => '未提及（未覆盖）',
        };
    }

    public static function humanStatusLabel(string $status): string
    {
        return match ($status) {
            ProjectFactConflict::HUMAN_CONFIRMED => '已确认为幻觉',
            ProjectFactConflict::HUMAN_FALSE_POSITIVE => '规则误报/非冲突',
            ProjectFactConflict::HUMAN_FACT_OUTDATED => '事实卡待更新',
            ProjectFactConflict::HUMAN_RESOLVED => '已安排页面纠偏',
            default => '待人工确认',
        };
    }

    /**
     * @param  array<string, mixed>  $entityConfig
     * @return array{
     *   verdict: string,
     *   rule_code: string,
     *   confidence_level: string,
     *   answer_excerpt: ?string,
     *   observed_claim: ?string,
     *   remediation_target_url: ?string,
     *   remediation_suggestion: ?string
     * }
     */
    private function evaluateFactAgainstRun(
        ProjectBrandFactCard $fact,
        AiVisibilityRun $run,
        array $entityConfig,
        Project $project,
    ): array {
        $answerText = trim((string) ($run->answer_text ?? ''));
        $sentences = $this->splitSentences($answerText);
        $subjectTerms = $this->collectSubjectTerms($fact, $entityConfig);
        $competitorTerms = $this->collectCompetitorTerms($entityConfig);
        $defaultTargetUrl = $fact->evidence_url ?: $this->safeProjectUrl($project->brand_url);

        $brandSentences = [];
        foreach ($sentences as $idx => $sentence) {
            if ($this->textContainsAny($sentence, $subjectTerms)) {
                $brandSentences[$idx] = $sentence;
            }
        }

        if ($brandSentences === []) {
            return [
                'verdict' => ProjectFactConflict::VERDICT_NOT_MENTIONED,
                'rule_code' => 'brand_not_mentioned',
                'confidence_level' => 'deterministic',
                'answer_excerpt' => null,
                'observed_claim' => null,
                'remediation_target_url' => $defaultTargetUrl,
                'remediation_suggestion' => null,
            ];
        }

        // 0. 显式登记的“常见误述 / 禁用说法”命中：跨类型通用高置信度冲突检测。
        $forbiddenClaims = array_values(array_filter(array_map('strval', $fact->forbidden_claims ?? [])));
        if ($forbiddenClaims !== []) {
            foreach ($brandSentences as $sentence) {
                foreach ($forbiddenClaims as $claim) {
                    if ($this->textContainsAny($sentence, [$claim])) {
                        return [
                            'verdict' => ProjectFactConflict::VERDICT_SUSPECTED_ERROR,
                            'rule_code' => 'forbidden_claim_matched',
                            'confidence_level' => 'deterministic',
                            'answer_excerpt' => $this->excerpt($sentence),
                            'observed_claim' => $claim,
                            'remediation_target_url' => $defaultTargetUrl,
                            'remediation_suggestion' => $this->buildRemediationSuggestion($fact, $claim, $defaultTargetUrl),
                        ];
                    }
                }
            }
        }

        // 1. 官网与域名核对
        if ($fact->fact_type === 'official_website') {
            return $this->evaluateOfficialWebsite($fact, $brandSentences, $entityConfig, $defaultTargetUrl);
        }

        // 2. 数值 / 价格 / 参数核对
        $expectedNumber = $this->resolveExpectedNumber($fact);
        if ($expectedNumber !== null && in_array($fact->fact_type, ['pricing', 'metric_claim'], true)) {
            return $this->evaluateNumericFact($fact, $expectedNumber, $brandSentences, $competitorTerms, $defaultTargetUrl);
        }

        // 3. 资质与认证核对
        if ($fact->fact_type === 'qualification') {
            return $this->evaluateQualificationFact($fact, $brandSentences, $defaultTargetUrl);
        }

        // 4. 若其他类型填写了结构化 numeric_value，也按数值规则核对
        if ($expectedNumber !== null) {
            return $this->evaluateNumericFact($fact, $expectedNumber, $brandSentences, $competitorTerms, $defaultTargetUrl);
        }

        // 5. 产品范围 / 适用对象 / 品牌身份 / 自定义事实：直接匹配、显式否定极性冲突或待核实
        return $this->evaluateTextScopeFact($fact, $brandSentences, $defaultTargetUrl);
    }

    /**
     * @param  array<int, string>  $brandSentences
     * @param  array<string, mixed>  $entityConfig
     * @return array<string, mixed>
     */
    private function evaluateOfficialWebsite(
        ProjectBrandFactCard $fact,
        array $brandSentences,
        array $entityConfig,
        ?string $defaultTargetUrl,
    ): array {
        $expectedHosts = [];
        foreach (array_merge([$fact->fact_value], $entityConfig['brand']['domains'] ?? []) as $candidate) {
            $host = $this->normalizeHost((string) $candidate);
            if ($host !== null) {
                $expectedHosts[$host] = true;
            }
        }

        $websiteCues = ['官网', '官方网站', '网址', '官方域名', '官方站点', '官方入口', '主页', 'website', 'official site', 'domain'];
        $matchedExpected = null;
        $mismatchedHost = null;
        $mismatchedSentence = null;
        $cueOnlySentence = null;

        foreach ($brandSentences as $sentence) {
            $hosts = $this->extractHostsFromText($sentence);
            $hasCue = $this->textContainsAny($sentence, $websiteCues);
            if ($hosts === []) {
                if ($hasCue && $cueOnlySentence === null) {
                    $cueOnlySentence = $sentence;
                }
                continue;
            }

            foreach ($hosts as $host) {
                if (isset($expectedHosts[$host])) {
                    $matchedExpected = $sentence;
                } elseif ($hasCue && $mismatchedHost === null) {
                    $mismatchedHost = $host;
                    $mismatchedSentence = $sentence;
                }
            }
        }

        if ($mismatchedHost !== null && $mismatchedSentence !== null) {
            return [
                'verdict' => ProjectFactConflict::VERDICT_SUSPECTED_ERROR,
                'rule_code' => 'official_domain_mismatch',
                'confidence_level' => 'deterministic',
                'answer_excerpt' => $this->excerpt($mismatchedSentence),
                'observed_claim' => $mismatchedHost,
                'remediation_target_url' => $defaultTargetUrl,
                'remediation_suggestion' => $this->buildRemediationSuggestion($fact, $mismatchedHost, $defaultTargetUrl),
            ];
        }

        if ($matchedExpected !== null) {
            return [
                'verdict' => ProjectFactConflict::VERDICT_CONSISTENT,
                'rule_code' => 'official_domain_matched',
                'confidence_level' => 'deterministic',
                'answer_excerpt' => $this->excerpt($matchedExpected),
                'observed_claim' => $fact->fact_value,
                'remediation_target_url' => $defaultTargetUrl,
                'remediation_suggestion' => null,
            ];
        }

        if ($cueOnlySentence !== null) {
            return [
                'verdict' => ProjectFactConflict::VERDICT_NEEDS_VERIFICATION,
                'rule_code' => 'official_website_unparseable',
                'confidence_level' => 'low_needs_review',
                'answer_excerpt' => $this->excerpt($cueOnlySentence),
                'observed_claim' => null,
                'remediation_target_url' => $defaultTargetUrl,
                'remediation_suggestion' => '回答提及官网但未给出可解析域名，建议人工复核原文并在官网首页及关于页补充显式品牌域名与 Organization schema。',
            ];
        }

        return [
            'verdict' => ProjectFactConflict::VERDICT_NOT_MENTIONED,
            'rule_code' => 'official_website_not_mentioned',
            'confidence_level' => 'deterministic',
            'answer_excerpt' => null,
            'observed_claim' => null,
            'remediation_target_url' => $defaultTargetUrl,
            'remediation_suggestion' => null,
        ];
    }

    /**
     * @param  array<int, string>  $brandSentences
     * @param  list<string>  $competitorTerms
     * @return array<string, mixed>
     */
    private function evaluateNumericFact(
        ProjectBrandFactCard $fact,
        float $expectedNumber,
        array $brandSentences,
        array $competitorTerms,
        ?string $defaultTargetUrl,
    ): array {
        $cues = $this->extractPredicateCues($fact);
        if ($fact->fact_type === 'pricing') {
            $cues = array_merge($cues, ['价格', '定价', '收费', '费用', '起步', '套餐', '报价', '免费', '元', '¥', '￥', '美元', 'USD', 'RMB']);
        }
        if ($fact->unit !== null && trim($fact->unit) !== '') {
            $cues[] = trim($fact->unit);
        }

        $relevantSentences = [];
        foreach ($brandSentences as $sentence) {
            if ($this->textContainsAny($sentence, $cues)) {
                $relevantSentences[] = $sentence;
            }
        }

        if ($relevantSentences === []) {
            return [
                'verdict' => ProjectFactConflict::VERDICT_NOT_MENTIONED,
                'rule_code' => 'numeric_topic_not_mentioned',
                'confidence_level' => 'deterministic',
                'answer_excerpt' => null,
                'observed_claim' => null,
                'remediation_target_url' => $defaultTargetUrl,
                'remediation_suggestion' => null,
            ];
        }

        $matchedSentence = null;
        $mismatchCandidates = [];
        $ambiguousSentence = null;

        foreach ($relevantSentences as $sentence) {
            $numbers = $this->extractNumericCandidates($sentence, $fact->unit);
            if ($numbers === []) {
                if ($ambiguousSentence === null) {
                    $ambiguousSentence = $sentence;
                }
                continue;
            }

            $sentenceMatches = false;
            $sentenceMismatches = [];
            foreach ($numbers as $candidate) {
                if ($this->numbersEqual($candidate['value'], $expectedNumber)) {
                    $sentenceMatches = true;
                } else {
                    $sentenceMismatches[] = $candidate['raw'];
                }
            }

            if ($sentenceMatches && $sentenceMismatches === []) {
                $matchedSentence = $sentence;
            } elseif ($sentenceMatches && $sentenceMismatches !== []) {
                // 同句同时出现匹配与非匹配数字（可能是阶梯价/对比表），标待核实避免误报。
                $ambiguousSentence = $sentence;
            } elseif ($sentenceMismatches !== []) {
                // 若同句同时提及竞品，降级为待核实，防止把竞品数字误归属本品牌。
                if ($competitorTerms !== [] && $this->textContainsAny($sentence, $competitorTerms)) {
                    $ambiguousSentence = $sentence;
                } else {
                    $mismatchCandidates[] = ['sentence' => $sentence, 'raw' => $sentenceMismatches[0]];
                }
            }
        }

        if ($mismatchCandidates !== [] && $matchedSentence === null) {
            $first = $mismatchCandidates[0];

            return [
                'verdict' => ProjectFactConflict::VERDICT_SUSPECTED_ERROR,
                'rule_code' => 'numeric_value_mismatch',
                'confidence_level' => 'deterministic',
                'answer_excerpt' => $this->excerpt($first['sentence']),
                'observed_claim' => $first['raw'],
                'remediation_target_url' => $defaultTargetUrl,
                'remediation_suggestion' => $this->buildRemediationSuggestion($fact, $first['raw'], $defaultTargetUrl),
            ];
        }

        if ($matchedSentence !== null) {
            return [
                'verdict' => ProjectFactConflict::VERDICT_CONSISTENT,
                'rule_code' => 'numeric_value_matched',
                'confidence_level' => 'deterministic',
                'answer_excerpt' => $this->excerpt($matchedSentence),
                'observed_claim' => (string) $fact->fact_value,
                'remediation_target_url' => $defaultTargetUrl,
                'remediation_suggestion' => null,
            ];
        }

        return [
            'verdict' => ProjectFactConflict::VERDICT_NEEDS_VERIFICATION,
            'rule_code' => 'ambiguous_numeric_claim',
            'confidence_level' => 'low_needs_review',
            'answer_excerpt' => $this->excerpt($ambiguousSentence ?? $relevantSentences[0]),
            'observed_claim' => null,
            'remediation_target_url' => $defaultTargetUrl,
            'remediation_suggestion' => '回答涉及该数值/价格话题但存在多个数字、竞品并列或单位不可直接换算，建议人工复核原文并在对应产品/定价页明确口径。',
        ];
    }

    /**
     * @param  array<int, string>  $brandSentences
     * @return array<string, mixed>
     */
    private function evaluateQualificationFact(
        ProjectBrandFactCard $fact,
        array $brandSentences,
        ?string $defaultTargetUrl,
    ): array {
        $qualCues = array_merge([$fact->fact_value], $this->extractPredicateCues($fact), $fact->aliases ?? []);
        $negationCues = ['未通过', '未获得', '没有获得', '不具备', '已过期', '已失效', '未认证', '无此资质', '尚未取得'];

        $matchedSentence = null;
        $ambiguousSentence = null;

        foreach ($brandSentences as $sentence) {
            if (! $this->textContainsAny($sentence, $qualCues)) {
                continue;
            }
            foreach ($negationCues as $neg) {
                if (mb_stripos($sentence, $neg, 0, 'UTF-8') !== false) {
                    return [
                        'verdict' => ProjectFactConflict::VERDICT_SUSPECTED_ERROR,
                        'rule_code' => 'qualification_conflict',
                        'confidence_level' => 'deterministic',
                        'answer_excerpt' => $this->excerpt($sentence),
                        'observed_claim' => $neg,
                        'remediation_target_url' => $defaultTargetUrl,
                        'remediation_suggestion' => $this->buildRemediationSuggestion($fact, $neg, $defaultTargetUrl),
                    ];
                }
            }
            if ($fact->expires_at !== null && preg_match('/(?:有效|过期|截止|到期|至)[^。\n]{0,12}(20\d{2})/u', $sentence, $m) === 1) {
                $observedYear = (int) $m[1];
                if ($observedYear !== (int) $fact->expires_at->year) {
                    return [
                        'verdict' => ProjectFactConflict::VERDICT_SUSPECTED_ERROR,
                        'rule_code' => 'qualification_expiry_mismatch',
                        'confidence_level' => 'deterministic',
                        'answer_excerpt' => $this->excerpt($sentence),
                        'observed_claim' => $m[0],
                        'remediation_target_url' => $defaultTargetUrl,
                        'remediation_suggestion' => $this->buildRemediationSuggestion($fact, $m[0], $defaultTargetUrl),
                    ];
                }
            }

            if ($this->textContainsAny($sentence, [$fact->fact_value])) {
                $matchedSentence = $sentence;
            } elseif ($ambiguousSentence === null) {
                $ambiguousSentence = $sentence;
            }
        }

        if ($matchedSentence !== null) {
            return [
                'verdict' => ProjectFactConflict::VERDICT_CONSISTENT,
                'rule_code' => 'qualification_matched',
                'confidence_level' => 'deterministic',
                'answer_excerpt' => $this->excerpt($matchedSentence),
                'observed_claim' => $fact->fact_value,
                'remediation_target_url' => $defaultTargetUrl,
                'remediation_suggestion' => null,
            ];
        }

        if ($ambiguousSentence !== null) {
            return [
                'verdict' => ProjectFactConflict::VERDICT_NEEDS_VERIFICATION,
                'rule_code' => 'qualification_needs_review',
                'confidence_level' => 'low_needs_review',
                'answer_excerpt' => $this->excerpt($ambiguousSentence),
                'observed_claim' => null,
                'remediation_target_url' => $defaultTargetUrl,
                'remediation_suggestion' => '回答提及相关资质主题但表述与事实卡不完全一致，建议人工核对并在官网合规/资质页补充证书编号与有效期。',
            ];
        }

        return [
            'verdict' => ProjectFactConflict::VERDICT_NOT_MENTIONED,
            'rule_code' => 'qualification_not_mentioned',
            'confidence_level' => 'deterministic',
            'answer_excerpt' => null,
            'observed_claim' => null,
            'remediation_target_url' => $defaultTargetUrl,
            'remediation_suggestion' => null,
        ];
    }

    /**
     * @param  array<int, string>  $brandSentences
     * @return array<string, mixed>
     */
    private function evaluateTextScopeFact(
        ProjectBrandFactCard $fact,
        array $brandSentences,
        ?string $defaultTargetUrl,
    ): array {
        $predicateCues = $this->extractPredicateCues($fact);
        $matchedSentence = null;
        $reviewSentence = null;

        foreach ($brandSentences as $sentence) {
            if ($this->textContainsAny($sentence, [$fact->fact_value])) {
                $matchedSentence = $sentence;
                break;
            }
            if ($predicateCues !== [] && $this->textContainsAny($sentence, $predicateCues) && $reviewSentence === null) {
                $reviewSentence = $sentence;
            }
        }

        if ($matchedSentence !== null) {
            return [
                'verdict' => ProjectFactConflict::VERDICT_CONSISTENT,
                'rule_code' => 'fact_value_matched',
                'confidence_level' => 'deterministic',
                'answer_excerpt' => $this->excerpt($matchedSentence),
                'observed_claim' => $fact->fact_value,
                'remediation_target_url' => $defaultTargetUrl,
                'remediation_suggestion' => null,
            ];
        }

        if ($reviewSentence !== null) {
            return [
                'verdict' => ProjectFactConflict::VERDICT_NEEDS_VERIFICATION,
                'rule_code' => 'semantic_review_recommended',
                'confidence_level' => 'low_needs_review',
                'answer_excerpt' => $this->excerpt($reviewSentence),
                'observed_claim' => null,
                'remediation_target_url' => $defaultTargetUrl,
                'remediation_suggestion' => '确定性规则检测到回答涉及该属性但无法单凭字面判定是否冲突，请人工核对原文；如需自动拦截特定误述，可在事实卡补充「常见误述」。',
            ];
        }

        return [
            'verdict' => ProjectFactConflict::VERDICT_NOT_MENTIONED,
            'rule_code' => 'fact_not_mentioned',
            'confidence_level' => 'deterministic',
            'answer_excerpt' => null,
            'observed_claim' => null,
            'remediation_target_url' => $defaultTargetUrl,
            'remediation_suggestion' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotFact(ProjectBrandFactCard $card): array
    {
        return [
            'fact_card_id' => (int) $card->id,
            'version_number' => (int) $card->version_number,
            'fact_type' => (string) $card->fact_type,
            'fact_type_label' => BrandFactCardService::factTypeLabel((string) $card->fact_type),
            'subject' => (string) $card->subject,
            'predicate' => (string) $card->predicate,
            'fact_value' => (string) $card->fact_value,
            'numeric_value' => $card->numeric_value,
            'unit' => $card->unit,
            'evidence_tier' => (string) $card->evidence_tier,
            'evidence_tier_label' => BrandFactCardService::evidenceTierLabel((string) $card->evidence_tier),
            'evidence_url' => $card->evidence_url,
            'evidence_document_title' => $card->evidence_document_title,
            'evidence_document_version' => $card->evidence_document_version,
            'expires_at' => $card->expires_at?->format('Y-m-d'),
        ];
    }

    private function skippedFactReason(ProjectBrandFactCard $card, CarbonImmutable $now): string
    {
        if ($card->review_status === ProjectBrandFactCard::REVIEW_ARCHIVED) {
            return 'archived';
        }
        if ($card->review_status === ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION) {
            return 'needs_revalidation';
        }
        if ($card->review_status !== ProjectBrandFactCard::REVIEW_APPROVED) {
            return 'unapproved_draft';
        }
        if (! $card->hasValidEvidence()) {
            return 'missing_valid_evidence';
        }
        if ($card->isExpired($now)) {
            return 'expired';
        }
        if ($card->isNotYetEffective($now)) {
            return 'not_yet_effective';
        }

        return 'inactive';
    }

    private function buildRemediationSuggestion(ProjectBrandFactCard $fact, string $observed, ?string $targetUrl): string
    {
        $expected = trim($fact->fact_value.($fact->unit ? ' '.$fact->unit : ''));
        $targetHint = $targetUrl !== null
            ? sprintf('建议在客户公开页面（%s）及对应说明段落中', $targetUrl)
            : '建议在客户官网核心说明页及已公开文档对应段落中';

        return sprintf(
            '%s明确写明「%s · %s：%s」（依据版本 v%d），澄清模型回答中出现的「%s」。请由人工确认后再更新自有公开页面或知识库材料，不自动对外申诉，也不伪造第三方信源。',
            $targetHint,
            $fact->subject,
            $fact->predicate,
            $expected,
            (int) $fact->version_number,
            $observed,
        );
    }

    /**
     * @param  array<string, mixed>  $entityConfig
     * @return list<string>
     */
    private function collectSubjectTerms(ProjectBrandFactCard $fact, array $entityConfig): array
    {
        $terms = array_merge(
            [$fact->subject],
            $fact->aliases ?? [],
            [(string) ($entityConfig['brand']['name'] ?? '')],
            $entityConfig['brand']['aliases'] ?? [],
        );

        return $this->uniqueTerms($terms);
    }

    /**
     * @param  array<string, mixed>  $entityConfig
     * @return list<string>
     */
    private function collectCompetitorTerms(array $entityConfig): array
    {
        $terms = [];
        foreach (($entityConfig['competitors'] ?? []) as $comp) {
            if (! is_array($comp)) {
                continue;
            }
            if (isset($comp['name'])) {
                $terms[] = (string) $comp['name'];
            }
            foreach (($comp['aliases'] ?? []) as $alias) {
                $terms[] = (string) $alias;
            }
        }

        return $this->uniqueTerms($terms);
    }

    /**
     * @return list<string>
     */
    private function extractPredicateCues(ProjectBrandFactCard $fact): array
    {
        $raw = [$fact->predicate];
        $tokens = preg_split('/[\s\/、，,：:（）()\-]+/u', $fact->predicate) ?: [];
        foreach ($tokens as $tok) {
            $t = trim($tok);
            if (mb_strlen($t, 'UTF-8') >= 2) {
                $raw[] = $t;
            }
        }

        return $this->uniqueTerms($raw);
    }

    /**
     * @param  list<string>  $raw
     * @return list<string>
     */
    private function uniqueTerms(array $raw): array
    {
        $seen = [];
        $out = [];
        foreach ($raw as $item) {
            $trimmed = trim((string) $item);
            if ($trimmed === '') {
                continue;
            }
            $key = mb_strtolower($trimmed, 'UTF-8');
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $trimmed;
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function splitSentences(string $text): array
    {
        $parts = preg_split('/(?<=[。！？!?;\n])/u', $text) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $trimmed = trim($part);
            if ($trimmed !== '') {
                $out[] = $trimmed;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $terms
     */
    private function textContainsAny(string $text, array $terms): bool
    {
        foreach ($terms as $term) {
            if ($term === '') {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9]{1,4}$/', $term) === 1) {
                if (preg_match('/(?<![A-Za-z0-9])'.preg_quote($term, '/').'(?![A-Za-z0-9])/i', $text) === 1) {
                    return true;
                }
                continue;
            }
            if (mb_stripos($text, $term, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        return false;
    }

    private function normalizeHost(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (! str_contains($trimmed, '://')) {
            $trimmed = 'https://'.$trimmed;
        }
        $host = parse_url($trimmed, PHP_URL_HOST);
        if (! is_string($host) || trim($host) === '') {
            return null;
        }
        $normalized = strtolower(trim($host, '.'));
        if (str_starts_with($normalized, 'www.')) {
            $normalized = substr($normalized, 4);
        }

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * @return list<string>
     */
    private function extractHostsFromText(string $text): array
    {
        $hosts = [];
        if (preg_match_all('/https?:\/\/[^\s<>"\')\]）】]+/iu', $text, $urlMatches)) {
            foreach ($urlMatches[0] as $url) {
                $h = $this->normalizeHost($url);
                if ($h !== null) {
                    $hosts[$h] = true;
                }
            }
        }
        if (preg_match_all('/(?<![@A-Za-z0-9.-])((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24})(?![A-Za-z0-9-])/i', $text, $domMatches)) {
            foreach ($domMatches[1] as $dom) {
                $h = $this->normalizeHost($dom);
                if ($h !== null) {
                    $hosts[$h] = true;
                }
            }
        }

        return array_keys($hosts);
    }

    private function resolveExpectedNumber(ProjectBrandFactCard $fact): ?float
    {
        if ($fact->numeric_value !== null) {
            return (float) $fact->numeric_value;
        }
        if (preg_match('/(-?\d+(?:,\d{3})*(?:\.\d+)?)/', $fact->fact_value, $m) === 1) {
            return (float) str_replace(',', '', $m[1]);
        }

        return null;
    }

    /**
     * @return list<array{value: float, raw: string}>
     */
    private function extractNumericCandidates(string $sentence, ?string $expectedUnit): array
    {
        $matches = [];
        if (! preg_match_all('/(\d+(?:,\d{3})*(?:\.\d+)?)\s*(万|亿|%|元(?:\/[年月天次])?|¥|￥|USD|RMB|美元|天|年|月|小时|维|GB|MB|KB|项|个)?/u', $sentence, $all, PREG_SET_ORDER)) {
            return [];
        }

        $unitLower = $expectedUnit !== null ? mb_strtolower(trim($expectedUnit), 'UTF-8') : '';
        $preferred = [];
        $fallback = [];

        foreach ($all as $m) {
            $numStr = str_replace(',', '', $m[1]);
            $suffix = trim((string) ($m[2] ?? ''));
            $raw = trim($m[0]);
            $val = (float) $numStr;

            // 跳过明显是年份的四位数（如 2026 年），除非事实本身单位含“年”且期望值 >= 1900。
            if ($val >= 1900 && $val <= 2100 && $suffix === '年' && $unitLower !== '年') {
                continue;
            }

            if ($suffix === '万' && ! str_contains($unitLower, '万')) {
                $val *= 10000;
            } elseif ($suffix === '亿' && ! str_contains($unitLower, '亿')) {
                $val *= 100000000;
            }

            $entry = ['value' => $val, 'raw' => $raw];
            if ($unitLower !== '' && $suffix !== '' && (str_contains($unitLower, mb_strtolower($suffix, 'UTF-8')) || str_contains(mb_strtolower($suffix, 'UTF-8'), $unitLower))) {
                $preferred[] = $entry;
            } else {
                $fallback[] = $entry;
            }
        }

        return $preferred !== [] ? $preferred : $fallback;
    }

    private function numbersEqual(float $a, float $b): bool
    {
        $tolerance = max(0.0001, abs($b) * 1e-6);

        return abs($a - $b) <= $tolerance;
    }

    private function excerpt(string $text): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if (mb_strlen($clean, 'UTF-8') <= self::EXCERPT_MAX_CHARS) {
            return $clean;
        }

        return mb_substr($clean, 0, self::EXCERPT_MAX_CHARS - 1, 'UTF-8').'…';
    }

    private function safeProjectUrl(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F\s]/', $trimmed) === 1) {
            return null;
        }
        $parts = parse_url($trimmed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        return in_array($scheme, ['http', 'https'], true) && ! empty($parts['host']) ? $trimmed : null;
    }

    private function assertTenantOwnership(Project $project): void
    {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }
    }

    private function assertAuditRunBelongsToProject(Project $project, ProjectFactAuditRun $auditRun): void
    {
        $this->assertTenantOwnership($project);
        if ((int) $auditRun->tenant_id !== (int) $project->tenant_id || (int) $auditRun->project_id !== (int) $project->id) {
            abort(404);
        }
    }
}
