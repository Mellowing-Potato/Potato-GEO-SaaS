<?php

namespace App\Services\Geo\AiVisibility;

use App\Jobs\RunAiVisibilityJob;
use App\Models\AiVisibilityConnection;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\ModelCallLog;
use App\Models\SkillExecution;
use App\Services\AI\ModelConnectionUnavailable;
use App\Services\Billing\AssistUsageRecorder;
use App\Services\DTOs\AiProviderCallResult;
use App\Services\Enums\SkillCategory;
use App\Support\OperationalTextRedactor;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/** Monitor execution, multi-engine dispatch, usage attribution, saved results and report delivery. */
final class AiVisibilityService
{
    public function __construct(
        private readonly DoubaoArkResponsesClient $client,
        private readonly AiVisibilityConfigurationResolver $config,
        private readonly AiStructuredOutputHealthCheck $healthCheck,
        private readonly AssistUsageRecorder $assistRecorder,
        private readonly VisibilityAdapterRegistry $adapters,
        private readonly AiVisibilityConnectionService $connections,
    ) {}

    /**
     * 创建一轮监测（问题 × 引擎 = 独立 run，共享 batch_id 与 comparison_group_id）并派发独立 Job。
     * 调用前提：已在租户中间件上下文（HTTP）或 TenantContext（Job）中。
     *
     * @param  list<string>  $questions  已校验（1..max、每条非空）
     * @param  array<int, mixed>|null  $connectionIds  可选引擎连接 ID 列表
     * @return array{batch_id: string, comparison_group_id: string, runs: list<AiVisibilityRun>}
     */
    public function createRuns(int $userId, int $projectId, array $questions, ?array $connectionIds = null): array
    {
        $batchId = (string) Str::uuid();
        $comparisonGroupId = (string) Str::uuid();
        $tenantId = (int) TenantContext::id();
        $normalizedQuestions = array_values($questions);

        if ($connectionIds !== null || $this->config->hasAnyActiveConnection($tenantId)) {
            $plans = $this->connections->resolveDispatchPlans($tenantId, $connectionIds);
        } else {
            $fallbackSnapshot = $this->config->snapshot();
            $plans = [[
                'visibility_connection_id' => null,
                'engine_key' => AiVisibilityConfigurationResolver::LEGACY_SELECTION_ID,
                'engine_label' => $this->config->providerLabel($this->config->providerName()),
                'provider' => $fallbackSnapshot['provider'] ?? $this->config->providerName(),
                'model' => $fallbackSnapshot['model'] ?? '',
                'locale' => 'zh-CN',
                'protocol_version' => $this->config->defaultProtocolVersion($this->config->providerName()),
                'snapshot' => $fallbackSnapshot,
                'config_version' => null,
            ]];
        }

        $plannedCalls = count($normalizedQuestions) * count($plans);

        $runs = DB::transaction(function () use (
            $tenantId,
            $userId,
            $projectId,
            $batchId,
            $comparisonGroupId,
            $normalizedQuestions,
            $plans,
            $plannedCalls,
            $connectionIds,
        ): array {
            if ($tenantId > 0) {
                $this->connections->assertDailyBudgetWithinLimitLocked($tenantId, $plannedCalls);
            }

            $created = [];
            $questionIndex = 0;
            $hasExplicitConnections = $connectionIds !== null
                || count($plans) > 1
                || (($plans[0]['visibility_connection_id'] ?? null) !== null);

            foreach ($normalizedQuestions as $question) {
                foreach ($plans as $plan) {
                    $attrs = [
                        'project_id' => $projectId,
                        'user_id' => $userId,
                        'batch_id' => $batchId,
                        'comparison_group_id' => $comparisonGroupId,
                        'question_index' => $questionIndex++,
                        'question' => $question,
                        'visibility_connection_id' => $plan['visibility_connection_id'],
                        'engine_key' => $plan['engine_key'],
                        'engine_label' => $plan['engine_label'],
                        'protocol_version' => $plan['protocol_version'],
                        'status' => AiVisibilityRun::STATUS_PENDING,
                        'provider' => $plan['provider'],
                        'model' => $plan['model'],
                        'model_connection_snapshot' => $plan['snapshot'],
                    ];
                    if ($hasExplicitConnections) {
                        $attrs['locale'] = $plan['locale'];
                    }
                    $created[] = AiVisibilityRun::query()->create($attrs);
                }
            }

            return $created;
        });

        foreach ($runs as $run) {
            RunAiVisibilityJob::dispatch($run->id, $run->tenant_id);
        }

        return [
            'batch_id' => $batchId,
            'comparison_group_id' => $comparisonGroupId,
            'runs' => $runs,
        ];
    }

