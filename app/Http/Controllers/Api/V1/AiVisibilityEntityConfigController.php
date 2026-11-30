<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\Geo\AiVisibility\AiVisibilityConfigurationResolver;
use App\Services\Geo\AiVisibility\AiVisibilityEntityConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * GEO-02：项目级品牌与竞品实体、别名及官方确认域名管理接口。
 */
class AiVisibilityEntityConfigController extends Controller
{
    public function __construct(
        private readonly AiVisibilityEntityConfigService $entities,
        private readonly AiVisibilityConfigurationResolver $config,
    ) {}

    /**
     * GET /api/v1/visibility/entity-config — 读取项目当前实体配置（兼容既有字段）。
     */
    public function show(Request $request): JsonResponse
    {
        $this->assertEnabled();

        $validated = $request->validate([
            'project_id' => ['required', 'integer', 'min:1'],
        ]);

        $project = Project::query()->whereKey($validated['project_id'])->first();
        if (! $project) {
            throw ValidationException::withMessages([
                'project_id' => 'The selected project_id is invalid.',
            ]);
        }

        return response()->json([
            'data' => $this->entities->resolve($project),
            'limits' => [
                'max_brand_aliases' => AiVisibilityEntityConfigService::MAX_BRAND_ALIASES,
                'max_brand_domains' => AiVisibilityEntityConfigService::MAX_BRAND_DOMAINS,
                'max_competitors' => AiVisibilityEntityConfigService::MAX_COMPETITORS,
                'max_competitor_aliases' => AiVisibilityEntityConfigService::MAX_COMPETITOR_ALIASES,
                'max_competitor_domains' => AiVisibilityEntityConfigService::MAX_COMPETITOR_DOMAINS,
            ],
        ]);
    }

    /**
     * PUT|PATCH /api/v1/visibility/entity-config — 人工确认并更新品牌与竞品配置版本。
     */
    public function update(Request $request): JsonResponse
    {
        $this->assertEnabled();

        $validated = $request->validate([
            'project_id' => ['required', 'integer', 'min:1'],
            'confirmed' => ['required', 'accepted'],
            'brand_name' => ['required', 'string', 'max:120'],
            'brand_aliases' => ['nullable', 'array', 'max:'.AiVisibilityEntityConfigService::MAX_BRAND_ALIASES],
            'brand_domains' => ['nullable', 'array', 'max:'.AiVisibilityEntityConfigService::MAX_BRAND_DOMAINS],
            'competitors' => ['nullable', 'array', 'max:'.AiVisibilityEntityConfigService::MAX_COMPETITORS],
        ]);

        $project = Project::query()->whereKey($validated['project_id'])->first();
        if (! $project) {
            throw ValidationException::withMessages([
                'project_id' => 'The selected project_id is invalid.',
            ]);
        }

        $saved = $this->entities->save(
            project: $project,
            userId: (int) $request->user()->id,
            data: $validated,
        );

        $version = $saved['config']['entity_config_version'];

        return response()->json([
            'message' => $saved['version_created']
                ? '品牌与竞品实体配置已人工确认并更新（版本 '.$version.'）。'
                : '实体与官方域名内容未变化，保留当前版本（'.$version.'）。',
            'version_created' => $saved['version_created'],
            'data' => $saved['config'],
        ]);
    }

    private function assertEnabled(): void
    {
        if (! $this->config->enabled()) {
            abort(404);
        }
    }
}
