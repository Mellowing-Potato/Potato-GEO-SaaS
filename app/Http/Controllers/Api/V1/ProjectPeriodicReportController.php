<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectPeriodicReport;
use App\Services\Reports\ClientPeriodicReportExporter;
use App\Services\Reports\ClientPeriodicReportService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GEO-06：一键客户周期战报控制器（不可变快照冻结与 HTML/CSV/JSON 私有鉴权导出）。
 *
 * 安全契约：
 *  - 全部端点显式按 TenantContext::id() + project_id 双重收口，跨租户或跨项目统一返回 404；
 *  - 全部响应附带 Cache-Control: no-store, private、X-Content-Type-Options: nosniff、X-Robots-Tag: noindex, nofollow；
 *  - 查看详情与导出历史战报直接读取冻结的 snapshot_payload，0 次额外模型调用。
 */
class ProjectPeriodicReportController extends Controller
{
    public function __construct(
        private readonly ClientPeriodicReportService $reportService,
        private readonly ClientPeriodicReportExporter $exporter,
    ) {}

    /**
     * GET /api/v1/projects/{projectId}/periodic-reports
     */
    public function index(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $limit = min(50, max(1, (int) $request->query('limit', 25)));

        return $this->withPrivateHeaders(
            response()->json($this->reportService->listForProject($project, $limit)),
        );
    }

    /**
     * POST /api/v1/projects/{projectId}/periodic-reports
     */
    public function store(Request $request, int $projectId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);

        $validated = $request->validate([
            'title' => 'nullable|string|max:200',
            'period_start' => 'required|date_format:Y-m-d',
            'period_end' => 'required|date_format:Y-m-d|after_or_equal:period_start',
            'cohort_key' => 'nullable|string|max:160',
            'question_set_id' => 'nullable|integer|min:1',
            'question_set_version_id' => 'nullable|integer|min:1',
            'config_version' => 'nullable|string|max:120',
            'baseline_report_id' => 'nullable|integer|min:1',
            'notes_summary' => 'nullable|string|max:5000',
            'notes_limitations' => 'nullable|string|max:5000',
            'notes_next_actions' => 'nullable|string|max:5000',
        ]);

        $report = $this->reportService->createReport(
            project: $project,
            input: $validated,
            createdBy: $request->user()?->id,
        );

        return $this->withPrivateHeaders(
            response()->json([
                'message' => '已冻结客户周期战报快照（0 次额外模型调用）。',
                'data' => $this->reportService->serializeDetail($report),
            ], 201),
        );
    }

    /**
     * GET /api/v1/projects/{projectId}/periodic-reports/{reportId}
     */
    public function show(int $projectId, int $reportId): JsonResponse
    {
        $project = $this->resolveCurrentTenantProject($projectId);
        $report = $this->resolveProjectReport($project, $reportId);

        return $this->withPrivateHeaders(
            response()->json([
                'data' => $this->reportService->serializeDetail($report),
            ]),
        );
    }

    /**
     * GET /api/v1/projects/{projectId}/periodic-reports/{reportId}/export/{format}
     */
    public function export(int $projectId, int $reportId, string $format): Response
    {
        if (! in_array($format, ['html', 'csv', 'json'], true)) {
            abort(404);
        }

        $project = $this->resolveCurrentTenantProject($projectId);
        $report = $this->resolveProjectReport($project, $reportId);

        $periodStart = $report->period_start?->format('Y-m-d') ?? 'start';
        $periodEnd = $report->period_end?->format('Y-m-d') ?? 'end';
        $baseFilename = sprintf('periodic-report-%d-%s-to-%s', $report->id, $periodStart, $periodEnd);

        if ($format === 'html') {
            $html = $this->exporter->toHtml($report);

            return $this->withPrivateHeaders(response($html, 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Content-Disposition' => sprintf('attachment; filename="%s.html"', $baseFilename),
                'Content-Security-Policy' => ClientPeriodicReportExporter::HTML_CSP,
            ]));
        }

        if ($format === 'csv') {
            $csv = $this->exporter->toCsv($report);

            return $this->withPrivateHeaders(response($csv, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => sprintf('attachment; filename="%s.csv"', $baseFilename),
            ]));
        }

        $json = $this->exporter->toJson($report);

        return $this->withPrivateHeaders(response($json, 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="%s.json"', $baseFilename),
        ]));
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

    private function resolveProjectReport(Project $project, int $reportId): ProjectPeriodicReport
    {
        return ProjectPeriodicReport::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereKey($reportId)
            ->firstOrFail();
    }

    private function withPrivateHeaders(Response|JsonResponse $response): Response|JsonResponse
    {
        return $response
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
