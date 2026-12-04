<?php

namespace App\Services\Knowledge;

use App\Exceptions\KnowledgeDocumentUnavailable;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeChunkEmbedding;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeEmbeddingReindexRun;
use App\Models\ProjectBrandFactCard;
use App\Models\Tenant;
use App\Services\Geo\FactCards\BrandFactCardService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

final class KnowledgeDeletion
{
    public function __construct(private readonly KnowledgeLifecycle $lifecycle) {}

    public function document(KnowledgeBase $base, KnowledgeDocument $document): void
    {
        $tenantId = TenantContext::id();
        abort_unless((int) $base->tenant_id === $tenantId && (int) $document->tenant_id === $tenantId, 404);
        $this->lifecycle->workspaceShared($tenantId, function () use ($base, $document, $tenantId) {
            $this->assertNoUnfinishedReindex($tenantId);
            $this->lifecycle->base($tenantId, (int) $base->id, function () use ($base, $document, $tenantId) {
                $this->lifecycle->documents($tenantId, [(int) $document->id], function () use ($base, $document, $tenantId) {
                    $current = KnowledgeDocument::query()->where('tenant_id', $tenantId)
                        ->where('knowledge_base_id', $base->id)->findOrFail($document->id);
                    $current->update(['status' => 'deleting', 'error_message' => '材料正在删除；若清理未完成，请重试删除。']);
                    $this->removeFiles($current);
                    DB::transaction(function () use ($current, $tenantId) {
                        BrandFactCardService::detachDeletedKnowledgeDocuments(
                            $tenantId,
                            [(int) $current->id],
                            ProjectBrandFactCard::SOURCE_STATUS_DELETED,
                        );
                        if (Schema::hasTable('knowledge_chunk_embeddings')) {
                            KnowledgeChunkEmbedding::withoutGlobalScopes()
                                ->where('tenant_id', $tenantId)
                                ->where('document_id', $current->id)
                                ->delete();
                        }
                        $current->chunks()->delete();
                        $current->delete();
                    });
                });
            });
        });
    }

    public function base(KnowledgeBase $base): void
    {
        $tenantId = TenantContext::id();
        abort_unless((int) $base->tenant_id === $tenantId, 404);
        $this->lifecycle->workspaceShared($tenantId, function () use ($base, $tenantId) {
            $this->assertNoUnfinishedReindex($tenantId);
            $this->lifecycle->base($tenantId, (int) $base->id, function () use ($base, $tenantId) {
                [$current, $documents] = DB::transaction(function () use ($base, $tenantId) {
                    // stageText may have returned inside an outer publish transaction.
                    // Wait for that writer before enumerating its newly registered rows.
                    // SQLite ignores FOR UPDATE, so acquire its write lock before reading.
                    if (DB::connection()->getDriverName() === 'sqlite') {
                        DB::table('knowledge_bases')->where('tenant_id', $tenantId)->where('id', $base->id)
                            ->update(['updated_at' => DB::raw('updated_at')]);
                    }
                    $current = KnowledgeBase::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($base->id);

                    return [$current, $current->documents()->orderBy('id')->get()];
                }, attempts: 3);
                // The base file lock now prevents new registrations. SQL locks are
                // released before disk cleanup; a busy document still aborts unchanged.
                // All locks are acquired before the first state/file change. A live
                // ingestion therefore rejects the whole deletion without partial work.
                $this->lifecycle->documents($tenantId, $documents->modelKeys(), function () use ($current, $documents, $tenantId) {
                    DB::transaction(function () use ($current, $documents) {
                        $current->update(['status' => 'deleting']);
                        foreach ($documents as $document) {
                            $document->update(['status' => 'deleting', 'error_message' => '知识库正在删除；若清理未完成，请重试删除。']);
                        }
                    });
                    foreach ($documents as $document) {
                        $this->removeFiles($document);
                    }
                    DB::transaction(function () use ($current, $documents, $tenantId) {
                        $docIds = $documents->modelKeys();
                        if ($docIds !== []) {
                            BrandFactCardService::detachDeletedKnowledgeDocuments(
                                $tenantId,
                                array_map('intval', $docIds),
                                ProjectBrandFactCard::SOURCE_STATUS_DELETED,
                            );
                        }
                        if ($docIds !== [] && Schema::hasTable('knowledge_chunk_embeddings')) {
                            KnowledgeChunkEmbedding::withoutGlobalScopes()
                                ->where('tenant_id', $tenantId)
                                ->whereIn('document_id', $docIds)
                                ->delete();
                        }
                        foreach ($documents as $document) {
                            $document->chunks()->delete();
                            $document->delete();
                        }
                        $current->delete();
                    });
                });
            });
        });
    }