    /**
     * GEO-07 + GEO-01：按不可变问集版本、勾选引擎集合与重复采样次数创建可比采样批次。
     * 一行「问题 × 引擎 × sample_no」= 一条独立 AiVisibilityRun + 独立 Job；
     * 每个引擎各自生成独立的单引擎 config_version，严禁跨引擎混算平均。
     *
     * @param  array<int, mixed>|null  $connectionIds
     * @return array{
     *   batch_id: string,
     *   comparison_group_id: string,
     *   config_version: string,
     *   config_versions: list<string>,
     *   engine_count: int,
     *   runs: list<AiVisibilityRun>
     * }
     */
    public function createCohortRuns(
        int $userId,
        int $projectId,
        AiVisibilityQuestionSetVersion $version,
        int $sampleCount,
        ?array $connectionIds = null,
    ): array {
        $batchId = (string) Str::uuid();
        $comparisonGroupId = (string) Str::uuid();
        $tenantId = (int) $version->tenant_id;
        $locale = trim((string) $version->locale) !== '' ? trim((string) $version->locale) : 'zh-CN';
        $plans = $this->connections->resolveDispatchPlans($tenantId, $connectionIds, $locale);

        $items = $version->relationLoaded('items')
            ? $version->items->sortBy('sort_order')->values()
            : $version->items()->orderBy('sort_order')->orderBy('id')->get();

        $plannedCalls = $items->count() * count($plans) * $sampleCount;

        $runs = DB::transaction(function () use (
            $tenantId,
            $userId,
            $projectId,
            $batchId,
            $comparisonGroupId,
            $version,
            $items,
            $sampleCount,
            $locale,
            $plans,
            $plannedCalls,
        ): array {
            if ($tenantId > 0) {
                $this->connections->assertDailyBudgetWithinLimitLocked($tenantId, $plannedCalls);
            }

            $created = [];
            $questionIndex = 0;
            foreach ($items as $item) {
                /** @var AiVisibilityQuestionSetItem $item */
                foreach ($plans as $plan) {
                    for ($sampleNo = 1; $sampleNo <= $sampleCount; $sampleNo++) {
                        $created[] = AiVisibilityRun::query()->create([
                            'project_id' => $projectId,
                            'user_id' => $userId,
                            'batch_id' => $batchId,
                            'comparison_group_id' => $comparisonGroupId,
                            'question_index' => $questionIndex++,
                            'question' => $item->question,
                            'question_set_id' => $version->question_set_id,
                            'question_set_version_id' => $version->id,
                            'question_item_key' => $item->item_key,
                            'intent_tier' => $item->intent_tier,
                            'is_branded' => (bool) $item->is_branded,
                            'sample_no' => $sampleNo,
                            'planned_samples' => $sampleCount,
                            'locale' => $locale,
                            'config_version' => $plan['config_version'],
                            'visibility_connection_id' => $plan['visibility_connection_id'],
                            'engine_key' => $plan['engine_key'],
                            'engine_label' => $plan['engine_label'],
                            'protocol_version' => $plan['protocol_version'],
                            'status' => AiVisibilityRun::STATUS_PENDING,
                            'provider' => $plan['provider'],
                            'model' => $plan['model'],
                            'model_connection_snapshot' => $plan['snapshot'],
                        ]);
                    }
                }
            }

            return $created;
        });

        foreach ($runs as $run) {
            RunAiVisibilityJob::dispatch($run->id, $run->tenant_id);
        }

        $configVersions = array_values(array_unique(array_column($plans, 'config_version')));

        return [
            'batch_id' => $batchId,
            'comparison_group_id' => $comparisonGroupId,
            'config_version' => $configVersions[0] ?? '',
            'config_versions' => $configVersions,
            'engine_count' => count($plans),
            'runs' => $runs,
        ];
    }

