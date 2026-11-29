<?php

namespace App\Services\Knowledge;

use App\Exceptions\IngestionFailure;
use App\Exceptions\KnowledgeDocumentUnavailable;
use App\Jobs\ReindexKnowledgeEmbeddingsJob;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeChunkEmbedding;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeEmbeddingReindexRun;
use App\Models\Tenant;
use App\Models\TenantAiKey;
use App\Models\User;
use App\Services\AI\EmbeddingModelPolicy;
use App\Services\AI\MagpieException;
use App\Services\AI\ModelConfiguration;
use App\Services\AI\ModelConnectionUnavailable;
use App\Services\AI\ResolvedModelConnection;
use App\Services\Billing\AssistUsageRecorder;
use App\Services\Contracts\AiProvider;
use App\Services\DTOs\AiProviderCallResult;
use App\Support\BillingContext;
use App\Support\TenantContext;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class KnowledgeEmbeddingReindexService
{
    private const CONFIRMATION_TTL_SECONDS = 900;

    public function __construct(
        private readonly AiProvider $aiProvider,
        private readonly ModelConfiguration $configuration,
        private readonly KnowledgeLifecycle $lifecycle,
        private readonly ?AssistUsageRecorder $assistRecorder = null,
    ) {}

    public function currentPublicState(int $tenantId): array
    {
        $tenant = Tenant::query()->find($tenantId);
        if (! $tenant) {
            return [
                'active_generation' => 1,
                'active_identity' => null,
                'has_materials' => false,
                'run' => null,
            ];
        }

        $activeIdentity = $this->currentEmbeddingIdentity($tenant);
        $hasMaterials = KnowledgeDocument::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->exists();
        $latestRun = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->latest('id')
            ->first();

        return [
            'active_generation' => max(1, (int) ($tenant->active_embedding_generation ?? 1)),
            'active_identity' => $activeIdentity,
            'has_materials' => $hasMaterials,
            'run' => $latestRun ? $this->publicRun($latestRun) : null,
        ];
    }

    public function knowledgePanelSummary(int $tenantId): ?array
    {
        $tenant = Tenant::query()->find($tenantId);
        if (! $tenant) {
            return null;
        }
        $latestRun = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->latest('id')
            ->first();
        if (! $latestRun) {
            return null;
        }

        return [
            'id' => (int) $latestRun->id,
            'status' => (string) $latestRun->status,
            'from_generation' => (int) $latestRun->from_generation,
            'target_generation' => (int) $latestRun->target_generation,
            'from_provider' => $latestRun->from_provider,
            'from_model' => $latestRun->from_model,
            'target_provider' => (string) $latestRun->target_provider,
            'target_provider_name' => (string) config("ai-providers.{$latestRun->target_provider}.name", $latestRun->target_provider),
            'target_model' => (string) $latestRun->target_model,
            'total_documents' => (int) $latestRun->total_documents,
            'completed_documents' => (int) $latestRun->completed_documents,
            'total_chunks' => (int) $latestRun->total_chunks,
            'completed_chunks' => (int) $latestRun->completed_chunks,
            'total_batches' => (int) $latestRun->total_batches,
            'completed_batches' => (int) $latestRun->completed_batches,
            'error_message' => $latestRun->error_message,
            'updated_at' => $latestRun->updated_at?->toIso8601String(),
        ];
    }

    public function publicRun(KnowledgeEmbeddingReindexRun $run): array
    {
        $tenantId = (int) $run->tenant_id;
        $liveLocked = in_array($run->status, [
            KnowledgeEmbeddingReindexRun::STATUS_PENDING,
            KnowledgeEmbeddingReindexRun::STATUS_RUNNING,
        ], true) && $this->lifecycle->isReindexLocked($tenantId);

        $canRetry = $run->status === KnowledgeEmbeddingReindexRun::STATUS_FAILED
            || (in_array($run->status, [
                KnowledgeEmbeddingReindexRun::STATUS_PENDING,
                KnowledgeEmbeddingReindexRun::STATUS_RUNNING,
            ], true) && ! $liveLocked);

        $canCancel = in_array($run->status, KnowledgeEmbeddingReindexRun::UNFINISHED_STATUSES, true);

        return [
            'id' => (int) $run->id,
            'status' => (string) $run->status,
            'from_generation' => (int) $run->from_generation,
            'target_generation' => (int) $run->target_generation,
            'from_provider' => $run->from_provider,
            'from_model' => $run->from_model,
            'target_provider' => (string) $run->target_provider,
            'target_provider_name' => (string) config("ai-providers.{$run->target_provider}.name", $run->target_provider),
            'target_model' => (string) $run->target_model,
            'target_base_url' => (string) $run->target_base_url,
            'target_label' => $run->target_label,
            'target_key_preview' => $run->keyPreview(),
            'batch_size' => (int) $run->batch_size,
            'total_documents' => (int) $run->total_documents,
            'completed_documents' => (int) $run->completed_documents,
            'total_chunks' => (int) $run->total_chunks,
            'completed_chunks' => (int) $run->completed_chunks,
            'total_batches' => (int) $run->total_batches,
            'completed_batches' => (int) $run->completed_batches,
            'error_message' => $run->error_message,
            'can_retry' => $canRetry,
            'can_cancel' => $canCancel,
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'updated_at' => $run->updated_at?->toIso8601String(),
        ];
    }

    public function preview(Tenant $tenant, User $actor, array $input): array
    {
        $this->assertScope($tenant, $actor);
        $tenantId = (int) $tenant->id;
        $target = $this->configuration->validateEmbeddingTarget($tenantId, $input);

        $freshTenant = Tenant::query()->findOrFail($tenantId);
        $currentIdentity = $this->currentEmbeddingIdentity($freshTenant);
        $targetIdentity = EmbeddingModelPolicy::identity($target['provider'], $target['model']);

        if (EmbeddingModelPolicy::sameIdentity($currentIdentity, $targetIdentity)) {
            throw ValidationException::withMessages([
                'model' => '目标向量模型与当前生效模型相同，无需重建索引；如需轮换 API Key 或地址可直接点击「保存配置」。',
            ]);
        }

        $this->assertReadyForNewTransition($tenantId);
        $scopeSummary = $this->collectWorkspaceReindexScope($tenantId, $target['provider']);

        $activeGeneration = max(1, (int) ($freshTenant->active_embedding_generation ?? 1));
        $purgeEpoch = (int) ($freshTenant->knowledge_purge_epoch ?? 0);
        $expiresAt = now()->getTimestamp() + self::CONFIRMATION_TTL_SECONDS;
        $confirmationToken = $this->issueConfirmationToken(
            $tenantId,
            (int) $actor->id,
            $target['fingerprint'],
            $scopeSummary['documents_count'],
            $scopeSummary['chunks_count'],
            $scopeSummary['estimated_batches'],
            $purgeEpoch,
            $activeGeneration,
            $expiresAt,
        );

        $secret = (string) $target['api_key'];
        $keyPreview = strlen($secret) > 8 ? substr($secret, 0, 4).'••••'.substr($secret, -4) : '••••';

        return [
            'workspace' => [
                'id' => $tenantId,
                'subdomain' => (string) $freshTenant->subdomain,
                'name' => (string) $freshTenant->name,
            ],
            'current_model' => [
                'generation' => $activeGeneration,
                'provider' => $currentIdentity['provider'] ?? null,
                'provider_name' => isset($currentIdentity['provider'])
                    ? (string) config("ai-providers.{$currentIdentity['provider']}.name", $currentIdentity['provider'])
                    : null,
                'model' => $currentIdentity['model'] ?? '未配置',
            ],
            'target_model' => [
                'provider' => (string) $target['provider'],
                'provider_name' => (string) config("ai-providers.{$target['provider']}.name", $target['provider']),
                'model' => (string) $target['model'],
                'base_url' => (string) $target['base_url'],
                'label' => $target['label'] ?? null,
                'key_preview' => $keyPreview,
            ],
            'counts' => [
                'projects_count' => $scopeSummary['projects_count'],
                'knowledge_bases_count' => $scopeSummary['knowledge_bases_count'],
                'documents_count' => $scopeSummary['documents_count'],
                'active_documents_count' => $scopeSummary['active_documents_count'],
                'archived_documents_count' => $scopeSummary['archived_documents_count'],
                'failed_documents_skipped_count' => $scopeSummary['failed_documents_skipped_count'],
                'chunks_count' => $scopeSummary['chunks_count'],
                'batch_size' => $scopeSummary['batch_size'],
                'estimated_batches' => $scopeSummary['estimated_batches'],
                'estimated_tokens' => $scopeSummary['estimated_tokens'],
            ],
            'confirmation_token' => $confirmationToken,
            'expires_at' => $expiresAt,
        ];
    }

    public function start(Tenant $tenant, User $actor, array $input): KnowledgeEmbeddingReindexRun
    {
        $this->assertScope($tenant, $actor);
        $tenantId = (int) $tenant->id;

        if (! filter_var($input['confirmed'] ?? false, FILTER_VALIDATE_BOOL)) {
            throw ValidationException::withMessages([
                'confirmed' => '请先核对受影响材料与预估批次，并确认启动向量索引重建。',
            ]);
        }
        $rawToken = trim((string) ($input['confirmation_token'] ?? ''));
        if ($rawToken === '') {
            throw ValidationException::withMessages([
                'confirmation_token' => '缺少重建确认凭证，请先预览受影响材料后再确认执行。',
            ]);
        }

        $target = $this->configuration->validateEmbeddingTarget($tenantId, $input);

        $run = $this->lifecycle->workspaceShared($tenantId, function () use ($tenantId, $actor, $target, $rawToken): KnowledgeEmbeddingReindexRun {
            return DB::transaction(function () use ($tenantId, $actor, $target, $rawToken): KnowledgeEmbeddingReindexRun {
                if (DB::connection()->getDriverName() === 'sqlite') {
                    DB::table('tenants')->where('id', $tenantId)
                        ->update(['updated_at' => DB::raw('updated_at')]);
                }
                $lockedTenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
                $currentIdentity = $this->currentEmbeddingIdentity($lockedTenant);
                $targetIdentity = EmbeddingModelPolicy::identity($target['provider'], $target['model']);

                if (EmbeddingModelPolicy::sameIdentity($currentIdentity, $targetIdentity)) {
                    throw ValidationException::withMessages([
                        'model' => '目标向量模型与当前生效模型相同，无需重建索引。',
                    ]);
                }

                $this->assertReadyForNewTransition($tenantId);
                $scopeSummary = $this->collectWorkspaceReindexScope($tenantId, $target['provider']);

                $activeGeneration = max(1, (int) ($lockedTenant->active_embedding_generation ?? 1));
                $purgeEpoch = (int) ($lockedTenant->knowledge_purge_epoch ?? 0);

                $this->verifyConfirmationToken(
                    $tenantId,
                    (int) $actor->id,
                    $target['fingerprint'],
                    $scopeSummary['documents_count'],
                    $scopeSummary['chunks_count'],
                    $scopeSummary['estimated_batches'],
                    $purgeEpoch,
                    $activeGeneration,
                    $rawToken,
                );

                $targetGeneration = max(
                    $activeGeneration + 1,
                    (int) ($lockedTenant->next_embedding_generation ?? ($activeGeneration + 1)),
                );
                $lockedTenant->update(['next_embedding_generation' => $targetGeneration + 1]);

                return KnowledgeEmbeddingReindexRun::create([
                    'tenant_id' => $tenantId,
                    'triggered_by' => (int) $actor->id,
                    'status' => KnowledgeEmbeddingReindexRun::STATUS_PENDING,
                    'from_generation' => $activeGeneration,
                    'target_generation' => $targetGeneration,
                    'purge_epoch' => $purgeEpoch,
                    'from_provider' => $currentIdentity['provider'] ?? null,
                    'from_model' => $currentIdentity['model'] ?? null,
                    'target_provider' => $target['provider'],
                    'target_model' => $target['model'],
                    'target_base_url' => $target['base_url'],
                    'target_label' => $target['label'] ?? null,
                    'target_json_mode' => (bool) ($target['json_mode'] ?? false),
                    'encrypted_api_key' => $target['api_key'],
                    'credential_fingerprint' => $target['fingerprint'],
                    'embedding_verification' => $target['fingerprint'],
                    'batch_size' => $scopeSummary['batch_size'],
                    'total_documents' => $scopeSummary['documents_count'],
                    'completed_documents' => 0,
                    'total_chunks' => $scopeSummary['chunks_count'],
                    'completed_chunks' => 0,
                    'total_batches' => $scopeSummary['estimated_batches'],
                    'completed_batches' => 0,
                    'document_ids' => $scopeSummary['document_ids'],
                    'batch_states' => [],
                ]);
            }, attempts: 3);
        });

        if ((int) $run->total_batches === 0) {
            return $this->processRun($run);
        }

        ReindexKnowledgeEmbeddingsJob::dispatch($tenantId, (int) $run->id, (int) $run->purge_epoch);

        return $run->fresh();
    }

    public function retry(Tenant $tenant, User $actor, KnowledgeEmbeddingReindexRun $run): KnowledgeEmbeddingReindexRun
    {
        $this->assertScope($tenant, $actor);
        $tenantId = (int) $tenant->id;
        abort_unless((int) $run->tenant_id === $tenantId, 404);

        $freshTenant = Tenant::query()->findOrFail($tenantId);
        if ((int) ($freshTenant->knowledge_purge_epoch ?? 0) !== (int) $run->purge_epoch) {
            $this->abortRunForEpochChange($run);
            throw new ConflictHttpException('当前工作区知识材料已清空，原重建任务已终止。');
        }

        $current = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->findOrFail($run->id);

        if ($current->status === KnowledgeEmbeddingReindexRun::STATUS_PAUSED_UNKNOWN) {
            throw new ConflictHttpException('当前存在结果未知的向量化批次，系统不会重发未知请求以避免重复扣费。请先核对供应商账单，确认后可取消本次重建并重新发起。');
        }

        if ($current->status === KnowledgeEmbeddingReindexRun::STATUS_COMPLETED) {
            throw new ConflictHttpException('该向量索引重建任务已完成切换，无需重试。');
        }

        if ($current->status === KnowledgeEmbeddingReindexRun::STATUS_CANCELLED) {
            throw new ConflictHttpException('该向量索引重建任务已取消，请重新预览并启动重建。');
        }

        if ($this->lifecycle->isReindexLocked($tenantId)) {
            throw new ConflictHttpException('向量索引重建正在后台执行中，请勿重复启动。');
        }

        $ambiguousFound = false;
        $updated = DB::transaction(function () use ($tenantId, $current, &$ambiguousFound): KnowledgeEmbeddingReindexRun {
            $locked = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereKey($current->id)
                ->lockForUpdate()
                ->firstOrFail();

            $states = is_array($locked->batch_states) ? $locked->batch_states : [];
            $cleaned = [];

            foreach ($states as $batchKey => $entry) {
                $status = $entry['status'] ?? null;
                if ($status === 'unknown') {
                    $ambiguousFound = true;
                    $cleaned[$batchKey] = $entry;
                    continue;
                }
                if ($status === 'prepared') {
                    $docId = (int) ($entry['document_id'] ?? 0);
                    $doc = $docId > 0
                        ? KnowledgeDocument::withoutGlobalScopes()->where('tenant_id', $tenantId)->find($docId)
                        : null;
                    $hasLocalReceipt = DB::connection()->getDriverName() === 'sqlite'
                        && $doc !== null
                        && (new PendingEmbeddingResponse($doc, 'reindex-'.$batchKey))->read() !== null;
                    if (! $hasLocalReceipt) {
                        $ambiguousFound = true;
                        $entry['status'] = 'unknown';
                    }
                    $cleaned[$batchKey] = $entry;
                    continue;
                }
                if ($status === 'failed') {
                    // Deterministic failure: clear failed marker so retry only re-runs failed/remaining batches.
                    continue;
                }
                $cleaned[$batchKey] = $entry;
            }

            if ($ambiguousFound) {
                $locked->update([
                    'status' => KnowledgeEmbeddingReindexRun::STATUS_PAUSED_UNKNOWN,
                    'batch_states' => $cleaned,
                    'error_message' => '检测到调用结果未知的向量化批次，已暂停重建以避免重复扣费。请先核对供应商账单后取消或重新发起。',
                ]);

                return $locked->fresh();
            }

            $locked->update([
                'status' => KnowledgeEmbeddingReindexRun::STATUS_PENDING,
                'batch_states' => $cleaned,
                'error_message' => null,
                'finished_at' => null,
            ]);

            return $locked->fresh();
        }, attempts: 3);

        if ($ambiguousFound) {
            throw new ConflictHttpException($updated->error_message ?: '检测到调用结果未知的向量化批次，已暂停重建以避免重复扣费。');
        }

        ReindexKnowledgeEmbeddingsJob::dispatch($tenantId, (int) $updated->id, (int) $updated->purge_epoch);

        return $updated->fresh();
    }

    public function cancel(Tenant $tenant, User $actor, KnowledgeEmbeddingReindexRun $run): KnowledgeEmbeddingReindexRun
    {
        $this->assertScope($tenant, $actor);
        $tenantId = (int) $tenant->id;
        abort_unless((int) $run->tenant_id === $tenantId, 404);

        return DB::transaction(function () use ($tenantId, $run): KnowledgeEmbeddingReindexRun {
            $locked = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereKey($run->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === KnowledgeEmbeddingReindexRun::STATUS_COMPLETED) {
                throw new ConflictHttpException('向量索引重建已完成并切换，无法取消。');
            }

            if ($locked->status === KnowledgeEmbeddingReindexRun::STATUS_CANCELLED) {
                return $locked;
            }

            $this->cleanupRunShadowData($locked);
            $locked->update([
                'status' => KnowledgeEmbeddingReindexRun::STATUS_CANCELLED,
                'encrypted_api_key' => null,
                'finished_at' => now(),
                'error_message' => '已取消向量索引重建，当前继续使用原向量模型与原代际向量。',
            ]);

            return $locked->fresh();
        }, attempts: 3);
    }

    public function processRun(
        KnowledgeEmbeddingReindexRun $run,
        ?int $maxBatches = null,
        ?int $maxSeconds = null,
    ): KnowledgeEmbeddingReindexRun {
        $tenantId = (int) $run->tenant_id;
        if (TenantContext::has() && TenantContext::id() !== $tenantId) {
            throw new KnowledgeDocumentUnavailable('重建任务所属工作区不匹配。');
        }

        try {
            return $this->lifecycle->reindex($tenantId, fn (): KnowledgeEmbeddingReindexRun => BillingContext::scoped(
                $run->triggered_by !== null ? (int) $run->triggered_by : null,
                'knowledge:reindex',
                fn (): KnowledgeEmbeddingReindexRun => $this->processLockedRun($run, $maxBatches, $maxSeconds),
            ));
        } catch (KnowledgeDocumentUnavailable) {
            return $run->fresh() ?? $run;
        }
    }

    public function abortStaleEpochRun(KnowledgeEmbeddingReindexRun $run): void
    {
        $this->abortRunForEpochChange($run);
    }

    private function processLockedRun(
        KnowledgeEmbeddingReindexRun $run,
        ?int $maxBatches,
        ?int $maxSeconds,
    ): KnowledgeEmbeddingReindexRun {
        $tenantId = (int) $run->tenant_id;
        $startedWall = microtime(true);

        $current = $this->prepareRunForExecution($run);
        if ($current === null) {
            return $run->fresh() ?? $run;
        }

        $documentIds = array_values(array_map('intval', $current->document_ids ?? []));
        if ($documentIds === [] || (int) $current->total_batches === 0) {
            return $this->cutover($current);
        }

        $processedInThisCall = 0;
        $batchSize = max(1, (int) $current->batch_size);

        foreach ($documentIds as $documentId) {
            if (! $this->isRunStillExecutable($current)) {
                return $current->fresh() ?? $current;
            }

            $chunks = KnowledgeChunk::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('document_id', $documentId)
                ->orderBy('chunk_index')
                ->orderBy('id')
                ->get(['id', 'document_id', 'chunk_index', 'content', 'token_count']);

            if ($chunks->isEmpty()) {
                return $this->failRun($current, '待重建材料缺少有效切片记录，已保留原向量模型与原索引。');
            }

            $chunkBatches = $chunks->chunk($batchSize)->values();
            foreach ($chunkBatches as $batchIndex => $chunkBatch) {
                if ($maxSeconds !== null && $processedInThisCall > 0 && (microtime(true) - $startedWall) >= $maxSeconds) {
                    ReindexKnowledgeEmbeddingsJob::dispatch($tenantId, (int) $current->id, (int) $current->purge_epoch);

                    return $current->fresh();
                }

                if (! $this->isRunStillExecutable($current)) {
                    return $current->fresh() ?? $current;
                }

                $outcome = $this->lifecycle->documents(
                    $tenantId,
                    [$documentId],
                    fn (): array => $this->executeSingleBatch($current, $documentId, $batchIndex, $chunkBatch->values()),
                );

                $current = $current->fresh();
                if (! $current || $outcome['action'] === 'aborted') {
                    return $current ?? $run;
                }
                if ($outcome['action'] === 'stopped') {
                    return $current;
                }
                if ($outcome['called_or_committed']) {
                    $processedInThisCall++;
                    if ($maxBatches !== null && $processedInThisCall >= $maxBatches) {
                        $this->refreshProgressCounters($current);
                        $refreshed = $current->fresh();
                        // If that happened to be the final batch only cut over when all batches are done and caller didn't cap before remaining batches.
                        if ((int) $refreshed->completed_batches >= (int) $refreshed->total_batches) {
                            return $this->cutover($refreshed);
                        }

                        return $refreshed;
                    }
                }
            }

            $this->refreshProgressCounters($current);
        }

        $current = $current->fresh();
        if (! $current || ! $this->isRunStillExecutable($current)) {
            return $current ?? $run;
        }

        return $this->cutover($current);
    }

    /**
     * @param  Collection<int, KnowledgeChunk>  $chunkBatch
     * @return array{action:'continue'|'stopped'|'aborted',called_or_committed:bool}
     */
    private function executeSingleBatch(
        KnowledgeEmbeddingReindexRun $run,
        int $documentId,
        int $batchIndex,
        Collection $chunkBatch,
    ): array {
        $tenantId = (int) $run->tenant_id;
        $document = KnowledgeDocument::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->find($documentId);

        if (! $document || (int) $document->purge_epoch !== (int) $run->purge_epoch) {
            $this->abortRunForEpochChange($run);

            return ['action' => 'aborted', 'called_or_committed' => false];
        }
        if ($document->status !== 'ready') {
            $this->failRun($run, '重建期间检测到材料状态变更，已停止切换并保留原模型。');

            return ['action' => 'stopped', 'called_or_committed' => false];
        }

        $batchKey = $this->batchKey((int) $run->target_generation, $documentId, $batchIndex, $chunkBatch);
        $journal = DB::connection()->getDriverName() === 'sqlite'
            ? new PendingEmbeddingResponse($document, 'reindex-'.$batchKey)
            : null;
        $received = $journal?->read();
        $chunkIds = $chunkBatch->pluck('id')->map(fn ($id) => (int) $id)->all();

        $phaseA = DB::transaction(function () use ($run, $tenantId, $documentId, $batchIndex, $batchKey, $chunkIds, $received): array {
            $tenant = Tenant::query()->whereKey($tenantId)->first(['id', 'knowledge_purge_epoch', 'active_embedding_generation']);
            if (! $tenant || (int) $tenant->knowledge_purge_epoch !== (int) $run->purge_epoch) {
                return ['mode' => 'epoch_changed'];
            }
            if ((int) ($tenant->active_embedding_generation ?? 1) !== (int) $run->from_generation) {
                return ['mode' => 'generation_changed'];
            }

            $locked = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereKey($run->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== KnowledgeEmbeddingReindexRun::STATUS_RUNNING) {
                return ['mode' => 'not_running'];
            }

            $states = is_array($locked->batch_states) ? $locked->batch_states : [];
            $prior = $states[$batchKey] ?? null;

            if ($prior !== null) {
                $priorStatus = $prior['status'] ?? null;
                if ($priorStatus === 'completed') {
                    $storedCount = KnowledgeChunkEmbedding::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->where('generation', $locked->target_generation)
                        ->whereIn('chunk_id', $chunkIds)
                        ->count();
                    if ($storedCount === count($chunkIds)) {
                        return ['mode' => 'already_completed'];
                    }
                    // Missing shadow vector rows for a supposedly completed batch: fail closed without re-billing.
                    $locked->update([
                        'status' => KnowledgeEmbeddingReindexRun::STATUS_FAILED,
                        'error_message' => '过渡代际已保存的向量数量不一致，已停止切换并保留原模型。',
                    ]);

                    return ['mode' => 'stopped'];
                }
                if ($priorStatus === 'usage_pending') {
                    return ['mode' => 'usage_pending'];
                }
                if ($priorStatus === 'prepared' && $received !== null) {
                    return ['mode' => 'replay_local_receipt'];
                }

                // Either unknown or prepared without a local receipt: never auto-resend!
                $prior['status'] = 'unknown';
                $states[$batchKey] = $prior;
                $locked->update([
                    'status' => KnowledgeEmbeddingReindexRun::STATUS_PAUSED_UNKNOWN,
                    'batch_states' => $states,
                    'error_message' => '模型调用结果未知，已保留回执并暂停重建，未自动重发以避免重复扣费。请核对供应商账单后取消或重新发起。',
                ]);

                return ['mode' => 'stopped'];
            }

            if ($received !== null) {
                $locked->update([
                    'status' => KnowledgeEmbeddingReindexRun::STATUS_FAILED,
                    'error_message' => '已保存的本地向量回执缺少对应重建批次记录，请核对实例状态。',
                ]);

                return ['mode' => 'stopped'];
            }

            $states[$batchKey] = [
                'status' => 'prepared',
                'document_id' => $documentId,
                'batch_index' => $batchIndex,
                'chunk_ids' => $chunkIds,
                'count' => count($chunkIds),
            ];
            $locked->update(['batch_states' => $states]);

            return ['mode' => 'send'];
        }, attempts: 3);

        if ($phaseA['mode'] === 'epoch_changed') {
            $this->abortRunForEpochChange($run);

            return ['action' => 'aborted', 'called_or_committed' => false];
        }
        if ($phaseA['mode'] === 'generation_changed' || $phaseA['mode'] === 'not_running') {
            return ['action' => 'aborted', 'called_or_committed' => false];
        }
        if ($phaseA['mode'] === 'stopped') {
            return ['action' => 'stopped', 'called_or_committed' => false];
        }
        if ($phaseA['mode'] === 'already_completed') {
            return ['action' => 'continue', 'called_or_committed' => false];
        }

        if ($phaseA['mode'] === 'send' || $phaseA['mode'] === 'replay_local_receipt') {
            if (! $this->isRunStillExecutable($run)) {
                return ['action' => 'aborted', 'called_or_committed' => false];
            }

            if ($received !== null) {
                $result = $received;
            } else {
                $targetConnection = $this->buildTargetConnection($run);
                $texts = $chunkBatch->pluck('content')->map(fn ($t) => (string) $t)->all();
                try {
                    $result = $this->aiProvider->embedBatch($texts, 'embedding', [
                        'feature_id' => 'knowledge-reindex',
                        'task_id' => "reindex:{$run->id}:doc:{$documentId}",
                        'step_id' => (string) $batchIndex,
                        'target_provider' => (string) $run->target_provider,
                        'target_model' => (string) $run->target_model,
                        'target_generation' => (int) $run->target_generation,
                        '_target_connection' => $targetConnection,
                    ]);
                } catch (KnowledgeDocumentUnavailable) {
                    return ['action' => 'aborted', 'called_or_committed' => false];
                } catch (ModelConnectionUnavailable|MagpieException|\InvalidArgumentException $e) {
                    $result = [
                        'embeddings' => [],
                        'error' => $e->getMessage(),
                        'attempt_sent' => false,
                        'gateway' => ['status' => 'failed', 'request_sent' => false, 'pre_send_rejection' => true],
                    ];
                } catch (IngestionFailure $e) {
                    $isUnknown = str_contains($e->getMessage(), '结果未知');
                    $result = [
                        'embeddings' => [],
                        'error' => $e->getMessage(),
                        'attempt_sent' => $isUnknown,
                        'gateway' => ['status' => $isUnknown ? 'unknown' : 'failed', 'request_sent' => $isUnknown],
                    ];
                } catch (\Throwable) {
                    $result = [
                        'embeddings' => [],
                        'error' => '结果未知，可手动核对供应商账单后处理',
                        'attempt_sent' => true,
                        'gateway' => ['status' => 'unknown', 'request_sent' => true],
                    ];
                }
            }

            if (! $this->isRunStillExecutable($run)) {
                $journal?->forget();

                return ['action' => 'aborted', 'called_or_committed' => false];
            }

            try {
                $savedState = $this->commitBatchResult($run, $document, $batchKey, $batchIndex, $chunkBatch, $result);
            } catch (\PDOException $e) {
                if (! $journal || ! app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($e)) {
                    throw $e;
                }
                if ($this->isRunStillExecutable($run)) {
                    $journal->save($result);
                    $this->failRun($run, '数据库正忙，模型回执已保存在本地；点击「重试未完成批次」可继续处理且不会重复扣费。');
                }

                return ['action' => 'stopped', 'called_or_committed' => false];
            }

            if ($received !== null) {
                $journal?->forget();
            }

            if ($savedState['status'] === 'aborted') {
                return ['action' => 'aborted', 'called_or_committed' => false];
            }
            if ($savedState['status'] === 'usage_pending') {
                $savedState = $this->recordBatchUsage($run, $document, $batchKey, $batchIndex);
            }
            if ($savedState['status'] === 'unknown' || $savedState['status'] === 'failed') {
                return ['action' => 'stopped', 'called_or_committed' => false];
            }

            return ['action' => 'continue', 'called_or_committed' => true];
        }

        if ($phaseA['mode'] === 'usage_pending') {
            $savedState = $this->recordBatchUsage($run, $document, $batchKey, $batchIndex);
            if ($savedState['status'] !== 'completed') {
                return ['action' => 'stopped', 'called_or_committed' => false];
            }

            return ['action' => 'continue', 'called_or_committed' => true];
        }

        return ['action' => 'continue', 'called_or_committed' => false];
    }

    /**
     * @param  Collection<int, KnowledgeChunk>  $chunkBatch
     * @return array<string, mixed>
     */
    private function commitBatchResult(
        KnowledgeEmbeddingReindexRun $run,
        KnowledgeDocument $document,
        string $batchKey,
        int $batchIndex,
        Collection $chunkBatch,
        array $result,
    ): array {
        $tenantId = (int) $run->tenant_id;
        $embeddings = $result['embeddings'] ?? [];
        $gateway = is_array($result['gateway'] ?? null) ? $result['gateway'] : [];
        $gatewayStatus = (string) ($gateway['status'] ?? '');
        $rawError = (string) ($result['error'] ?? '');

        $outcome = 'completed';
        $error = null;

        if ($embeddings === []) {
            if ($gatewayStatus === 'unknown' || str_contains($rawError, '结果未知')) {
                $outcome = 'unknown';
                $error = '模型调用结果未知，已保留回执并暂停重建，未自动重发以避免重复扣费。请核对供应商账单后取消或重新发起。';
            } else {
                $outcome = 'failed';
                $error = sprintf(
                    '向量索引重建失败（文档 #%d 第 %d 批）：%s',
                    $document->id,
                    $batchIndex + 1,
                    $rawError !== '' ? $rawError : '模型未返回有效向量',
                );
            }
        } elseif (! is_array($embeddings)
            || ! array_is_list($embeddings)
            || count($embeddings) !== $chunkBatch->count()
            || ! array_all($embeddings, EmbeddingModelPolicy::validVector(...))) {
            $outcome = 'failed';
            $error = '目标模型返回的向量不是有效的 1024 维非零向量，已拒绝写入并保留原向量索引。';
        }

        $actorId = (int) ($run->triggered_by ?: $document->uploaded_by ?: 0);
        $needsUsage = $this->assistRecorder !== null
            && $document->project_id
            && $actorId > 0
            && $outcome !== 'unknown'
            && isset($result['provider'], $result['model']);

        return DB::transaction(function () use (
            $run,
            $tenantId,
            $document,
            $batchKey,
            $batchIndex,
            $chunkBatch,
            $embeddings,
            $gateway,
            $result,
            $outcome,
            $error,
            $needsUsage,
            $actorId
        ): array {
            $tenant = Tenant::query()->whereKey($tenantId)->first(['id', 'knowledge_purge_epoch', 'active_embedding_generation']);
            if (! $tenant || (int) $tenant->knowledge_purge_epoch !== (int) $run->purge_epoch) {
                $this->cancelRunInTransaction($run->id, $tenantId, '工作区知识材料已清空，向量索引重建已终止。');

                return ['status' => 'aborted'];
            }

            $locked = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereKey($run->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== KnowledgeEmbeddingReindexRun::STATUS_RUNNING) {
                return ['status' => 'aborted'];
            }

            $states = is_array($locked->batch_states) ? $locked->batch_states : [];
            $prior = $states[$batchKey] ?? [];
            if (in_array($prior['status'] ?? null, ['completed', 'usage_pending', 'failed', 'unknown'], true)) {
                return $prior;
            }

            $entry = [
                'status' => $needsUsage ? 'usage_pending' : $outcome,
                'final_outcome' => $outcome,
                'document_id' => (int) $document->id,
                'batch_index' => $batchIndex,
                'chunk_ids' => $chunkBatch->pluck('id')->map(fn ($id) => (int) $id)->all(),
                'count' => $chunkBatch->count(),
            ];
            if ($error !== null) {
                $entry['error'] = $error;
            }
            if ($gateway !== []) {
                $entry['gateway'] = $gateway;
            }
            if ($needsUsage) {
                $entry['usage'] = [
                    'actor_id' => $actorId,
                    'success' => $outcome === 'completed',
                    'provider' => (string) $result['provider'],
                    'model' => (string) $result['model'],
                    'gateway' => $gateway,
                ];
            }

            if ($outcome === 'completed') {
                foreach ($chunkBatch->values() as $idx => $chunk) {
                    KnowledgeChunkEmbedding::upsertVector(
                        $tenantId,
                        (int) $document->id,
                        (int) $chunk->id,
                        (int) $locked->target_generation,
                        (string) $locked->target_provider,
                        (string) $locked->target_model,
                        $embeddings[$idx],
                    );
                }
            }

            $states[$batchKey] = $entry;
            $updates = ['batch_states' => $states];
            if ($outcome === 'unknown') {
                $updates['status'] = KnowledgeEmbeddingReindexRun::STATUS_PAUSED_UNKNOWN;
                $updates['error_message'] = $error;
            } elseif ($outcome === 'failed' && ! $needsUsage) {
                $updates['status'] = KnowledgeEmbeddingReindexRun::STATUS_FAILED;
                $updates['error_message'] = $error;
            }

            $locked->update($updates);
            $this->refreshProgressCounters($locked);

            return $entry;
        }, attempts: 3);
    }

    /** @return array<string, mixed> */
    private function recordBatchUsage(
        KnowledgeEmbeddingReindexRun $run,
        KnowledgeDocument $document,
        string $batchKey,
        int $batchIndex,
    ): array {
        $tenantId = (int) $run->tenant_id;

        return DB::transaction(function () use ($run, $tenantId, $document, $batchKey, $batchIndex): array {
            $locked = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereKey($run->id)
                ->lockForUpdate()
                ->firstOrFail();

            $states = is_array($locked->batch_states) ? $locked->batch_states : [];
            $entry = $states[$batchKey] ?? null;
            if (! is_array($entry) || ($entry['status'] ?? null) !== 'usage_pending') {
                return is_array($entry) ? $entry : ['status' => 'aborted'];
            }

            $usagePayload = $entry['usage'] ?? [];
            $gateway = is_array($usagePayload['gateway'] ?? null) ? $usagePayload['gateway'] : [];
            $usage = is_array($gateway['usage'] ?? null) ? $gateway['usage'] : [];

            $log = $this->assistRecorder?->record(
                $document->project_id,
                (int) ($usagePayload['actor_id'] ?? $locked->triggered_by ?? $document->uploaded_by),
                new AiProviderCallResult(
                    success: (bool) ($usagePayload['success'] ?? false),
                    provider: (string) ($usagePayload['provider'] ?? $locked->target_provider),
                    model: (string) ($usagePayload['model'] ?? $locked->target_model),
                    promptTokens: (int) ($usage['prompt_tokens'] ?? 0),
                    completionTokens: (int) ($usage['completion_tokens'] ?? 0),
                    totalTokens: (int) ($usage['total_tokens'] ?? 0),
                    gateway: $gateway,
                ),
                'ai-assist-kb-embedding',
                '知识库向量重建',
                metadata: [
                    'reindex_run_id' => (int) $locked->id,
                    'target_generation' => (int) $locked->target_generation,
                    'document_id' => (int) $document->id,
                    'batch' => $batchIndex,
                ],
            );

            if (! $log) {
                $locked->update([
                    'status' => KnowledgeEmbeddingReindexRun::STATUS_FAILED,
                    'error_message' => '已保存过渡代际向量与回执，用量暂未入账；点击「重试未完成批次」可继续入账而不会重复调用模型。',
                ]);

                return ['status' => 'failed'];
            }

            unset($entry['usage']);
            $finalOutcome = (string) ($entry['final_outcome'] ?? (isset($entry['error']) ? 'failed' : 'completed'));
            $entry['status'] = $finalOutcome;
            $states[$batchKey] = $entry;

            $updates = ['batch_states' => $states];
            if ($finalOutcome === 'failed') {
                $updates['status'] = KnowledgeEmbeddingReindexRun::STATUS_FAILED;
                $updates['error_message'] = $entry['error'] ?? '向量索引重建失败。';
            }
            $locked->update($updates);
            $this->refreshProgressCounters($locked);

            return $entry;
        }, attempts: 3);
    }

    private function cutover(KnowledgeEmbeddingReindexRun $run): KnowledgeEmbeddingReindexRun
    {
        $tenantId = (int) $run->tenant_id;

        return $this->lifecycle->workspaceExclusive($tenantId, function () use ($tenantId, $run): KnowledgeEmbeddingReindexRun {
            return DB::transaction(function () use ($tenantId, $run): KnowledgeEmbeddingReindexRun {
                if (DB::connection()->getDriverName() === 'sqlite') {
                    DB::table('tenants')->where('id', $tenantId)
                        ->update(['updated_at' => DB::raw('updated_at')]);
                }

                $lockedTenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
                $lockedRun = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereKey($run->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ((int) ($lockedTenant->knowledge_purge_epoch ?? 0) !== (int) $lockedRun->purge_epoch) {
                    $this->cleanupRunShadowData($lockedRun);
                    $lockedRun->update([
                        'status' => KnowledgeEmbeddingReindexRun::STATUS_CANCELLED,
                        'encrypted_api_key' => null,
                        'finished_at' => now(),
                        'error_message' => '工作区知识材料已清空，向量索引重建已终止。',
                    ]);

                    return $lockedRun->fresh();
                }

                if ($lockedRun->status !== KnowledgeEmbeddingReindexRun::STATUS_RUNNING) {
                    return $lockedRun;
                }

                if ((int) ($lockedTenant->active_embedding_generation ?? 1) !== (int) $lockedRun->from_generation) {
                    $this->cleanupRunShadowData($lockedRun);
                    $lockedRun->update([
                        'status' => KnowledgeEmbeddingReindexRun::STATUS_FAILED,
                        'encrypted_api_key' => null,
                        'finished_at' => now(),
                        'error_message' => '工作区活跃向量代际已变更，本次重建未执行切换。',
                    ]);

                    return $lockedRun->fresh();
                }

                $inFlightExists = KnowledgeDocument::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('status', ['pending', 'processing', 'deleting'])
                    ->exists();
                if ($inFlightExists) {
                    $lockedRun->update([
                        'status' => KnowledgeEmbeddingReindexRun::STATUS_FAILED,
                        'error_message' => '切换前检测到进行中的入库或删除操作，已保留原向量模型与原代际。',
                    ]);

                    return $lockedRun->fresh();
                }

                $readyDocs = KnowledgeDocument::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('status', 'ready')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $readyIds = $readyDocs->pluck('id')->map(fn ($id) => (int) $id)->all();
                $expectedIds = array_values(array_map('intval', $lockedRun->document_ids ?? []));
                sort($readyIds, SORT_NUMERIC);
                $sortedExpected = $expectedIds;
                sort($sortedExpected, SORT_NUMERIC);

                if ($readyIds !== $sortedExpected) {
                    $lockedRun->update([
                        'status' => KnowledgeEmbeddingReindexRun::STATUS_FAILED,
                        'error_message' => '重建期间工作区材料集合发生变化，已停止原子切换并保留原向量模型。',
                    ]);

                    return $lockedRun->fresh();
                }

                $targetGeneration = (int) $lockedRun->target_generation;
                $expectedChunkCount = $readyIds === []
                    ? 0
                    : KnowledgeChunk::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->whereIn('document_id', $readyIds)
                        ->count();
                $shadowVectorCount = KnowledgeChunkEmbedding::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('generation', $targetGeneration)
                    ->count();

                if ($expectedChunkCount !== $shadowVectorCount) {
                    $lockedRun->update([
                        'status' => KnowledgeEmbeddingReindexRun::STATUS_FAILED,
                        'error_message' => '新代际向量数量与材料切片总数不一致，已中止切换并保留原向量模型。',
                    ]);

                    return $lockedRun->fresh();
                }

                $targetApiKey = $lockedRun->getDecryptedApiKey();
                if (! is_string($targetApiKey) || $targetApiKey === '') {
                    $lockedRun->update([
                        'status' => KnowledgeEmbeddingReindexRun::STATUS_FAILED,
                        'error_message' => '过渡向量模型凭据缺失，已中止切换并保留原向量模型。',
                    ]);

                    return $lockedRun->fresh();
                }

                $now = now()->toDateTimeString();
                if ($expectedChunkCount > 0) {
                    if (DB::connection()->getDriverName() === 'pgsql') {
                        DB::statement(
                            'UPDATE knowledge_chunks AS kc
                             SET embedding = kce.embedding,
                                 embedding_generation = ?,
                                 updated_at = ?
                             FROM knowledge_chunk_embeddings AS kce
                             WHERE kce.chunk_id = kc.id
                               AND kce.tenant_id = ?
                               AND kce.generation = ?
                               AND kc.tenant_id = ?',
                            [$targetGeneration, $now, $tenantId, $targetGeneration, $tenantId],
                        );
                    } else {
                        DB::statement(
                            'UPDATE knowledge_chunks
                             SET embedding = (
                                     SELECT kce.embedding
                                     FROM knowledge_chunk_embeddings AS kce
                                     WHERE kce.chunk_id = knowledge_chunks.id
                                       AND kce.tenant_id = ?
                                       AND kce.generation = ?
                                 ),
                                 embedding_generation = ?,
                                 updated_at = ?
                             WHERE tenant_id = ?
                               AND EXISTS (
                                   SELECT 1
                                   FROM knowledge_chunk_embeddings AS kce
                                   WHERE kce.chunk_id = knowledge_chunks.id
                                     AND kce.tenant_id = ?
                                     AND kce.generation = ?
                               )',
                            [$tenantId, $targetGeneration, $targetGeneration, $now, $tenantId, $tenantId, $targetGeneration],
                        );
                    }
                }

                $targetIdentity = EmbeddingModelPolicy::identity($lockedRun->target_provider, $lockedRun->target_model);
                foreach ($readyDocs as $doc) {
                    $meta = is_array($doc->metadata) ? $doc->metadata : [];
                    $meta['embedding_identity'] = $targetIdentity;
                    unset($meta['embedding_batches']);
                    $doc->update([
                        'embedding_generation' => $targetGeneration,
                        'metadata' => $meta,
                    ]);
                }

                TenantAiKey::withoutGlobalScopes()->updateOrCreate(
                    ['tenant_id' => $tenantId, 'slot' => 'embedding'],
                    [
                        'provider' => $lockedRun->target_provider,
                        'encrypted_key' => $targetApiKey,
                        'label' => $lockedRun->target_label,
                        'is_active' => true,
                        'metadata' => [
                            'base_url' => $lockedRun->target_base_url,
                            'model' => $lockedRun->target_model,
                            'json_mode' => (bool) $lockedRun->target_json_mode,
                            'dimensions' => EmbeddingModelPolicy::DIMENSIONS,
                            'embedding_verification' => $lockedRun->embedding_verification,
                        ],
                    ],
                );

                $settings = $lockedTenant->settings ?? [];
                $settings['knowledge_embedding_identity'] = $targetIdentity;
                $lockedTenant->update([
                    'active_embedding_generation' => $targetGeneration,
                    'next_embedding_generation' => max((int) ($lockedTenant->next_embedding_generation ?? 2), $targetGeneration + 1),
                    'settings' => $settings,
                ]);

                // Remove redundant historical generations after atomic cutover.
                KnowledgeChunkEmbedding::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('generation', '<', $targetGeneration)
                    ->delete();

                $lockedRun->update([
                    'status' => KnowledgeEmbeddingReindexRun::STATUS_COMPLETED,
                    'completed_documents' => count($readyIds),
                    'completed_chunks' => $expectedChunkCount,
                    'completed_batches' => (int) $lockedRun->total_batches,
                    'encrypted_api_key' => null,
                    'error_message' => null,
                    'finished_at' => now(),
                ]);

                Log::info('Knowledge embedding generation atomically switched', [
                    'tenant_id' => $tenantId,
                    'run_id' => $lockedRun->id,
                    'from_generation' => $lockedRun->from_generation,
                    'target_generation' => $targetGeneration,
                    'target_provider' => $lockedRun->target_provider,
                    'target_model' => $lockedRun->target_model,
                    'documents' => count($readyIds),
                    'chunks' => $expectedChunkCount,
                ]);

                return $lockedRun->fresh();
            }, attempts: 3);
        });
    }

    private function prepareRunForExecution(KnowledgeEmbeddingReindexRun $run): ?KnowledgeEmbeddingReindexRun
    {
        $tenantId = (int) $run->tenant_id;

        return DB::transaction(function () use ($tenantId, $run): ?KnowledgeEmbeddingReindexRun {
            $tenant = Tenant::query()->whereKey($tenantId)->first(['id', 'knowledge_purge_epoch', 'active_embedding_generation']);
            if (! $tenant || (int) $tenant->knowledge_purge_epoch !== (int) $run->purge_epoch) {
                $this->cancelRunInTransaction($run->id, $tenantId, '工作区知识材料已清空，向量索引重建已终止。');

                return null;
            }

            $locked = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereKey($run->id)
                ->lockForUpdate()
                ->first();

            if (! $locked || ! in_array($locked->status, [
                KnowledgeEmbeddingReindexRun::STATUS_PENDING,
                KnowledgeEmbeddingReindexRun::STATUS_RUNNING,
            ], true)) {
                return null;
            }

            if ((int) ($tenant->active_embedding_generation ?? 1) !== (int) $locked->from_generation) {
                $this->cleanupRunShadowData($locked);
                $locked->update([
                    'status' => KnowledgeEmbeddingReindexRun::STATUS_CANCELLED,
                    'encrypted_api_key' => null,
                    'finished_at' => now(),
                    'error_message' => '工作区活跃向量代际已变更，旧重建任务已停止。',
                ]);

                return null;
            }

            $locked->update([
                'status' => KnowledgeEmbeddingReindexRun::STATUS_RUNNING,
                'started_at' => $locked->started_at ?? now(),
            ]);

            return $locked->fresh();
        }, attempts: 3);
    }

    private function isRunStillExecutable(KnowledgeEmbeddingReindexRun $run): bool
    {
        $tenantId = (int) $run->tenant_id;
        $tenant = Tenant::query()->whereKey($tenantId)->first(['id', 'knowledge_purge_epoch', 'active_embedding_generation']);
        if (! $tenant || (int) $tenant->knowledge_purge_epoch !== (int) $run->purge_epoch) {
            $this->abortRunForEpochChange($run);

            return false;
        }
        if ((int) ($tenant->active_embedding_generation ?? 1) !== (int) $run->from_generation) {
            return false;
        }
        $freshRun = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereKey($run->id)
            ->first(['id', 'status', 'purge_epoch']);

        return $freshRun !== null
            && $freshRun->status === KnowledgeEmbeddingReindexRun::STATUS_RUNNING
            && (int) $freshRun->purge_epoch === (int) $run->purge_epoch;
    }

    private function abortRunForEpochChange(KnowledgeEmbeddingReindexRun $run): void
    {
        $tenantId = (int) $run->tenant_id;
        DB::transaction(function () use ($run, $tenantId): void {
            $this->cancelRunInTransaction($run->id, $tenantId, '工作区知识材料已清空，向量索引重建已终止。');
        }, attempts: 3);
    }

    private function cancelRunInTransaction(int $runId, int $tenantId, string $reason): void
    {
        $locked = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereKey($runId)
            ->lockForUpdate()
            ->first();
        if (! $locked || in_array($locked->status, [
            KnowledgeEmbeddingReindexRun::STATUS_COMPLETED,
            KnowledgeEmbeddingReindexRun::STATUS_CANCELLED,
        ], true)) {
            return;
        }
        $this->cleanupRunShadowData($locked);
        $locked->update([
            'status' => KnowledgeEmbeddingReindexRun::STATUS_CANCELLED,
            'encrypted_api_key' => null,
            'finished_at' => now(),
            'error_message' => $reason,
        ]);
    }

    private function failRun(KnowledgeEmbeddingReindexRun $run, string $message): KnowledgeEmbeddingReindexRun
    {
        $tenantId = (int) $run->tenant_id;

        return DB::transaction(function () use ($tenantId, $run, $message): KnowledgeEmbeddingReindexRun {
            $locked = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereKey($run->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($locked->status, [
                KnowledgeEmbeddingReindexRun::STATUS_PENDING,
                KnowledgeEmbeddingReindexRun::STATUS_RUNNING,
            ], true)) {
                $locked->update([
                    'status' => KnowledgeEmbeddingReindexRun::STATUS_FAILED,
                    'error_message' => $message,
                ]);
            }

            return $locked->fresh();
        }, attempts: 3);
    }

    private function refreshProgressCounters(KnowledgeEmbeddingReindexRun $run): void
    {
        $tenantId = (int) $run->tenant_id;
        DB::transaction(function () use ($tenantId, $run): void {
            $locked = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereKey($run->id)
                ->lockForUpdate()
                ->first();
            if (! $locked) {
                return;
            }
            $states = is_array($locked->batch_states) ? $locked->batch_states : [];
            $completedBatches = 0;
            $completedChunks = 0;
            $batchesPerDoc = [];

            foreach ($states as $entry) {
                if (($entry['status'] ?? null) === 'completed') {
                    $completedBatches++;
                    $completedChunks += (int) ($entry['count'] ?? 0);
                    $docId = (int) ($entry['document_id'] ?? 0);
                    if ($docId > 0) {
                        $batchesPerDoc[$docId] = ($batchesPerDoc[$docId] ?? 0) + 1;
                    }
                }
            }

            $docIds = array_values(array_map('intval', $locked->document_ids ?? []));
            $completedDocs = 0;
            if ($docIds !== []) {
                $batchSize = max(1, (int) $locked->batch_size);
                $chunkCounts = KnowledgeChunk::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('document_id', $docIds)
                    ->selectRaw('document_id, COUNT(*) AS cnt')
                    ->groupBy('document_id')
                    ->pluck('cnt', 'document_id');
                foreach ($docIds as $docId) {
                    $totalForDoc = (int) ($chunkCounts[$docId] ?? 0);
                    $expectedBatches = $totalForDoc > 0 ? (int) ceil($totalForDoc / $batchSize) : 0;
                    if ($expectedBatches > 0 && ($batchesPerDoc[$docId] ?? 0) >= $expectedBatches) {
                        $completedDocs++;
                    }
                }
            }

            $locked->update([
                'completed_documents' => $completedDocs,
                'completed_chunks' => $completedChunks,
                'completed_batches' => $completedBatches,
            ]);
        }, attempts: 3);
    }

    private function cleanupRunShadowData(KnowledgeEmbeddingReindexRun $run): void
    {
        $tenantId = (int) $run->tenant_id;
        KnowledgeChunkEmbedding::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('generation', $run->target_generation)
            ->delete();

        if (DB::connection()->getDriverName() === 'sqlite') {
            $states = is_array($run->batch_states) ? $run->batch_states : [];
            foreach ($states as $batchKey => $entry) {
                $docId = (int) ($entry['document_id'] ?? 0);
                if ($docId < 1) {
                    continue;
                }
                $doc = KnowledgeDocument::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->find($docId);
                if ($doc) {
                    (new PendingEmbeddingResponse($doc, 'reindex-'.$batchKey))->forget();
                }
            }
        }
    }

    private function buildTargetConnection(KnowledgeEmbeddingReindexRun $run): ResolvedModelConnection
    {
        $fresh = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
            ->where('tenant_id', $run->tenant_id)
            ->findOrFail($run->id);
        $apiKey = $fresh->getDecryptedApiKey();
        if (! is_string($apiKey) || $apiKey === '') {
            throw new ModelConnectionUnavailable('过渡向量模型凭据不可用，本次重建已停止。');
        }

        return new ResolvedModelConnection(
            tenantId: (int) $fresh->tenant_id,
            slot: 'embedding',
            provider: (string) $fresh->target_provider,
            model: (string) $fresh->target_model,
            baseUrl: (string) $fresh->target_base_url,
            fingerprint: (string) $fresh->credential_fingerprint,
            jsonObject: (bool) $fresh->target_json_mode,
            apiKey: $apiKey,
        );
    }

    /**
     * @param  Collection<int, KnowledgeChunk>  $chunkBatch
     */
    private function batchKey(int $targetGeneration, int $documentId, int $batchIndex, Collection $chunkBatch): string
    {
        $digest = substr(
            hash(
                'sha256',
                json_encode(
                    $chunkBatch->map(fn (KnowledgeChunk $c) => [(int) $c->id, (string) $c->content])->all(),
                    JSON_THROW_ON_ERROR,
                ),
            ),
            0,
            16,
        );

        return "g{$targetGeneration}:d{$documentId}:b{$batchIndex}:{$digest}";
    }

    /** @return array{provider:string,model:string}|null */
    private function currentEmbeddingIdentity(Tenant $tenant): ?array
    {
        $stored = $tenant->settings['knowledge_embedding_identity'] ?? null;
        if (is_array($stored) && is_string($stored['provider'] ?? null) && is_string($stored['model'] ?? null)) {
            return EmbeddingModelPolicy::identity($stored['provider'], $stored['model']);
        }
        $oldKey = TenantAiKey::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('slot', 'embedding')
            ->first();
        if ($oldKey && is_string($oldKey->metadata['model'] ?? null) && $oldKey->metadata['model'] !== '') {
            return EmbeddingModelPolicy::identity($oldKey->provider, (string) $oldKey->metadata['model']);
        }

        return null;
    }

    private function assertReadyForNewTransition(int $tenantId): void
    {
        $unfinished = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', KnowledgeEmbeddingReindexRun::UNFINISHED_STATUSES)
            ->latest('id')
            ->first();

        if ($unfinished) {
            $message = match ($unfinished->status) {
                KnowledgeEmbeddingReindexRun::STATUS_PAUSED_UNKNOWN => '当前存在结果未知的向量重建批次，请先在重建状态栏核对供应商账单并取消后再发起新的切换。',
                KnowledgeEmbeddingReindexRun::STATUS_FAILED => '上次向量索引重建尚未完成，请先点击「重试未完成批次」或「取消重建并保留原模型」后再发起新的切换。',
                default => '当前已有正在执行的向量索引重建任务，请等待完成或取消后再发起新的切换。',
            };
            throw new ConflictHttpException($message);
        }

        $busyCount = KnowledgeDocument::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['pending', 'processing', 'deleting'])
            ->count();

        if ($busyCount > 0) {
            throw new ConflictHttpException("当前工作区有 {$busyCount} 篇材料正在入库解析或删除清理中，请等待完成后再更换向量模型。");
        }
    }

    /**
     * @return array{
     *   projects_count:int,
     *   knowledge_bases_count:int,
     *   documents_count:int,
     *   active_documents_count:int,
     *   archived_documents_count:int,
     *   failed_documents_skipped_count:int,
     *   chunks_count:int,
     *   batch_size:int,
     *   estimated_batches:int,
     *   estimated_tokens:int,
     *   document_ids:list<int>
     * }
     */
    private function collectWorkspaceReindexScope(int $tenantId, string $targetProvider): array
    {
        $documents = KnowledgeDocument::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->get(['id', 'knowledge_base_id', 'project_id', 'status', 'review_status']);

        $readyDocs = $documents->where('status', 'ready')->values();
        $failedCount = $documents->where('status', 'failed')->count();
        $batchSize = config("ai-providers.{$targetProvider}.embedding_protocol") === 'ark_multimodal' ? 1 : 10;

        $readyIds = $readyDocs->pluck('id')->map(fn ($id) => (int) $id)->all();
        $chunkStats = $readyIds === []
            ? collect()
            : KnowledgeChunk::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('document_id', $readyIds)
                ->selectRaw('document_id, COUNT(*) AS chunk_count, COALESCE(SUM(CASE WHEN token_count > 0 THEN token_count ELSE (LENGTH(content) + 3) / 4 END), 0) AS est_tokens')
                ->groupBy('document_id')
                ->get()
                ->keyBy('document_id');

        $totalChunks = 0;
        $estimatedBatches = 0;
        $estimatedTokens = 0;

        foreach ($readyIds as $docId) {
            $stat = $chunkStats->get($docId);
            $docChunks = (int) ($stat->chunk_count ?? 0);
            if ($docChunks < 1) {
                throw ValidationException::withMessages([
                    'model' => "检测到已就绪材料（#{$docId}）缺少有效切片记录，请先核对或删除异常材料后再重建索引。",
                ]);
            }
            $totalChunks += $docChunks;
            $estimatedBatches += (int) ceil($docChunks / $batchSize);
            $estimatedTokens += (int) ($stat->est_tokens ?? 0);
        }

        $projectsCount = $readyDocs
            ->pluck('project_id')
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->count();

        $basesCount = $readyDocs
            ->pluck('knowledge_base_id')
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->count();

        $archivedCount = $readyDocs->where('review_status', 'archived')->count();

        return [
            'projects_count' => $projectsCount,
            'knowledge_bases_count' => $basesCount,
            'documents_count' => count($readyIds),
            'active_documents_count' => count($readyIds) - $archivedCount,
            'archived_documents_count' => $archivedCount,
            'failed_documents_skipped_count' => $failedCount,
            'chunks_count' => $totalChunks,
            'batch_size' => $batchSize,
            'estimated_batches' => $estimatedBatches,
            'estimated_tokens' => $estimatedTokens,
            'document_ids' => $readyIds,
        ];
    }

    private function assertScope(Tenant $tenant, User $actor): void
    {
        abort_unless((int) $tenant->id > 0 && (int) $tenant->id === TenantContext::id(), 404);
        abort_unless((int) $actor->tenant_id === (int) $tenant->id, 403);
    }

    private function issueConfirmationToken(
        int $tenantId,
        int $actorId,
        string $credentialFingerprint,
        int $documentsCount,
        int $chunksCount,
        int $estimatedBatches,
        int $purgeEpoch,
        int $activeGeneration,
        int $expiresAt,
    ): string {
        return $expiresAt.'.'.$this->signature(
            $tenantId,
            $actorId,
            $credentialFingerprint,
            $documentsCount,
            $chunksCount,
            $estimatedBatches,
            $purgeEpoch,
            $activeGeneration,
            $expiresAt,
        );
    }

    private function verifyConfirmationToken(
        int $tenantId,
        int $actorId,
        string $credentialFingerprint,
        int $documentsCount,
        int $chunksCount,
        int $estimatedBatches,
        int $purgeEpoch,
        int $activeGeneration,
        string $token,
    ): void {
        if (! preg_match('/^([1-9][0-9]{9,12})\.([a-f0-9]{64})$/D', $token, $matches)) {
            throw ValidationException::withMessages([
                'confirmation_token' => '二次确认凭证无效，请重新预览受影响材料后再确认执行。',
            ]);
        }
        $expiresAt = (int) $matches[1];
        $providedMac = $matches[2];
        if ($expiresAt < now()->getTimestamp()) {
            throw ValidationException::withMessages([
                'confirmation_token' => '预览确认已过期，请重新预览受影响材料后再确认执行。',
            ]);
        }
        $expectedMac = $this->signature(
            $tenantId,
            $actorId,
            $credentialFingerprint,
            $documentsCount,
            $chunksCount,
            $estimatedBatches,
            $purgeEpoch,
            $activeGeneration,
            $expiresAt,
        );
        if (! hash_equals($expectedMac, $providedMac)) {
            throw ValidationException::withMessages([
                'confirmation_token' => '模型配置或工作区材料范围已变化，请重新预览受影响材料后再确认执行。',
            ]);
        }
    }

    private function signature(
        int $tenantId,
        int $actorId,
        string $credentialFingerprint,
        int $documentsCount,
        int $chunksCount,
        int $estimatedBatches,
        int $purgeEpoch,
        int $activeGeneration,
        int $expiresAt,
    ): string {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new ServiceUnavailableHttpException(null, '实例密钥未就绪，无法校验二次确认令牌。');
        }

        return hash_hmac(
            'sha256',
            json_encode([
                'embedding-reindex-v1',
                $tenantId,
                $actorId,
                $credentialFingerprint,
                $documentsCount,
                $chunksCount,
                $estimatedBatches,
                $purgeEpoch,
                $activeGeneration,
                $expiresAt,
            ], JSON_THROW_ON_ERROR),
            $key,
        );
    }
}