    /**
     * Purge all knowledge materials, chunks, and private disk directories in the current workspace,
     * while preserving projects, empty knowledge base shells, articles, AI keys, and usage ledgers.
     *
     * @return array{
     *   already_empty: bool,
     *   purge_epoch: int,
     *   purged_projects_count: int,
     *   purged_documents_count: int,
     *   purged_chunks_count: int,
     *   knowledge_bases_retained_count: int
     * }
     */
    public function workspace(int $tenantId): array
    {
        abort_unless($tenantId > 0 && $tenantId === TenantContext::id(), 404);

        return $this->lifecycle->workspaceExclusive($tenantId, function () use ($tenantId): array {
            [$tenant, $bases, $documents] = DB::transaction(function () use ($tenantId) {
                if (DB::connection()->getDriverName() === 'sqlite') {
                    DB::table('tenants')->where('id', $tenantId)
                        ->update(['updated_at' => DB::raw('updated_at')]);
                }
                $tenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
                $bases = KnowledgeBase::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $documents = KnowledgeDocument::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->orderBy('id')
                    ->get();

                return [$tenant, $bases, $documents];
            }, attempts: 3);

            return $this->lifecycle->bases($tenantId, $bases->modelKeys(), fn () => $this->lifecycle->documents(
                $tenantId,
                $documents->modelKeys(),
                function () use ($tenantId, $tenant, $bases, $documents): array {
                    $disk = Storage::disk('local');
                    $tenantRoot = 'knowledge/'.$tenantId;
                    if ($documents->isEmpty() && ! $disk->directoryExists($tenantRoot)) {
                        $this->cancelTenantReindexRuns($tenantId, '工作区知识材料已清空，向量索引重建已终止。');

                        return [
                            'already_empty' => true,
                            'purge_epoch' => (int) $tenant->knowledge_purge_epoch,
                            'purged_projects_count' => 0,
                            'purged_documents_count' => 0,
                            'purged_chunks_count' => 0,
                            'knowledge_bases_retained_count' => $bases->count(),
                            'affected_fact_cards_count' => 0,
                        ];
                    }

                    foreach ($documents as $document) {
                        foreach ($this->candidateDirectories($document) as $path) {
                            $this->assertDirectory($document, $path);
                        }
                    }
                    $this->assertTenantRoot($tenantId);

                    $baseProjects = $bases->pluck('project_id', 'id');
                    $purgedProjectsCount = $documents
                        ->map(fn (KnowledgeDocument $doc) => $doc->project_id ?: ($baseProjects[$doc->knowledge_base_id] ?? null))
                        ->filter(fn ($id) => (int) $id > 0)
                        ->map(fn ($id) => (int) $id)
                        ->unique()
                        ->count();
                    $documentIds = $documents->modelKeys();
                    $purgedDocumentsCount = count($documentIds);
                    $purgedChunksCount = $documentIds === []
                        ? 0
                        : KnowledgeChunk::withoutGlobalScopes()
                            ->where('tenant_id', $tenantId)
                            ->whereIn('document_id', $documentIds)
                            ->count();

                    $nextEpoch = DB::transaction(function () use ($tenantId, $documents): int {
                        $lockedTenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
                        $epoch = (int) $lockedTenant->knowledge_purge_epoch + 1;
                        $lockedTenant->update(['knowledge_purge_epoch' => $epoch]);
                        $this->cancelTenantReindexRuns($tenantId, '工作区知识材料已清空，向量索引重建已终止。');
                        foreach ($documents as $document) {
                            $document->update([
                                'status' => 'deleting',
                                'error_message' => '工作区知识材料正在清空；若清理未完成，请重试清空。',
                            ]);
                        }

                        return $epoch;
                    }, attempts: 3);

                    $retryMessage = '工作区知识材料文件尚未清理完成，记录已保留；请稍后重试清空。';
                    foreach ($documents as $document) {
                        $this->removeFiles($document, $retryMessage);
                    }
                    $this->removeTenantRoot($tenantId, $retryMessage);

                    $affectedFactCardsCount = 0;
                    DB::transaction(function () use ($tenantId, $documentIds, &$affectedFactCardsCount): void {
                        if ($documentIds !== []) {
                            $affectedFactCardsCount = BrandFactCardService::detachDeletedKnowledgeDocuments(
                                $tenantId,
                                array_map('intval', $documentIds),
                                ProjectBrandFactCard::SOURCE_STATUS_WORKSPACE_PURGED,
                            );
                        }
                        if (Schema::hasTable('knowledge_chunk_embeddings')) {
                            KnowledgeChunkEmbedding::withoutGlobalScopes()
                                ->where('tenant_id', $tenantId)
                                ->delete();
                        }
                        if ($documentIds !== []) {
                            KnowledgeChunk::withoutGlobalScopes()
                                ->where('tenant_id', $tenantId)
                                ->whereIn('document_id', $documentIds)
                                ->delete();
                            KnowledgeDocument::withoutGlobalScopes()
                                ->where('tenant_id', $tenantId)
                                ->whereIn('id', $documentIds)
                                ->delete();
                        }
                    }, attempts: 3);

                    return [
                        'already_empty' => false,
                        'purge_epoch' => $nextEpoch,
                        'purged_projects_count' => $purgedProjectsCount,
                        'purged_documents_count' => $purgedDocumentsCount,
                        'purged_chunks_count' => $purgedChunksCount,
                        'knowledge_bases_retained_count' => $bases->count(),
                        'affected_fact_cards_count' => $affectedFactCardsCount,
                    ];
                }
            ));
        });
    }