    /**
     * 执行一个问题（Job 调用；TenantContext 已由 Job 还原）。
     */
    public function executeQuestion(int $runId, bool $recoveryOnly = false): void
    {
        $run = AiVisibilityRun::query()->find($runId);
        if (! $run) {
            Log::error('AiVisibilityService: run not found.', ['run_id' => $runId]);

            return;
        }

        if ($run->status === AiVisibilityRun::STATUS_COMPLETED) {
            return;
        }

        // CAS claim one pending run, or one explicitly unresolved old attempt.
        $claimStatus = $recoveryOnly ? AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED : AiVisibilityRun::STATUS_PENDING;
        $claimed = AiVisibilityRun::query()
            ->where('id', $runId)
            ->where('status', $claimStatus)
            ->update([
                'status' => AiVisibilityRun::STATUS_RUNNING,
                'started_at' => now(),
                'completed_at' => null,
            ]);
        if ($claimed === 0) {
            Log::info('AiVisibilityService: run no longer pending, aborting.', [
                'run_id' => $runId,
                'status' => $run->status,
            ]);

            return;
        }

        $run = $run->fresh();

        if (! $run->project_id) {
            $this->finalizeFailure($run, '缺少项目归属，任务未执行。');

            return;
        }

        try {
            $snapshot = $run->model_connection_snapshot;
            $isMultiEngineConnection = $run->visibility_connection_id !== null
                || (is_array($snapshot) && ($snapshot['source'] ?? null) === 'visibility_connection');

            if (! $recoveryOnly) {
                if (! is_array($snapshot) || $snapshot === []) {
                    throw new ModelConnectionUnavailable('任务缺少入队时的模型连接记录，未发送请求。请确认当前模型后重新提交。');
                }
                $pinnedTarget = $this->config->resolvePinnedTarget($snapshot);
            } else {
                $pinnedTarget = null;
                if ($isMultiEngineConnection) {
                    $connId = $run->visibility_connection_id ?? (int) ($snapshot['connection_id'] ?? 0);
                    $liveConn = ($connId > 0 && Schema::hasTable('ai_visibility_connections'))
                        ? AiVisibilityConnection::withoutGlobalScopes()
                            ->where('tenant_id', $run->tenant_id)
                            ->find($connId)
                        : null;
                    if ($liveConn === null || ! $liveConn->is_active) {
                        AiVisibilityRun::query()->whereKey($run->id)->update([
                            'status' => AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED,
                            'completed_at' => now(),
                        ]);

                        return;
                    }
                    $pinnedTarget = $this->config->targetFromConnection($liveConn);
                }
            }

            // Store the logical supplier attempt on the durable question row before
            // sending. A job restart must reuse it, never creating a duplicate POST.
            $attemptMetadata = $run->metadata ?? [];
            $attemptMetadata['model_client_request_id'] ??= 'visibility:'.$run->id.':supplier:1';
            $run->update(['metadata' => $attemptMetadata]);

            $checkpoint = function (array $receipt) use ($run): void {
                DB::transaction(function () use ($run, $receipt): void {
                    $current = AiVisibilityRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
                    if ($current->status !== AiVisibilityRun::STATUS_RUNNING) {
                        throw new \RuntimeException('Monitoring run is no longer owned by this request.');
                    }
                    $current->update(['metadata' => array_merge($current->metadata ?? [], ['provider_attempt' => $receipt])]);
                });
            };

            if ($recoveryOnly) {
                $result = $isMultiEngineConnection && $pinnedTarget !== null
                    ? $this->adapters->get($pinnedTarget->provider)->recover(
                        connection: $pinnedTarget,
                        question: $run->question,
                        taskId: 'visibility:'.$run->id,
                        clientRequestId: $attemptMetadata['model_client_request_id'],
                        receipt: $attemptMetadata['provider_attempt'] ?? [],
                    )
                    : $this->client->recover(
                        $run->question,
                        'visibility:'.$run->id,
                        $attemptMetadata['model_client_request_id'],
                        $attemptMetadata['provider_attempt'] ?? [],
                    );
            } else {
                $result = $isMultiEngineConnection && $pinnedTarget !== null
                    ? $this->adapters->get($pinnedTarget->provider)->ask(
                        connection: $pinnedTarget,
                        question: $run->question,
                        taskId: 'visibility:'.$run->id,
                        clientRequestId: $attemptMetadata['model_client_request_id'],
                        checkpoint: $checkpoint,
                        reverifyConnection: fn (): VisibilityConnectionTarget => $this->config->resolvePinnedTarget($snapshot),
                    )
                    : $this->client->ask(
                        $run->question,
                        'visibility:'.$run->id,
                        $attemptMetadata['model_client_request_id'],
                        $checkpoint,
                        connectionSnapshot: $snapshot,
                    );
            }
        } catch (ModelConnectionUnavailable $e) {
            // This exception is raised only before POST. Do not record fictitious
            // supplier usage or leave a local preparation looking like an unknown call.
            $metadata = $run->fresh()->metadata ?? [];
            unset($metadata['model_client_request_id'], $metadata['provider_attempt']);
            $run->update(['metadata' => $metadata]);
            $this->finalizeFailure($run, $e->getMessage());

            return;
        }
        $run = $run->fresh();

        if ($result->pendingReconciliation) {
            $this->recordUsage($run, $result);
            AiVisibilityRun::query()->whereKey($run->id)->update([
                'status' => AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED,
                'protocol_version' => $run->protocol_version ?: $result->protocolVersion,
                'error_message' => $result->errorMessage ?? '供应商请求结果待核对。',
                'completed_at' => now(),
            ]);

            return;
        }

        $health = $this->healthCheck->evaluate($result);

        if (! $result->success) {
            $this->persistFailedAttemptUsage($run, $result, $health);
            $this->finalizeFailure($run, $result->errorMessage ?? 'AI 上游调用失败。');

            return;
        }

        $usageSnapshot = $this->recordUsage($run, $result);
        $this->persistSources($run, $result->sources);

        $searchPerformed = $result->isSearchPerformed();
        $extraMetadata = [
            'usage_available' => ($result->gateway['usage_available'] ?? true) !== false,
            'search_queries' => $result->searchQueries,
            'search_count_estimated' => $result->searchCountEstimated,
            'search_performed' => $searchPerformed,
            'protocol_version' => $result->protocolVersion,
            'health' => $health,
            'upstream_status' => $result->finishReason,
        ];
        if ($isMultiEngineConnection || $result->answerCitations !== [] || $result->structuredCitationsSupported) {
            $extraMetadata['answer_citations'] = $result->answerCitations;
            $extraMetadata['structured_citations_supported'] = $result->structuredCitationsSupported;
        }
        if ($result->usage !== []) {
            $extraMetadata['usage_detail'] = $result->usage;
        }
        if (array_key_exists('x_tools_web_search_count', $result->usage) && $result->usage['x_tools_web_search_count'] !== null) {
            $extraMetadata['x_tools_web_search_count'] = $result->usage['x_tools_web_search_count'];
        }
        $failureCategory = $result->failureCategory ?? ($searchPerformed ? null : 'search_not_performed');
        if ($failureCategory !== null) {
            $extraMetadata['failure_category'] = $failureCategory;
        }

        $metadata = array_merge($run->metadata ?? [], $extraMetadata, $usageSnapshot);

        AiVisibilityRun::query()->where('id', $run->id)->update([
            'answer_text' => $result->answerText,
            'prompt_tokens' => $result->promptTokens,
            'completion_tokens' => $result->completionTokens,
            'cached_tokens' => $result->cachedTokens,
            'search_call_count' => $result->searchCallCount,
            'search_performed' => $searchPerformed,
            'protocol_version' => $run->protocol_version ?: $result->protocolVersion,
            'duration_seconds' => $result->durationSeconds,
            'error_message' => $searchPerformed
                ? null
                : '上游模型本次未触发实际联网搜索（search_performed=false），不计入合格联网样本。',
            'metadata' => $metadata,
            'status' => $searchPerformed ? AiVisibilityRun::STATUS_COMPLETED : AiVisibilityRun::STATUS_FAILED,
            'completed_at' => now(),
        ]);

        Log::info('AiVisibilityService: run completed.', [
            'run_id' => $run->id,
            'batch_id' => $run->batch_id,
            'provider' => $run->provider,
            'sources' => count($result->sources),
            'answer_citations' => count($result->answerCitations),
            'search_calls' => $result->searchCallCount,
            'search_performed' => $searchPerformed,
        ]);
    }

