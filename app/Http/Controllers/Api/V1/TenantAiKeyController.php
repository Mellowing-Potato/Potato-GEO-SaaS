<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\KnowledgeEmbeddingReindexRun;
use App\Models\TenantAiKey;
use App\Services\AI\EmbeddingModelPolicy;
use App\Services\AI\ModelConfiguration;
use App\Services\AI\ModelConnectionTester;
use App\Services\Knowledge\KnowledgeEmbeddingReindexService;
use App\Support\Concerns\RecordsSensitiveAction;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantAiKeyController extends Controller
{
    use RecordsSensitiveAction;

    public function __construct(private readonly ModelConfiguration $configuration) {}

    public function index(KnowledgeEmbeddingReindexService $reindex): JsonResponse
    {
        $keys = TenantAiKey::query()->whereIn('slot', ModelConfiguration::SLOTS)->orderBy('slot')->get();

        return response()->json([
            'data' => $keys->map(fn (TenantAiKey $key) => $this->configuration->publicConfiguration($key)),
            'presets' => config('ai-providers'),
            'embedding_notice' => EmbeddingModelPolicy::NOTICE,
            'embedding_reindex' => $reindex->currentPublicState(TenantContext::id()),
        ]);
    }

    public function embeddingReindexStatus(KnowledgeEmbeddingReindexService $reindex): JsonResponse
    {
        return response()->json([
            'data' => $reindex->currentPublicState(TenantContext::id()),
        ]);
    }

    public function previewEmbeddingReindex(Request $request, KnowledgeEmbeddingReindexService $reindex): JsonResponse
    {
        $tenant = TenantContext::get();
        $user = $request->user();
        abort_unless($tenant && $user, 401);

        return response()->json([
            'data' => $reindex->preview($tenant, $user, $request->all()),
        ]);
    }

    public function startEmbeddingReindex(Request $request, KnowledgeEmbeddingReindexService $reindex): JsonResponse
    {
        $tenant = TenantContext::get();
        $user = $request->user();
        abort_unless($tenant && $user, 401);

        $run = $reindex->start($tenant, $user, $request->all());
        $this->auditSensitive('embedding_reindex.started', $run, [
            'from_generation' => (int) $run->from_generation,
            'target_generation' => (int) $run->target_generation,
            'target_provider' => (string) $run->target_provider,
            'target_model' => (string) $run->target_model,
            'total_documents' => (int) $run->total_documents,
            'total_chunks' => (int) $run->total_chunks,
            'total_batches' => (int) $run->total_batches,
        ]);

        $completed = $run->status === KnowledgeEmbeddingReindexRun::STATUS_COMPLETED;

        return response()->json([
            'data' => $reindex->publicRun($run),
            'message' => $completed
                ? '向量模型与知识库向量代际已完成切换。'
                : '已启动向量索引影子重建；切换完成前，在线检索继续使用原向量模型。',
        ], $completed ? 200 : 202);
    }

    public function retryEmbeddingReindex(Request $request, int $run, KnowledgeEmbeddingReindexService $reindex): JsonResponse
    {
        $tenant = TenantContext::get();
        $user = $request->user();
        abort_unless($tenant && $user, 401);

        $record = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($run);

        $updated = $reindex->retry($tenant, $user, $record);
        $this->auditSensitive('embedding_reindex.retried', $updated, [
            'target_generation' => (int) $updated->target_generation,
            'target_provider' => (string) $updated->target_provider,
            'target_model' => (string) $updated->target_model,
        ]);

        $completed = $updated->status === KnowledgeEmbeddingReindexRun::STATUS_COMPLETED;

        return response()->json([
            'data' => $reindex->publicRun($updated),
            'message' => $completed
                ? '向量索引重建已完成并原子切换至新模型。'
                : '已继续执行未完成的向量索引重建批次。',
        ], $completed ? 200 : 202);
    }

    public function cancelEmbeddingReindex(Request $request, int $run, KnowledgeEmbeddingReindexService $reindex): JsonResponse
    {
        $tenant = TenantContext::get();
        $user = $request->user();
        abort_unless($tenant && $user, 401);

        $record = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($run);

        $cancelled = $reindex->cancel($tenant, $user, $record);
        $this->auditSensitive('embedding_reindex.cancelled', $cancelled, [
            'target_generation' => (int) $cancelled->target_generation,
            'target_provider' => (string) $cancelled->target_provider,
            'target_model' => (string) $cancelled->target_model,
        ]);

        return response()->json([
            'data' => $reindex->publicRun($cancelled),
            'message' => '已取消向量索引重建，当前继续使用原向量模型与原代际向量。',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $key = $this->configuration->save(TenantContext::id(), $request->all());
        $this->auditSensitive('tenant_ai_key.saved', $key, ['provider' => $key->provider, 'slot' => $key->slot]);

        return response()->json($this->configuration->publicConfiguration($key) + ['message' => '模型配置已保存'], 201);
    }

    public function testConnection(Request $request, ModelConnectionTester $tester): JsonResponse
    {
        $data = $this->configuration->validate($request->all(), TenantContext::id());
        $result = $tester->test($data, TenantContext::id(), (int) $request->user()->id);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function destroy(TenantAiKey $key): JsonResponse
    {
        abort_unless(in_array($key->slot, ModelConfiguration::SLOTS, true), 404);
        $this->auditSensitive('tenant_ai_key.deleted', $key, ['provider' => $key->provider, 'slot' => $key->slot]);
        // Knowledge model identity intentionally survives credential deletion.
        $key->delete();

        return response()->json(['message' => 'API Key 已删除']);
    }

    public function toggle(TenantAiKey $key): JsonResponse
    {
        abort_unless(in_array($key->slot, ModelConfiguration::SLOTS, true), 404);
        $key->update(['is_active' => ! $key->is_active]);
        $this->auditSensitive('tenant_ai_key.toggled', $key, ['provider' => $key->provider, 'slot' => $key->slot, 'is_active' => $key->is_active]);

        return response()->json(['id' => $key->id, 'is_active' => $key->is_active,
            'message' => $key->is_active ? '已启用' : '已禁用']);
    }
}
