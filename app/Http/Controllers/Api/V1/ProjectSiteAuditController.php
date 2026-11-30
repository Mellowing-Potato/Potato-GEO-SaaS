<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectSiteAudit;
use App\Services\SiteAudit\ClientSiteTechnicalAuditService;
use App\Services\SiteAudit\SiteAuditBlockedException;
use App\Services\SiteAudit\SiteAuditMarkdownExporter;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/**
 * GEO-04：项目级客户官网 GEO 技术体检（只读诊断与修复建议，零模型调用，绝不建站）。
 *
 * 全部端点显式按 TenantContext::id() 与 project_id 双重收口，避免隐式路由绑定跨工作区或跨项目串读。
 */
class ProjectSiteAuditController extends Controller
{
    public function __construct(
        private readonly ClientSiteTechnicalAuditService $auditService,
        private readonly SiteAuditMarkdownExporter $exporter,
    ) {}

    /**
     * GET /api/v1/projects/{projectId}/site-audits
     * 获取当前项目下的历史技术体检快照列表。
     */
    public function index(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $limit = min(50, max(1, (int) $request->query('limit', 15)));

        $rows = ProjectSiteAudit::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('audited_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $latest = $rows->first();

        return response()->json([
            'data' => $rows->map(fn (ProjectSiteAudit $row): array => $this->serializeSummary($row))->values()->all(),
            'latest' => $latest instanceof ProjectSiteAudit ? $this->serializeDetail($latest) : null,
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'brand_name' => $project->brand_name,
                'brand_url' => $project->brand_url,
            ],
        ]);
    }