    /**
     * 无租户上下文时直接落失败（Job 的 failed() / 租户不存在分支使用）。
     * 显式 where tenant_id，绕过 fail-open 的 TenantScope。
     */
    public function markFailedWithoutScope(int $runId, int $tenantId, string $message): void
    {
        try {
            AiVisibilityRun::query()
                ->withoutGlobalScopes()
                ->where('id', $runId)
                ->where('tenant_id', $tenantId)
                ->whereNotIn('status', AiVisibilityRun::TERMINAL_STATUSES)
                ->update([
                    'status' => AiVisibilityRun::STATUS_FAILED,
                    'error_message' => OperationalTextRedactor::redact($message) ?: '队列任务异常终止。',
                ]);
        } catch (Throwable) {
            // 静默——避免循环异常
        }
    }

    // ── 报告生成（单 6 download 复用）────────────────────────────────────

    public function buildMarkdownReport(AiVisibilityRun $run): string
    {
        $lines = [];
        $lines[] = '# AI 可见性监测报告 #'.$run->id;
        $lines[] = '';
        $lines[] = '- 监测问题：'.$run->question;
        $lines[] = '- 执行状态：'.$run->status;
        if ($run->completed_at) {
            $lines[] = '- 完成时间：'.$run->completed_at->copy()->timezone('Asia/Shanghai')->format('Y-m-d H:i:s').'（北京时间，UTC+8）';
        }
        if ($run->engine_label) {
            $lines[] = '- 监测引擎：'.$run->engine_label.($run->protocol_version ? '（'.$run->protocol_version.'）' : '');
        }
        $lines[] = '- 模型：'.$run->model;
        if ($run->search_performed !== null) {
            $lines[] = '- 实际触发联网搜索：'.($run->search_performed ? '是' : '否（未触发联网检索，不计入合格样本）');
        }
        if ($run->question_set_version_id !== null) {
            $lines[] = '- 固定问集版本：#'.$run->question_set_version_id.($run->locale ? '（'.$run->locale.'）' : '');
            $lines[] = '- 采样轮次：第 '.($run->sample_no ?? 1).'/'.($run->planned_samples ?? 1).' 次';
            $lines[] = '- 问题分层：'.($run->is_branded ? '含品牌提示词（branded）' : '非品牌提示词（unbranded）')
                .($run->intent_tier ? ' · '.$run->intent_tier : '');
            if ($run->config_version) {
                $lines[] = '- 配置版本：'.$run->config_version;
            }
        }
        $lines[] = '';

        $queries = $run->searchQueries();
        if ($queries !== []) {
            $lines[] = '## AI 实际搜索的词';
            $lines[] = '';
            foreach ($queries as $query) {
                $lines[] = '- '.$query;
            }
            $lines[] = '';
        }

        $lines[] = '## AI 原始回答';
        $lines[] = '';
        $lines[] = (string) $run->answer_text;
        $lines[] = '';

        $answerCitations = is_array(data_get($run->metadata, 'answer_citations'))
            ? data_get($run->metadata, 'answer_citations')
            : [];
        if ($answerCitations !== []) {
            $lines[] = '## 正文引用（'.count($answerCitations).' 条）';
            $lines[] = '';
            foreach ($answerCitations as $idx => $cit) {
                if (! is_array($cit) || empty($cit['url'])) {
                    continue;
                }
                $lines[] = '- ['.($idx + 1).'] '.(($cit['title'] ?? '') !== '' ? $cit['title'].' — ' : '').$cit['url'];
            }
            $lines[] = '';
        }

        // 历史运行可能保存了重复 annotation；下载时也按 URL 去重。
        $sources = $run->sources()->orderBy('rank')->get()
            ->unique(fn ($source) => trim((string) $source->url))
            ->values();
        if ($sources->isNotEmpty()) {
            $lines[] = '## 检索参考（'.$sources->count().' 条）';
            $lines[] = '';
            if ($answerCitations === [] && preg_match('/\[\d+\]/u', (string) $run->answer_text) !== 1) {
                $lines[] = '> 上游回答未标出正文引用。下列内容是本次联网检索返回的参考结果，不代表正文逐条采用。';
                $lines[] = '';
            }
            foreach ($sources as $source) {
                $lines[] = '### '.$source->citation_key.' '.($source->title ?? $source->domain ?? $source->url);
                $meta = [];
                if ($source->site_name) {
                    $meta[] = '站点：'.$source->site_name;
                }
                if ($source->published_at) {
                    $meta[] = '发布时间：'.$source->published_at->format('Y-m-d');
                }
                if ($meta !== []) {
                    $lines[] = '';
                    $lines[] = implode(' · ', $meta);
                }
                $lines[] = '';
                $lines[] = '原文：'.$source->url;
                if ($source->snippet) {
                    $lines[] = '';
                    $lines[] = '> '.mb_substr($source->snippet, 0, 200);
                }
                $lines[] = '';
            }
        }

        return implode("\n", $lines);
    }

