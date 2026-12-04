<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\ProjectFactAuditRun;
use App\Models\ProjectFactConflict;
use App\Services\Geo\FactCards\BrandFactCardService;
use App\Services\Geo\FactCards\BrandHallucinationAuditService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GEO-05：品牌事实卡与幻觉确定性核查控制器。
 *
 * 安全契约：
 *  - 全部端点严格按 TenantContext::id() + project_id 双层收口，跨租户或跨项目统一返回 404；
 *  - 全部响应附带 Cache-Control: no-store, private、X-Content-Type-Options: nosniff、X-Robots-Tag: noindex, nofollow；
 *  - 公开导出严格仅包含 is_public_exportable=true 且已审批未过期卡片的公开字段；
 *  - 确定性规则核查全程 0 次额外模型调用。
 */
class ProjectBrandFactCardController extends Controller
{
    public function __construct(
        private readonly BrandFactCardService $factCardService,
        private readonly BrandHallucinationAuditService $auditService,
    ) {}

    /**
     * GET /api/v1/projects/{projectId}/fact-cards
     */
    public function index(int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        return $this->withPrivateHeaders(
            response()->json($this->factCardService->listForProject($project)),
        );
    }

    /**
     * POST /api/v1/projects/{projectId}/fact-cards
     */
    public function store(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        $validated = $request->validate([
            'fact_type' => 'required|string|in:'.implode(',', ProjectBrandFactCard::FACT_TYPES),
            'subject' => 'required|string|max:200',
            'predicate' => 'required|string|max:200',
            'fact_value' => 'required|string|max:2000',
            'numeric_value' => 'nullable|numeric',
            'unit' => 'nullable|string|max:60',
            'locale' => 'nullable|string|max:24',
            'aliases' => 'nullable',
            'forbidden_claims' => 'nullable',
            'evidence_tier' => 'nullable|string|in:'.implode(',', ProjectBrandFactCard::EVIDENCE_TIERS),
            'evidence_url' => 'nullable|string|max:2000',
            'evidence_document_id' => 'nullable|integer|min:1',
            'evidence_excerpt' => 'nullable|string|max:2000',
            'effective_from' => 'nullable|date_format:Y-m-d',
            'expires_at' => 'nullable|date_format:Y-m-d',
            'is_public_exportable' => 'nullable|boolean',
        ]);

        $card = $this->factCardService->create($project, $validated, $request->user()?->id);

        return $this->withPrivateHeaders(
            response()->json([
                'message' => '已保存品牌事实卡草稿；附带有效证据并经人工审批后将作为核查真值生效。',
                'data' => $this->factCardService->serializeCard($card),
            ], 201),
        );
    }

    /**
     * PATCH /api/v1/projects/{projectId}/fact-cards/{factCardId}
     */
    public function update(Request $request, int $projectId, int $factCardId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $card = $this->resolveProjectFactCard($project, $factCardId);

        $validated = $request->validate([
            'fact_type' => 'sometimes|string|in:'.implode(',', ProjectBrandFactCard::FACT_TYPES),
            'subject' => 'sometimes|string|max:200',
            'predicate' => 'sometimes|string|max:200',
            'fact_value' => 'sometimes|string|max:2000',
            'numeric_value' => 'nullable|numeric',
            'unit' => 'nullable|string|max:60',
            'locale' => 'nullable|string|max:24',
            'aliases' => 'nullable',
            'forbidden_claims' => 'nullable',
            'evidence_tier' => 'nullable|string|in:'.implode(',', ProjectBrandFactCard::EVIDENCE_TIERS),
            'evidence_url' => 'nullable|string|max:2000',
            'evidence_document_id' => 'nullable|integer|min:1',
            'evidence_excerpt' => 'nullable|string|max:2000',
            'effective_from' => 'nullable|date_format:Y-m-d',
            'expires_at' => 'nullable|date_format:Y-m-d',
            'is_public_exportable' => 'nullable|boolean',
        ]);

        $updated = $this->factCardService->update($project, $card, $validated);

        return $this->withPrivateHeaders(
            response()->json([
                'message' => '已更新品牌事实卡。',
                'data' => $this->factCardService->serializeCard($updated),
            ]),
        );
    }

    /**
     * POST /api/v1/projects/{projectId}/fact-cards/{factCardId}/review
     */
    public function review(Request $request, int $projectId, int $factCardId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $card = $this->resolveProjectFactCard($project, $factCardId);

        $validated = $request->validate([
            'action' => 'required|string|in:approve,archive,reopen_draft',
        ]);

        $reviewerId = (int) ($request->user()?->id ?? 0);
        $updated = $this->factCardService->review($project, $card, $validated['action'], $reviewerId);

        $msg = match ($validated['action']) {
            'approve' => '已审批通过，该事实卡现可参与确定性幻觉核查。',
            'archive' => '已归档停用，该事实卡不再参与后续核查。',
            default => '已退回草稿状态。',
        };

        return $this->withPrivateHeaders(
            response()->json([
                'message' => $msg,
                'data' => $this->factCardService->serializeCard($updated),
            ]),
        );
    }

