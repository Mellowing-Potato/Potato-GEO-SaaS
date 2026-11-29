<?php

namespace App\Services\Knowledge;

use App\Exceptions\KnowledgeDocumentUnavailable;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeEmbeddingReindexRun;
use App\Models\Tenant;
use App\Support\TenantContext;
use Closure;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/** Locks live outside material directories and have no lease that can expire mid-call. */
final class KnowledgeLifecycle
{
    public function workspaceShared(int $tenantId, Closure $operation): mixed
    {
        return $this->locked($tenantId, ['workspace'], $operation, LOCK_SH);
    }

    public function workspaceExclusive(int $tenantId, Closure $operation): mixed
    {
        return $this->locked($tenantId, ['workspace'], $operation, LOCK_EX);
    }

    public function reindex(int $tenantId, Closure $operation): mixed
    {
        return $this->locked($tenantId, ['embedding-reindex'], $operation, LOCK_EX);
    }

    public function isReindexLocked(int $tenantId): bool
    {
        if ($tenantId < 1) {
            return false;
        }
        try {
            $handle = $this->acquire($tenantId, 'embedding-reindex', LOCK_EX);
            flock($handle, LOCK_UN);
            fclose($handle);

            return false;
        } catch (KnowledgeDocumentUnavailable) {
            return true;
        }
    }

    public function base(int $tenantId, int $baseId, Closure $operation): mixed
    {
        return $this->locked($tenantId, ['base-'.$baseId], $operation);
    }

    public function bases(int $tenantId, array $ids, Closure $operation): mixed
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);

        return $this->locked($tenantId, array_map(fn (int $id) => 'base-'.$id, $ids), $operation);
    }

    public function documents(int $tenantId, array $ids, Closure $operation): mixed
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);

        return $this->locked($tenantId, array_map(fn (int $id) => 'document-'.$id, $ids), $operation);
    }

    /** Registration holds workspace(SH) + base(EX); processing never acquires a base lock. */
    public function register(int $baseId, Closure $operation): mixed
    {
        $tenantId = TenantContext::id();

        return $this->workspaceShared($tenantId, fn () => $this->base($tenantId, $baseId, function () use ($tenantId, $baseId, $operation) {
            $base = KnowledgeBase::query()->where('tenant_id', $tenantId)->findOrFail($baseId);
            if ($base->status === 'deleting') {
                throw new KnowledgeDocumentUnavailable('知识库正在删除，请先完成删除。');
            }
            if (Schema::hasTable('knowledge_embedding_reindex_runs')
                && KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('status', KnowledgeEmbeddingReindexRun::UNFINISHED_STATUSES)
                    ->exists()) {
                throw new KnowledgeDocumentUnavailable('当前工作区正在切换向量模型并重建索引，请等待重建完成或取消后再导入新材料。');
            }
            $tenantEpoch = (int) (Tenant::query()->whereKey($tenantId)->value('knowledge_purge_epoch') ?? 0);
            if ($tenantEpoch > 0 && KnowledgeDocument::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('status', 'deleting')
                ->where('purge_epoch', '<', $tenantEpoch)
                ->exists()) {
                throw new KnowledgeDocumentUnavailable('当前工作区正在清空知识材料，请先重试完成清空后再导入新材料。');
            }

            return $operation();
        }));
    }

    public function process(KnowledgeDocument $document, Closure $operation): KnowledgeDocument
    {
        abort_unless((int) $document->tenant_id === TenantContext::id(), 404);
        $expectedEpoch = (int) $document->purge_epoch;

        return $this->documents((int) $document->tenant_id, [(int) $document->id], function () use ($document, $expectedEpoch, $operation) {
            $current = $this->assertActiveDocumentEpoch($document, $expectedEpoch);

            return $operation($current);
        });
    }

    public function assertActiveDocumentEpoch(KnowledgeDocument $document, int $expectedEpoch): KnowledgeDocument
    {
        $tenant = Tenant::query()->whereKey($document->tenant_id)->first(['id', 'knowledge_purge_epoch']);
        if (! $tenant || (int) $tenant->knowledge_purge_epoch !== $expectedEpoch) {
            throw new KnowledgeDocumentUnavailable('当前工作区知识材料已清空，旧入库任务已停止。');
        }
        $current = KnowledgeDocument::withoutGlobalScopes()
            ->where('tenant_id', $document->tenant_id)
            ->whereKey($document->id)
            ->first();
        if (! $current || $current->status === 'deleting' || (int) $current->purge_epoch !== $expectedEpoch) {
            throw new KnowledgeDocumentUnavailable('材料正在删除或已删除，本次未解析。');
        }

        return $current;
    }

    private function locked(int $tenantId, array $names, Closure $operation, int $lockOperation = LOCK_EX): mixed
    {
        if ($tenantId < 1) {
            throw new KnowledgeDocumentUnavailable('材料所属工作区未确认，本次未执行。');
        }
        $handles = [];
        try {
            foreach ($names as $name) {
                $handles[] = $this->acquire($tenantId, $name, $lockOperation);
            }

            return $operation();
        } finally {
            foreach (array_reverse($handles) as $handle) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
            // Never unlink a lock: another process may already hold its inode.
        }
    }

    /** @return resource */
    private function acquire(int $tenantId, string $name, int $lockOperation = LOCK_EX)
    {
        $disk = Storage::disk('local');
        $directory = $disk->path('.knowledge-locks');
        if (is_link($directory) || (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory))) {
            throw new ServiceUnavailableHttpException(null, '材料操作保护暂不可用，本次未执行。');
        }
        $path = $directory.'/'.$tenantId.'-'.$name.'.lock';
        if (is_link($path) || ($handle = @fopen($path, 'c+b')) === false) {
            throw new ServiceUnavailableHttpException(null, '材料操作保护暂不可用，本次未执行。');
        }
        $stat = fstat($handle);
        $pathStat = @lstat($path);
        if (! $stat || ! $pathStat || ($pathStat['mode'] & 0170000) !== 0100000
            || $stat['dev'] !== $pathStat['dev'] || $stat['ino'] !== $pathStat['ino']) {
            fclose($handle);
            throw new ServiceUnavailableHttpException(null, '材料操作保护暂不可用，本次未执行。');
        }
        if (! flock($handle, $lockOperation | LOCK_NB)) {
            fclose($handle);
            throw new KnowledgeDocumentUnavailable('材料正在处理或删除，请等待当前操作完成后重试；本次未重复执行。');
        }

        return $handle;
    }
}
