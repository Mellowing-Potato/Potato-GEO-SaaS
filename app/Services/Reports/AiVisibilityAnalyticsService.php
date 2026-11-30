<?php

namespace App\Services\Reports;

use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Project;
use App\Services\Geo\AiVisibility\AiVisibilityConfigurationResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * AI 可见性运行历史与 GEO-07 同口径分母聚合。
 *
 * 页面两层数据都在这：
 *  - 批次摘要（运行历史列表：问题数/完成数/耗时/Tokens——「第 3/10 个问题」进度的数据源）；
 *  - 页头统计与固定问集同口径分母概览（按 question_set_version_id + config_version 严格切分，
 *    绝不把不同问集版本或不同模型配置混算平均，失败/未知单列不混入品牌指标合格分母）。
 */
final class AiVisibilityAnalyticsService
{
    public function __construct(
        private readonly AiVisibilityConfigurationResolver $config,
    ) {}

    /**
     * 把 run 行按 batch_id 折成批次摘要。
     *
     * @param  Collection<int, AiVisibilityRun>  $runs
     * @return list<array<string, mixed>>
     */
    public function batchSummaries(Collection $runs): array
    {
        $batches = $runs->groupBy('batch_id');

        $summaries = [];
        foreach ($batches as $batchId => $batchRuns) {
            /** @var Collection<int, AiVisibilityRun> $batchRuns */
            $sorted = $batchRuns->sortBy('question_index')->values();
            $first = $sorted->first();

            $summaries[] = [
                'batch_id' => (string) $batchId,
                'created_at' => optional($first->created_at)->toIso8601String(),
                'project_id' => $first->project_id,
                'question_set_id' => $first->question_set_id,
                'question_set_version_id' => $first->question_set_version_id,
                'config_version' => $first->config_version,
                'locale' => $first->locale,
                'planned_samples' => $first->planned_samples,
                'question_count' => $sorted->count(),
                'completed_count' => $sorted->where('status', AiVisibilityRun::STATUS_COMPLETED)->count(),
                'failed_count' => $sorted->where('status', AiVisibilityRun::STATUS_FAILED)->count(),
                'reconciling_count' => $sorted->where('status', AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED)->count(),
                'running_count' => $sorted->whereIn('status', [
                    AiVisibilityRun::STATUS_PENDING,
                    AiVisibilityRun::STATUS_RUNNING,
                ])->count(),
                'duration_seconds' => round((float) $sorted->sum('duration_seconds'), 2),
                'total_tokens' => (int) $sorted->sum('prompt_tokens') + (int) $sorted->sum('completion_tokens'),
                'questions' => $sorted->map(fn (AiVisibilityRun $run) => [
                    'run_id' => $run->id,
                    'question_index' => $run->question_index,
                    'question_item_key' => $run->question_item_key,
                    'sample_no' => $run->sample_no,
                    'intent_tier' => $run->intent_tier,
                    'is_branded' => $run->is_branded,
                    'question' => $run->question,
                    'status' => $run->status,
                ])->values()->all(),
            ];
        }

        return $summaries;
    }

    /**
     * 页头统计（当前租户筛选后的全部运行，不受列表分页影响）。
     *
     * @return array<string, mixed>
     */
    public function overview(Builder $runsQuery): array
    {
        $runs = (clone $runsQuery)->select([
            'id',
            'status',
            'prompt_tokens',
            'completion_tokens',
            'metadata',
        ])->get();

        $sourceCount = AiVisibilitySource::query()
            ->whereIn('run_id', (clone $runsQuery)->select('ai_visibility_runs.id'))
            ->count();

        return [
            'total_questions' => $runs->count(),
            'completed_questions' => $runs->where('status', AiVisibilityRun::STATUS_COMPLETED)->count(),
            'failed_questions' => $runs->where('status', AiVisibilityRun::STATUS_FAILED)->count(),
            'reconciling_questions' => $runs->where('status', AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED)->count(),
            'total_sources' => $sourceCount,
            'total_tokens' => (int) $runs->sum('prompt_tokens') + (int) $runs->sum('completion_tokens'),
        ];
    }

