<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Geo\AiVisibility\AiVisibilityConfigurationResolver;
use App\Services\Geo\AiVisibility\AiVisibilityConnectionService;
use App\Support\Concerns\RecordsSensitiveAction;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GEO-01：多引擎 AI 可见性监测连接管理控制器。
 *
 * 全部端点受 geo.visibility_panel_enabled、auth:sanctum、tenant 隔离保护；
 * 响应仅返回脱敏 key_preview，绝不暴露明文 API Key。
 */
class AiVisibilityConnectionController extends Controller
{
    use RecordsSensitiveAction;

    public function __construct(
        private readonly AiVisibilityConnectionService $connections,
        private readonly AiVisibilityConfigurationResolver $config,
    ) {}

    public function index(): JsonResponse
    {
        $this->assertEnabled();

        $tenantId = TenantContext::id();
        abort_unless(is_int($tenantId) && $tenantId > 0, 401);

        return response()->json($this->connections->listForTenant($tenantId));
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertEnabled();

        $tenantId = TenantContext::id();
        abort_unless(is_int($tenantId) && $tenantId > 0, 401);

        $connection = $this->connections->create($tenantId, $request->all());
        $this->auditSensitive('visibility_connection.created', $connection, [
            'provider' => $connection->provider,
            'model' => $connection->model,
            'revision' => $connection->revision,
        ]);

        return response()->json([
            'message' => '监测连接已保存（尚未自动发起付费探针）。',
            'data' => $this->connections->formatConnection($connection),
        ], 201);
    }

    public function update(Request $request, int $connectionId): JsonResponse
    {
        $this->assertEnabled();

        $tenantId = TenantContext::id();
        abort_unless(is_int($tenantId) && $tenantId > 0, 401);

        $connection = $this->connections->update($tenantId, $connectionId, $request->all());
        $this->auditSensitive('visibility_connection.updated', $connection, [
            'provider' => $connection->provider,
            'model' => $connection->model,
            'is_active' => $connection->is_active,
            'revision' => $connection->revision,
        ]);

        return response()->json([
            'message' => '监测连接已更新。',
            'data' => $this->connections->formatConnection($connection),
        ]);
    }

    public function destroy(int $connectionId): JsonResponse
    {
        $this->assertEnabled();

        $tenantId = TenantContext::id();
        abort_unless(is_int($tenantId) && $tenantId > 0, 401);

        $deleted = $this->connections->delete($tenantId, $connectionId);
        $this->auditSensitive('visibility_connection.deleted', $deleted, [
            'provider' => $deleted->provider,
            'model' => $deleted->model,
            'revision' => $deleted->revision,
        ]);

        return response()->json([
            'message' => '监测连接已删除；既有历史监测记录与快照保留不变。',
        ]);
    }

    public function test(Request $request, string $connectionId): JsonResponse
    {
        $this->assertEnabled();

        $tenantId = TenantContext::id();
        $userId = (int) ($request->user()?->id ?? 0);
        abort_unless(is_int($tenantId) && $tenantId > 0 && $userId > 0, 401);

        $result = $this->connections->test($tenantId, $userId, $connectionId);
        $httpStatus = $result['success']
            ? 200
            : (($result['status'] ?? null) === 'unknown' ? 503 : 422);

        return response()->json(['data' => $result, ...$result], $httpStatus);
    }

    private function assertEnabled(): void
    {
        if (! $this->config->enabled()) {
            abort(404);
        }
    }
}