    private function assertNoUnfinishedReindex(int $tenantId): void
    {
        if (Schema::hasTable('knowledge_embedding_reindex_runs')
            && KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('status', KnowledgeEmbeddingReindexRun::UNFINISHED_STATUSES)
                ->exists()) {
            throw new KnowledgeDocumentUnavailable('当前工作区正在切换向量模型并重建索引，请等待重建完成、取消重建或使用工作区一键清空。');
        }
    }

    private function cancelTenantReindexRuns(int $tenantId, string $reason): void
    {
        if (Schema::hasTable('knowledge_embedding_reindex_runs')) {
            KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('status', KnowledgeEmbeddingReindexRun::UNFINISHED_STATUSES)
                ->update([
                    'status' => KnowledgeEmbeddingReindexRun::STATUS_CANCELLED,
                    'encrypted_api_key' => null,
                    'finished_at' => now(),
                    'error_message' => $reason,
                ]);
        }
        if (Schema::hasTable('knowledge_chunk_embeddings')) {
            KnowledgeChunkEmbedding::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->delete();
        }
    }

    /** @return list<string> */
    private function candidateDirectories(KnowledgeDocument $document): array
    {
        $disk = Storage::disk('local');
        $directories = [$document->storageDirectory()];
        // URL documents have no file_path. Historical reassignment can move
        // their DB base without moving page/receipt directories. IDs are
        // global, so only this document's exact child in this tenant is used.
        foreach ($disk->directories('knowledge/'.$document->tenant_id) as $baseDirectory) {
            if (preg_match('#^knowledge/'.(int) $document->tenant_id.'/[1-9][0-9]*$#D', $baseDirectory)) {
                $directories[] = $baseDirectory.'/'.$document->id;
            }
        }

        return array_values(array_unique($directories));
    }