    public function buildHtmlReport(AiVisibilityRun $run): string
    {
        $markdown = $this->buildMarkdownReport($run);

        $body = Str::of($markdown)
            ->markdown([
                'html_input' => 'strip',
                'allow_unsafe_links' => false,
            ]);

        return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">'
            .'<title>AI 可见性监测报告 #'.$run->id.'</title>'
            .'<style>body{font-family:system-ui,-apple-system,"PingFang SC",sans-serif;max-width:860px;margin:40px auto;padding:0 20px;line-height:1.7;color:#1f2937}blockquote{border-left:3px solid #d1d5db;margin:0;padding-left:12px;color:#4b5563}</style>'
            .'</head><body>'.$body.'</body></html>';
    }

    // ── 私有 ─────────────────────────────────────────────────────────────

    /** Record model identity and usage; reuse an already recorded monitoring result. */
    private function recordUsage(AiVisibilityRun $run, AiVisibilityResult $result): array
    {
        $priorLog = ModelCallLog::query()->where('metadata->run_id', $run->id)
            ->where('project_id', $run->project_id)->where('user_id', $run->user_id)
            ->orderByDesc('id')->first();
        if ($priorLog) {
            if ($priorLog->status === 'unknown' && ! $result->pendingReconciliation
                && $priorLog->provider === $result->provider && $priorLog->model === $result->model
                && data_get($priorLog->metadata, 'gateway.request_id') === ($result->gateway['request_id'] ?? null)) {
                $knownUsage = ($result->gateway['usage_available'] ?? true) !== false;
                $priorLog->update([
                    'status' => $result->success ? 'completed' : 'failed',
                    'prompt_tokens' => $knownUsage ? $result->promptTokens : null,
                    'completion_tokens' => $knownUsage ? $result->completionTokens : null,
                    'total_tokens' => $knownUsage ? $result->promptTokens + $result->completionTokens : null,
                    'metadata' => array_merge($priorLog->metadata ?? [], ['gateway' => $result->gateway]),
                ]);
                SkillExecution::query()->whereKey($priorLog->skill_execution_id)
                    ->where('project_id', $run->project_id)->where('user_id', $run->user_id)
                    ->where('status', 'billing_pending')->update([
                        'status' => $result->success ? 'completed' : 'failed',
                        'error_message' => $result->success ? null : $result->errorMessage,
                    ]);
            }

            return ['model_call_log_id' => $priorLog->id];
        }
        $callResult = new AiProviderCallResult(
            success: $result->success,
            provider: $result->provider,
            model: $result->model,
            content: $result->answerText,
            promptTokens: $result->promptTokens,
            completionTokens: $result->completionTokens,
            totalTokens: $result->promptTokens + $result->completionTokens,
            durationSeconds: $result->durationSeconds,
            gateway: $result->gateway ?: ['attribution' => ['feature_id' => 'ai-visibility', 'task_id' => 'visibility:'.$run->id]],
        );
        $log = $this->assistRecorder->record(
            projectId: $run->project_id,
            userId: $run->user_id,
            result: $callResult,
            kind: 'ai-visibility',
            label: 'AI 模型可见性监测',
            category: SkillCategory::GeoMeasurement,
            metadata: [
                'run_id' => $run->id,
                'batch_id' => $run->batch_id,
                'question_index' => $run->question_index,
                'search_call_count' => $result->searchCallCount,
                'search_performed' => $result->isSearchPerformed(),
            ],
        );

        return ['model_call_log_id' => $log?->id];
    }