    /**
     * POST /api/v1/projects/{projectId}/site-audits
     * 对指定客户官网 URL 执行一次只读确定性 GEO 技术体检。
     */
    public function store(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        $validated = $request->validate([
            'url' => 'nullable|string|max:2000',
            'official_same_as_urls' => 'nullable|array|max:20',
            'official_same_as_urls.*' => 'string|max:1000',
        ]);

        $targetUrl = trim((string) ($validated['url'] ?? ''));
        if ($targetUrl === '') {
            $targetUrl = trim((string) ($project->brand_url ?? ''));
        }
        if ($targetUrl === '') {
            return response()->json([
                'message' => '请输入要体检的客户官网公开页面 URL。',
                'error_code' => 'missing_url',
                'errors' => ['url' => ['请输入要体检的客户官网公开页面 URL。']],
            ], 422);
        }

        try {
            $audit = $this->auditService->runAudit($project, $targetUrl, [
                'official_same_as_urls' => $validated['official_same_as_urls'] ?? [],
                'created_by' => $request->user()?->id,
            ]);
        } catch (SiteAuditBlockedException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'error_code' => $exception->errorCode,
                'errors' => ['url' => [$exception->getMessage()]],
            ], 422);
        }

        return response()->json([
            'message' => '已完成客户官网只读技术体检（0 次模型调用）。',
            'data' => $this->serializeDetail($audit),
        ], 201);
    }

    /**
     * GET /api/v1/projects/{projectId}/site-audits/{auditId}
     * 查看单次技术体检快照完整详情。
     */
    public function show(int $projectId, int $auditId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $audit = $this->resolveProjectAudit($project, $auditId);

        return response()->json([
            'data' => $this->serializeDetail($audit),
        ]);
    }

    /**
     * POST /api/v1/projects/{projectId}/site-audits/{auditId}/llms-txt
     * 仅根据用户确认且已公开的 URL 列表生成可选实验交付 llms.txt 草案。
     */
    public function generateLlmsTxt(Request $request, int $projectId, int $auditId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $audit = $this->resolveProjectAudit($project, $auditId);

        $validated = $request->validate([
            'confirmed_public' => 'required|boolean',
            'site_title' => 'nullable|string|max:120',
            'site_summary' => 'nullable|string|max:300',
            'entries' => 'required|array|min:1|max:50',
            'entries.*.url' => 'required|string|max:2000',
            'entries.*.title' => 'nullable|string|max:160',
            'entries.*.description' => 'nullable|string|max:300',
            'entries.*.section' => 'nullable|string|max:80',
        ]);

        try {
            $draft = $this->auditService->saveLlmsTxtDraft(
                audit: $audit,
                project: $project,
                entries: $validated['entries'],
                confirmedPublic: (bool) $validated['confirmed_public'],
                meta: [
                    'site_title' => $validated['site_title'] ?? null,
                    'site_summary' => $validated['site_summary'] ?? null,
                ],
            );
        } catch (InvalidArgumentException|SiteAuditBlockedException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'errors' => ['entries' => [$exception->getMessage()]],
            ], 422);
        }

        return response()->json([
            'message' => '已生成可选实验交付 llms.txt 草案（仅包含您确认的公开 URL）。',
            'data' => $draft,
        ]);
    }

    /**
     * GET /api/v1/projects/{projectId}/site-audits/{auditId}/export/{format?}
     * 导出诊断报告（markdown / json）或修复交付物（jsonld / llms）。
     */
    public function export(int $projectId, int $auditId, string $format = 'markdown'): Response|JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $audit = $this->resolveProjectAudit($project, $auditId);

        $safeHost = preg_replace('/[^a-zA-Z0-9.-]+/', '-', (string) (parse_url($audit->final_url ?? $audit->requested_url, PHP_URL_HOST) ?: 'site')) ?: 'site';

        if ($format === 'json') {
            $payload = json_encode($this->serializeDetail($audit), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return response((string) $payload, 200, [
                'Content-Type' => 'application/json; charset=UTF-8',
                'Content-Disposition' => sprintf('attachment; filename="site-audit-%s-%d.json"', $safeHost, $audit->id),
            ]);
        }

        if ($format === 'jsonld') {
            $scriptHtml = trim((string) ($audit->json_ld_diagnosis['recommended_script_html'] ?? ''));
            if ($scriptHtml === '') {
                return response()->json([
                    'message' => '当前快照无可导出的 JSON-LD 修复片段（目标页面未返回可解析的 HTML 正文）。',
                ], 422);
            }

            return response($scriptHtml."\n", 200, [
                'Content-Type' => 'application/ld+json; charset=UTF-8',
                'Content-Disposition' => sprintf('attachment; filename="schema-%s-%d.jsonld.html"', $safeHost, $audit->id),
            ]);
        }

        if ($format === 'llms') {
            $markdown = trim((string) ($audit->llms_txt_draft['markdown'] ?? ''));
            if ($markdown === '') {
                return response()->json([
                    'message' => '当前快照尚未生成 llms.txt 可选草案，请先确认公开 URL 列表并生成预览。',
                ], 422);
            }

            return response($markdown."\n", 200, [
                'Content-Type' => 'text/markdown; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="llms.txt"',
            ]);
        }

        $markdownReport = $this->exporter->toMarkdown($audit);

        return response($markdownReport, 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="site-audit-%s-%d.md"', $safeHost, $audit->id),
        ]);
    }

    private function resolveCurrentTenantProject(int $projectId): Project
    {
        $tenantId = TenantContext::id();
        if (! $tenantId) {
            abort(403);
        }

        return Project::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($projectId)
            ->firstOrFail();
    }

    private function resolveProjectAudit(Project $project, int $auditId): ProjectSiteAudit
    {
        return ProjectSiteAudit::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereKey($auditId)
            ->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function serializeSummary(ProjectSiteAudit $audit): array
    {
        $crawl = is_array($audit->crawl_facts) ? $audit->crawl_facts : [];
        $robots = is_array($audit->robots_diagnosis) ? $audit->robots_diagnosis : [];
        $jsonLd = is_array($audit->json_ld_diagnosis) ? $audit->json_ld_diagnosis : [];

        return [
            'id' => $audit->id,
            'project_id' => $audit->project_id,
            'requested_url' => $audit->requested_url,
            'final_url' => $audit->final_url,
            'http_status' => $audit->http_status,
            'verdict' => $audit->verdict,
            'has_noindex' => (bool) ($crawl['indexability']['has_noindex'] ?? false),
            'canonical_status' => (string) ($crawl['canonical']['status'] ?? 'unknown'),
            'search_bots_status' => (string) ($robots['search_status'] ?? 'unknown'),
            'training_bots_status' => (string) ($robots['training_status'] ?? 'unknown'),
            'json_ld_status' => (string) ($jsonLd['status'] ?? 'unknown'),
            'json_ld_conflict_count' => count($jsonLd['fact_conflicts'] ?? []),
            'json_ld_missing_count' => count($jsonLd['missing_fields'] ?? []),
            'has_llms_txt_draft' => ! empty($audit->llms_txt_draft['markdown']),
            'audited_at' => $audit->audited_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializeDetail(ProjectSiteAudit $audit): array
    {
        return [
            ...$this->serializeSummary($audit),
            'crawl_facts' => $audit->crawl_facts ?? [],
            'robots_diagnosis' => $audit->robots_diagnosis ?? [],
            'json_ld_diagnosis' => $audit->json_ld_diagnosis ?? [],
            'llms_txt_draft' => $audit->llms_txt_draft,
        ];
    }
}