    /**
     * DELETE /api/v1/projects/{projectId}/fact-cards/{factCardId}
     */
    public function destroy(int $projectId, int $factCardId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $card = $this->resolveProjectFactCard($project, $factCardId);

        $this->factCardService->delete($project, $card);

        return $this->withPrivateHeaders(
            response()->json([
                'message' => '已删除该品牌事实卡（历史核查快照与冲突记录已保留）。',
            ]),
        );
    }

    /**
     * GET /api/v1/projects/{projectId}/fact-cards/export/{format}
     */
    public function exportPublic(int $projectId, string $format): Response
    {
        if (! in_array($format, ['json', 'markdown'], true)) {
            abort(404);
        }

        $project = $this->resolveCurrentTenantProject($projectId);
        $exported = $this->factCardService->exportPublic($project, $format);

        return $this->withPrivateHeaders(response($exported['content'], 200, [
            'Content-Type' => $exported['content_type'],
            'Content-Disposition' => sprintf('attachment; filename="%s"', $exported['filename']),
        ]));
    }

    /**
     * GET /api/v1/projects/{projectId}/fact-audits
     */
    public function indexAudits(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $limit = min(50, max(1, (int) $request->query('limit', 20)));

        return $this->withPrivateHeaders(
            response()->json($this->auditService->listAuditRuns($project, $limit)),
        );
    }

    /**
     * POST /api/v1/projects/{projectId}/fact-audits
     */
    public function runAudit(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        $validated = $request->validate([
            'question_set_id' => 'nullable|integer|min:1',
            'question_set_version_id' => 'nullable|integer|min:1',
            'config_version' => 'nullable|string|max:120',
            'batch_id' => 'nullable|string|max:120',
            'engine_key' => 'nullable|string|max:64',
        ]);

        $auditRun = $this->auditService->runDeterministicAudit($project, $validated, $request->user()?->id);

        return $this->withPrivateHeaders(
            response()->json([
                'message' => '已完成确定性规则核查（0 次额外模型调用）；疑似错误与待核实项请由人工最终确认。',
                'data' => $this->auditService->serializeAuditRunDetail($project, $auditRun),
            ], 201),
        );
    }

    /**
     * GET /api/v1/projects/{projectId}/fact-audits/{auditRunId}
     */
    public function showAudit(Request $request, int $projectId, int $auditRunId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $auditRun = $this->resolveProjectAuditRun($project, $auditRunId);
        $verdict = is_string($request->query('verdict')) ? trim((string) $request->query('verdict')) : null;
        $humanStatus = is_string($request->query('human_status')) ? trim((string) $request->query('human_status')) : null;

        return $this->withPrivateHeaders(
            response()->json([
                'data' => $this->auditService->serializeAuditRunDetail($project, $auditRun, $verdict, $humanStatus),
            ]),
        );
    }

    /**
     * PATCH /api/v1/projects/{projectId}/fact-conflicts/{conflictId}
     */
    public function reviewConflict(Request $request, int $projectId, int $conflictId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $conflict = $this->resolveProjectConflict($project, $conflictId);

        $validated = $request->validate([
            'human_status' => 'required|string|in:'.implode(',', ProjectFactConflict::HUMAN_STATUSES),
            'human_note' => 'nullable|string|max:2000',
            'remediation_target_url' => 'nullable|string|max:2000',
            'remediation_suggestion' => 'nullable|string|max:2000',
        ]);

        $reviewerId = (int) ($request->user()?->id ?? 0);
        $updated = $this->auditService->reviewConflict($project, $conflict, $validated, $reviewerId);

        return $this->withPrivateHeaders(
            response()->json([
                'message' => '已保存人工复核裁决。',
                'data' => $this->auditService->serializeConflict($updated),
            ]),
        );
    }

    private function resolveCurrentTenantProject(int $projectId): Project
    {
        $tenantId = TenantContext::id();
        if ($tenantId === null) {
            abort(404);
        }

        return Project::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($projectId)
            ->firstOrFail();
    }

    private function resolveProjectFactCard(Project $project, int $factCardId): ProjectBrandFactCard
    {
        return ProjectBrandFactCard::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereKey($factCardId)
            ->firstOrFail();
    }

    private function resolveProjectAuditRun(Project $project, int $auditRunId): ProjectFactAuditRun
    {
        return ProjectFactAuditRun::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereKey($auditRunId)
            ->firstOrFail();
    }

    private function resolveProjectConflict(Project $project, int $conflictId): ProjectFactConflict
    {
        return ProjectFactConflict::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereKey($conflictId)
            ->firstOrFail();
    }

    private function withPrivateHeaders(JsonResponse|Response $response): JsonResponse|Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