    /**
     * @param  list<AiVisibilitySourceData>  $sources
     */
    private function persistSources(AiVisibilityRun $run, array $sources): void
    {
        if ($sources === []) {
            return;
        }

        $rows = array_map(
            static fn (AiVisibilitySourceData $source): array => array_merge($source->toRow(), [
                'tenant_id' => $run->tenant_id,
                'run_id' => $run->id,
                'metadata' => $source->metadata === []
                    ? null
                    : json_encode($source->metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]),
            $sources,
        );

        try {
            AiVisibilitySource::query()->where('run_id', $run->id)->delete();
            DB::table('ai_visibility_sources')->insert($rows);
        } catch (Throwable $e) {
            Log::error('AiVisibilityService: failed to persist sources.', [
                'run_id' => $run->id,
                'count' => count($rows),
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function finalizeFailure(AiVisibilityRun $run, string $message): void
    {
        AiVisibilityRun::query()->where('id', $run->id)->update([
            'status' => AiVisibilityRun::STATUS_FAILED,
            'error_message' => OperationalTextRedactor::redact($message) ?: 'AI 上游调用失败。',
            'completed_at' => now(),
        ]);

        Log::warning('AiVisibilityService: run failed.', [
            'run_id' => $run->id,
            'batch_id' => $run->batch_id,
        ]);
    }

    private function persistFailedAttemptUsage(AiVisibilityRun $run, AiVisibilityResult $result, array $health): void
    {
        $this->recordUsage($run, $result);

        $extra = [
            'search_queries' => $result->searchQueries,
            'search_count_estimated' => $result->searchCountEstimated,
            'search_performed' => $result->isSearchPerformed(),
            'protocol_version' => $result->protocolVersion,
            'health' => $health,
            'upstream_status' => $result->finishReason,
            'usage_available' => ($result->gateway['usage_available'] ?? false) === true,
        ];
        if ($result->failureCategory !== null) {
            $extra['failure_category'] = $result->failureCategory;
        }

        AiVisibilityRun::query()->whereKey($run->id)->update([
            'prompt_tokens' => $result->promptTokens,
            'completion_tokens' => $result->completionTokens,
            'cached_tokens' => $result->cachedTokens,
            'search_call_count' => $result->searchCallCount,
            'search_performed' => $result->isSearchPerformed(),
            'protocol_version' => $run->protocol_version ?: $result->protocolVersion,
            'duration_seconds' => $result->durationSeconds,
            'metadata' => array_merge($run->metadata ?? [], $extra),
        ]);
    }
}