    private function removeFiles(
        KnowledgeDocument $document,
        string $retryMessage = '材料文件尚未清理完成，记录已保留；请稍后重试删除。',
    ): void {
        $disk = Storage::disk('local');
        $this->assertDirectory($document, $document->storageDirectory());
        try {
            foreach ($this->candidateDirectories($document) as $path) {
                $this->assertDirectory($document, $path);
                if (! $disk->deleteDirectory($path) || $disk->directoryExists($path)) {
                    throw new \RuntimeException('Material directory was not removed');
                }
            }
        } catch (KnowledgeDocumentUnavailable $e) {
            throw $e;
        } catch (Throwable) {
            // Keep the deleting row and model-call receipts until a later delete
            // finishes. No queue replay may resume ingestion from this state.
            throw new ServiceUnavailableHttpException(null, $retryMessage);
        }
    }

    private function removeTenantRoot(int $tenantId, string $retryMessage): void
    {
        $disk = Storage::disk('local');
        $root = 'knowledge/'.$tenantId;
        $this->assertTenantRoot($tenantId);
        if (! $disk->directoryExists($root)) {
            return;
        }
        try {
            if (! $disk->deleteDirectory($root) || $disk->directoryExists($root)) {
                throw new \RuntimeException('Workspace knowledge directory was not removed');
            }
        } catch (KnowledgeDocumentUnavailable $e) {
            throw $e;
        } catch (Throwable) {
            throw new ServiceUnavailableHttpException(null, $retryMessage);
        }
    }

    private function assertDirectory(KnowledgeDocument $document, string $path): void
    {
        $pattern = '#^knowledge/'.(int) $document->tenant_id.'/[1-9][0-9]*/'.(int) $document->id.'$#D';
        if (! preg_match($pattern, $path)) {
            throw new KnowledgeDocumentUnavailable('材料存储位置无法安全确认，尚未删除文件；请先核对该材料。');
        }
        $current = rtrim(Storage::disk('local')->path(''), '/\\');
        foreach (explode('/', $path) as $part) {
            $current .= DIRECTORY_SEPARATOR.$part;
            if (is_link($current)) {
                throw new KnowledgeDocumentUnavailable('材料存储位置无法安全确认，尚未删除文件；请先核对该材料。');
            }
        }
    }

    private function assertTenantRoot(int $tenantId): void
    {
        $root = 'knowledge/'.$tenantId;
        if (! preg_match('#^knowledge/[1-9][0-9]*$#D', $root)) {
            throw new KnowledgeDocumentUnavailable('材料存储位置无法安全确认，尚未删除文件；请先核对该工作区目录。');
        }
        $current = rtrim(Storage::disk('local')->path(''), '/\\');
        foreach (explode('/', $root) as $part) {
            $current .= DIRECTORY_SEPARATOR.$part;
            if (is_link($current)) {
                throw new KnowledgeDocumentUnavailable('材料存储位置无法安全确认，尚未删除文件；请先核对该工作区目录。');
            }
        }
        if (! is_dir($current)) {
            return;
        }
        $stack = [$current];
        while ($stack !== []) {
            $dir = array_pop($stack);
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $child = $dir.DIRECTORY_SEPARATOR.$entry;
                if (is_link($child)) {
                    throw new KnowledgeDocumentUnavailable('材料存储位置无法安全确认，尚未删除文件；请先核对该工作区目录。');
                }
                if (is_dir($child)) {
                    $stack[] = $child;
                }
            }
        }
    }
}
