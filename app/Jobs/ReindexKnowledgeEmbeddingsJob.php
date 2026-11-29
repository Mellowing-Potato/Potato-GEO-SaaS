<?php

namespace App\Jobs;

use App\Exceptions\IngestionFailure;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeEmbeddingReindexRun;
use App\Models\Tenant;
use App\Services\Knowledge\KnowledgeEmbeddingReindexService;
use App\Services\Knowledge\PendingEmbeddingResponse;
use App\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 向量模型影子重建异步任务：将当前工作区已就绪切片重新计算 1024 维向量写入新代际，
 * 全部完成后在事务内原子切换活跃代际与 embedding 模型配置。
 *
 * tries = 1：付费向量请求绝不自动重发；timeout = 540 < queue.retry_after(600)。
 */
class ReindexKnowledgeEmbeddingsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 540;

    public function __construct(
        public int $tenantId,
        public int $runId,
        public int $purgeEpoch = 0,
    ) {
        $this->onQueue('knowledge');
    }

    public function handle(KnowledgeEmbeddingReindexService $service): void
    {
        $tenant = Tenant::find($this->tenantId);
        if (! $tenant) {
            Log::error('ReindexKnowledgeEmbeddingsJob: tenant not found', [
                'tenant_id' => $this->tenantId,
                'run_id' => $this->runId,
            ]);

            return;
        }

        $previousTenant = TenantContext::has() ? TenantContext::get() : null;
        try {
            TenantContext::set($tenant);

            $run = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                ->where('tenant_id', $this->tenantId)
                ->find($this->runId);
            if (! $run) {
                return;
            }

            if ((int) ($tenant->knowledge_purge_epoch ?? 0) !== $this->purgeEpoch
                || (int) $run->purge_epoch !== $this->purgeEpoch) {
                $service->abortStaleEpochRun($run);

                return;
            }

            $service->processRun($run, maxSeconds: 450);
        } finally {
            if ($previousTenant !== null) {
                TenantContext::set($previousTenant);
            } else {
                TenantContext::forget();
            }
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $tenant = Tenant::find($this->tenantId);
        if (! $tenant) {
            return;
        }

        $previousTenant = TenantContext::has() ? TenantContext::get() : null;
        try {
            TenantContext::set($tenant);
            DB::transaction(function () use ($tenant, $exception): void {
                $locked = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                    ->where('tenant_id', $this->tenantId)
                    ->whereKey($this->runId)
                    ->lockForUpdate()
                    ->first();
                if (! $locked || ! in_array($locked->status, [
                    KnowledgeEmbeddingReindexRun::STATUS_PENDING,
                    KnowledgeEmbeddingReindexRun::STATUS_RUNNING,
                ], true)) {
                    return;
                }

                if ((int) ($tenant->knowledge_purge_epoch ?? 0) !== (int) $locked->purge_epoch) {
                    $locked->update([
                        'status' => KnowledgeEmbeddingReindexRun::STATUS_CANCELLED,
                        'encrypted_api_key' => null,
                        'finished_at' => now(),
                        'error_message' => '工作区知识材料已清空，向量索引重建已终止。',
                    ]);

                    return;
                }

                $states = is_array($locked->batch_states) ? $locked->batch_states : [];
                $hasUnknown = false;
                foreach ($states as $batchKey => &$entry) {
                    if (($entry['status'] ?? null) === 'unknown') {
                        $hasUnknown = true;
                    } elseif (($entry['status'] ?? null) === 'prepared') {
                        $docId = (int) ($entry['document_id'] ?? 0);
                        $doc = $docId > 0
                            ? KnowledgeDocument::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->find($docId)
                            : null;
                        $hasLocalReceipt = DB::connection()->getDriverName() === 'sqlite'
                            && $doc !== null
                            && (new PendingEmbeddingResponse($doc, 'reindex-'.$batchKey))->read() !== null;
                        if (! $hasLocalReceipt) {
                            $entry['status'] = 'unknown';
                            $hasUnknown = true;
                        }
                    }
                }
                unset($entry);

                $locked->update([
                    'status' => $hasUnknown
                        ? KnowledgeEmbeddingReindexRun::STATUS_PAUSED_UNKNOWN
                        : KnowledgeEmbeddingReindexRun::STATUS_FAILED,
                    'batch_states' => $states,
                    'error_message' => $hasUnknown
                        ? '重建任务异常中断且存在结果未知的向量化批次，已暂停重建以避免重复扣费。请核对供应商账单后处理。'
                        : IngestionFailure::messageFor($exception, '向量索引重建异常中断，当前仍使用原向量模型；可点击重试继续未完成批次。'),
                ]);
            }, attempts: 3);
        } finally {
            if ($previousTenant !== null) {
                TenantContext::set($previousTenant);
            } else {
                TenantContext::forget();
            }
        }
    }
}