    /**
     * GEO-07：按相同 (question_set_version_id, config_version) 切分可比口径。
     * 不同问集版本或不同模型配置绝不混算平均；自由提问运行单列在 unversioned_runs_count。
     *
     * @return array<string, mixed>
     */
    public function cohortsSummary(
        Project $project,
        ?int $questionSetId = null,
        ?int $questionSetVersionId = null,
    ): array {
        $baseQuery = AiVisibilityRun::query()
            ->where('project_id', $project->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $unversionedCount = (clone $baseQuery)
            ->where(function (Builder $q): void {
                $q->whereNull('question_set_version_id')
                    ->orWhereNull('config_version');
            })
            ->count();

        $cohortQuery = (clone $baseQuery)
            ->whereNotNull('question_set_version_id')
            ->whereNotNull('config_version');

        if ($questionSetId !== null && $questionSetId > 0) {
            $cohortQuery->where('question_set_id', $questionSetId);
        }
        if ($questionSetVersionId !== null && $questionSetVersionId > 0) {
            $cohortQuery->where('question_set_version_id', $questionSetVersionId);
        }

        $runs = $cohortQuery->get();
        $brandTerms = $this->brandTerms($project);

        if ($runs->isEmpty()) {
            return [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'brand_name' => $project->brand_name,
                'brand_evaluated' => $brandTerms !== [],
                'unversioned_runs_count' => $unversionedCount,
                'cohorts' => [],
            ];
        }

        $versionIds = $runs->pluck('question_set_version_id')->filter()->unique()->values()->all();
        $setIds = $runs->pluck('question_set_id')->filter()->unique()->values()->all();

        $versions = AiVisibilityQuestionSetVersion::query()
            ->where('project_id', $project->id)
            ->whereIn('id', $versionIds)
            ->get()
            ->keyBy('id');

        $sets = AiVisibilityQuestionSet::query()
            ->where('project_id', $project->id)
            ->whereIn('id', $setIds)
            ->get()
            ->keyBy('id');

        $grouped = $runs->groupBy(
            static fn (AiVisibilityRun $run): string => $run->question_set_version_id.'|'.$run->config_version,
        );

        $cohorts = [];
        foreach ($grouped as $cohortRuns) {
            /** @var Collection<int, AiVisibilityRun> $cohortRuns */
            $latestRun = $cohortRuns->first();
            $version = $versions->get($latestRun->question_set_version_id);
            $set = $sets->get($latestRun->question_set_id);

            $batches = [];
            foreach ($cohortRuns->groupBy('batch_id') as $batchId => $batchRuns) {
                /** @var Collection<int, AiVisibilityRun> $batchRuns */
                $sortedBatch = $batchRuns->sortBy('question_index')->values();
                $batchFirst = $sortedBatch->first();
                $batches[] = [
                    'batch_id' => (string) $batchId,
                    'created_at' => optional($batchFirst->created_at)->toIso8601String(),
                    'planned_samples' => (int) ($batchFirst->planned_samples ?? 1),
                    'denominator' => $this->denominatorMetrics($sortedBatch, $brandTerms, includeBrandRate: false),
                    'by_brand_hint' => $this->stratifyByBrandHint($sortedBatch, $brandTerms),
                    'by_intent_tier' => $this->stratifyByIntentTier($sortedBatch, $brandTerms),
                ];
            }

            $cohorts[] = [
                'cohort_key' => $latestRun->question_set_version_id.':'.$latestRun->config_version,
                'question_set_id' => $latestRun->question_set_id,
                'question_set_name' => $set?->name ?? ('固定问集 #'.$latestRun->question_set_id),
                'question_set_version_id' => $latestRun->question_set_version_id,
                'version_number' => $version?->version_number,
                'version_question_count' => $version?->question_count,
                'content_hash' => $version?->content_hash,
                'locale' => $latestRun->locale ?? $version?->locale ?? 'zh-CN',
                'config_version' => (string) $latestRun->config_version,
                'visibility_connection_id' => $latestRun->visibility_connection_id,
                'engine_key' => $latestRun->engine_key,
                'engine_label' => $latestRun->engine_label,
                'protocol_version' => $latestRun->protocol_version,
                'provider' => $latestRun->provider,
                'model' => $latestRun->model,
                'latest_run_at' => optional($latestRun->created_at)->toIso8601String(),
                'batch_count' => count($batches),
                'denominator' => $this->denominatorMetrics($cohortRuns, $brandTerms, includeBrandRate: false),
                'by_brand_hint' => $this->stratifyByBrandHint($cohortRuns, $brandTerms),
                'by_intent_tier' => $this->stratifyByIntentTier($cohortRuns, $brandTerms),
                'batches' => $batches,
            ];
        }

        return [
            'project_id' => $project->id,
            'project_name' => $project->name,
            'brand_name' => $project->brand_name,
            'brand_evaluated' => $brandTerms !== [],
            'unversioned_runs_count' => $unversionedCount,
            'cohorts' => $cohorts,
        ];
    }

    /**
     * 组装单轮批次的分母与逐样本导出明细（严格受当前租户作用域限制）。
     *
     * @return array<string, mixed>|null
     */
    public function buildBatchExportPayload(string $batchId): ?array
    {
        $runs = AiVisibilityRun::query()
            ->where('batch_id', $batchId)
            ->orderBy('question_index')
            ->orderBy('id')
            ->get();

        if ($runs->isEmpty()) {
            return null;
        }

        $first = $runs->first();
        $project = Project::withTrashed()->whereKey($first->project_id)->first();
        $brandTerms = $project ? $this->brandTerms($project) : [];

        $version = $first->question_set_version_id
            ? AiVisibilityQuestionSetVersion::query()->whereKey($first->question_set_version_id)->first()
            : null;
        $set = $first->question_set_id
            ? AiVisibilityQuestionSet::query()->whereKey($first->question_set_id)->first()
            : null;

        return [
            'object' => 'ai_visibility_batch_denominator_export',
            'batch_id' => $batchId,
            'project_id' => $first->project_id,
            'project_name' => $project?->name,
            'brand_name' => $project?->brand_name,
            'brand_evaluated' => $brandTerms !== [],
            'exported_at' => now()->toIso8601String(),
            'cohort' => $first->question_set_version_id !== null ? [
                'question_set_id' => $first->question_set_id,
                'question_set_name' => $set?->name,
                'question_set_version_id' => $first->question_set_version_id,
                'version_number' => $version?->version_number,
                'locale' => $first->locale ?? $version?->locale ?? 'zh-CN',
                'config_version' => $first->config_version,
                'provider' => $first->provider,
                'model' => $first->model,
                'planned_samples' => (int) ($first->planned_samples ?? 1),
            ] : null,
            'denominator' => $this->denominatorMetrics($runs, $brandTerms, includeBrandRate: false),
            'by_brand_hint' => $this->stratifyByBrandHint($runs, $brandTerms),
            'by_intent_tier' => $this->stratifyByIntentTier($runs, $brandTerms),
            'samples' => $runs->map(function (AiVisibilityRun $run) use ($brandTerms): array {
                $qualified = $this->isQualifiedRun($run);
                $mentioned = ($qualified && $brandTerms !== [])
                    ? $this->answerMentionsBrand((string) $run->answer_text, $brandTerms)
                    : null;

                return [
                    'run_id' => $run->id,
                    'question_index' => $run->question_index,
                    'question_item_key' => $run->question_item_key,
                    'sample_no' => $run->sample_no,
                    'planned_samples' => $run->planned_samples,
                    'question' => $run->question,
                    'intent_tier' => $run->intent_tier,
                    'is_branded' => $run->is_branded,
                    'brand_type' => $run->is_branded === null ? null : ($run->is_branded ? 'branded' : 'unbranded'),
                    'status' => $run->status,
                    'qualified_in_denominator' => $qualified,
                    'brand_mentioned' => $mentioned,
                    'provider' => $run->provider,
                    'model' => $run->model,
                    'locale' => $run->locale,
                    'config_version' => $run->config_version,
                    'search_call_count' => (int) $run->search_call_count,
                    'search_count_estimated' => $run->searchCountEstimated(),
                    'total_tokens' => data_get($run->metadata, 'usage_available') === true
                        ? (int) $run->prompt_tokens + (int) $run->completion_tokens : null,
                    'created_at' => optional($run->created_at)->toIso8601String(),
                    'completed_at' => optional($run->completed_at)?->toIso8601String(),
                    'error_message' => $run->error_message,
                ];
            })->values()->all(),
        ];
    }

    /**
     * 生成带 UTF-8 BOM 与电子表格公式防注入转义的 CSV 文本。
     *
     * @param  array<string, mixed>  $export
     */
    public function formatBatchExportCsv(array $export): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");

        fputcsv($handle, [
            'batch_id',
            'project_id',
            'question_set_version_id',
            'version_number',
            'config_version',
            'locale',
            'provider',
            'model',
            'batch_planned_count',
            'batch_qualified_completed_count',
            'batch_failed_count',
            'batch_unknown_count',
            'batch_missing_rate',
            'run_id',
            'question_item_key',
            'sample_no',
            'planned_samples',
            'brand_type',
            'intent_tier',
            'question',
            'status',
            'qualified_in_denominator',
            'brand_mentioned',
            'search_call_count',
            'total_tokens',
            'created_at',
            'completed_at',
            'error_message',
        ]);

        $cohort = $export['cohort'] ?? [];
        $denom = $export['denominator'] ?? [];

        foreach ($export['samples'] ?? [] as $sample) {
            fputcsv($handle, array_map([$this, 'csvSafeCell'], [
                $export['batch_id'] ?? '',
                $export['project_id'] ?? '',
                $cohort['question_set_version_id'] ?? '',
                $cohort['version_number'] ?? '',
                $sample['config_version'] ?? ($cohort['config_version'] ?? ''),
                $sample['locale'] ?? ($cohort['locale'] ?? ''),
                $sample['provider'] ?? '',
                $sample['model'] ?? '',
                $denom['planned_count'] ?? 0,
                $denom['qualified_completed_count'] ?? 0,
                $denom['failed_count'] ?? 0,
                $denom['unknown_count'] ?? 0,
                $denom['missing_rate'] ?? '',
                $sample['run_id'] ?? '',
                $sample['question_item_key'] ?? '',
                $sample['sample_no'] ?? '',
                $sample['planned_samples'] ?? '',
                $sample['brand_type'] ?? '',
                $sample['intent_tier'] ?? '',
                $sample['question'] ?? '',
                $sample['status'] ?? '',
                ($sample['qualified_in_denominator'] ?? false) ? '1' : '0',
                $sample['brand_mentioned'] === null ? '' : ($sample['brand_mentioned'] ? '1' : '0'),
                $sample['search_call_count'] ?? 0,
                $sample['total_tokens'] ?? '',
                $sample['created_at'] ?? '',
                $sample['completed_at'] ?? '',
                $sample['error_message'] ?? '',
            ]));
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * @param  Collection<int, AiVisibilityRun>  $runs
     * @param  list<string>  $brandTerms
     * @return array<string, mixed>
     */
    private function denominatorMetrics(Collection $runs, array $brandTerms, bool $includeBrandRate = true): array
    {
        $planned = $runs->count();
        $qualifiedRuns = $runs->filter(fn (AiVisibilityRun $run): bool => $this->isQualifiedRun($run));
        $qualified = $qualifiedRuns->count();

        $unknown = $runs->where('status', AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED)->count();
        $inProgress = $runs->whereIn('status', [
            AiVisibilityRun::STATUS_PENDING,
            AiVisibilityRun::STATUS_RUNNING,
        ])->count();
        // completed 但正文为空的异常记录归入失败样本，绝不计入合格分母。
        $failed = $planned - $qualified - $unknown - $inProgress;
        $missing = $failed + $unknown;

        $metrics = [
            'planned_count' => $planned,
            'qualified_completed_count' => $qualified,
            'failed_count' => $failed,
            'unknown_count' => $unknown,
            'in_progress_count' => $inProgress,
            'missing_count' => $missing,
            'coverage_rate' => $planned > 0 ? round($qualified / $planned, 4) : null,
            'missing_rate' => $planned > 0 ? round($missing / $planned, 4) : null,
        ];

        if ($includeBrandRate) {
            if ($brandTerms === []) {
                $metrics['brand_mentioned_count'] = null;
                $metrics['brand_mention_rate'] = null;
            } else {
                $mentioned = $qualifiedRuns->filter(
                    fn (AiVisibilityRun $run): bool => $this->answerMentionsBrand((string) $run->answer_text, $brandTerms),
                )->count();
                $metrics['brand_mentioned_count'] = $mentioned;
                // 品牌提及率分母严格使用合格已完成回答数；失败/未知绝不充当“未提及”分母。
                $metrics['brand_mention_rate'] = $qualified > 0 ? round($mentioned / $qualified, 4) : null;
            }
        }

        return $metrics;
    }

    /**
     * @param  Collection<int, AiVisibilityRun>  $runs
     * @param  list<string>  $brandTerms
     * @return array{branded: array<string, mixed>, unbranded: array<string, mixed>}
     */
    private function stratifyByBrandHint(Collection $runs, array $brandTerms): array
    {
        $brandedRuns = $runs->filter(static fn (AiVisibilityRun $run): bool => $run->is_branded === true);
        $unbrandedRuns = $runs->filter(static fn (AiVisibilityRun $run): bool => $run->is_branded === false);

        return [
            'branded' => $this->denominatorMetrics($brandedRuns, $brandTerms, includeBrandRate: true),
            'unbranded' => $this->denominatorMetrics($unbrandedRuns, $brandTerms, includeBrandRate: true),
        ];
    }

    /**
     * @param  Collection<int, AiVisibilityRun>  $runs
     * @param  list<string>  $brandTerms
     * @return array<string, array<string, mixed>>
     */
    private function stratifyByIntentTier(Collection $runs, array $brandTerms): array
    {
        $result = [];
        foreach (AiVisibilityQuestionSetItem::INTENT_TIERS as $tier) {
            $tierRuns = $runs->where('intent_tier', $tier);
            $result[$tier] = $this->denominatorMetrics($tierRuns, $brandTerms, includeBrandRate: true);
        }

        return $result;
    }

    private function isQualifiedRun(AiVisibilityRun $run): bool
    {
        if ($run->search_performed === false || data_get($run->metadata, 'search_performed') === false) {
            return false;
        }

        return $run->status === AiVisibilityRun::STATUS_COMPLETED
            && trim((string) $run->answer_text) !== '';
    }

    /**
     * @param  list<string>  $brandTerms
     */
    private function answerMentionsBrand(string $answerText, array $brandTerms): bool
    {
        foreach ($brandTerms as $term) {
            if ($term !== '' && mb_stripos($answerText, $term) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function brandTerms(Project $project): array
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

    private function csvSafeCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str) === 1) {
            return "'".$str;
        }

        return $str;
    }
}
