<?php

namespace Tests\Feature;

use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiVisibilitySovAndCitationMiningTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;

    private User $adminA;

    private Project $projectA;

    private Project $projectA2;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'app.tenant_domain' => 'geo.example.test',
            'geo.visibility_panel_enabled' => true,
        ]);

        $this->tenantA = Tenant::query()->create([
            'name' => '声量测试工作区 A',
            'subdomain' => 'sov-tenant-a',
            'plan' => 'basic',
            'status' => 'active',
        ]);
        $this->adminA = User::factory()->create([
            'tenant_id' => $this->tenantA->id,
            'role' => 'admin',
        ]);

        TenantContext::set($this->tenantA);
        $this->projectA = Project::query()->create([
            'owner_id' => $this->adminA->id,
            'name' => '青松制造数字化项目',
            'brand_name' => '青松智造',
            'brand_url' => 'https://www.qingsong.example.com/about',
            'settings' => [
                'target_market' => '离散制造 MES 系统',
                'brand_aliases' => ['QingSongMES'],
                'competitors' => ['云杉ERP', '白桦制造'],
            ],
        ]);
        $this->projectA2 = Project::query()->create([
            'owner_id' => $this->adminA->id,
            'name' => '同租户另一隔离项目',
            'brand_name' => '红杉物流',
        ]);
        TenantContext::forget();
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_entity_config_reads_legacy_fields_validates_collisions_versions_and_enforces_boundaries(): void
    {
        Sanctum::actingAs($this->adminA, ['*']);

        // 1. 兼容读取已有 Project.brand_name / settings.brand_aliases / settings.competitors，不将未确认 brand_url 冒充已确认域名。
        $initial = $this->forTenant($this->tenantA)
            ->getJson('/api/v1/visibility/entity-config?project_id='.$this->projectA->id)
            ->assertOk()
            ->assertJsonPath('data.confirmed', false)
            ->assertJsonPath('data.brand_name', '青松智造')
            ->assertJsonPath('data.brand_aliases', ['QingSongMES'])
            ->assertJsonPath('data.brand_domains', [])
            ->assertJsonPath('data.suggested_brand_domains', ['www.qingsong.example.com'])
            ->assertJsonCount(2, 'data.competitors')
            ->assertJsonPath('data.competitors.0.name', '云杉ERP')
            ->assertJsonPath('data.competitors.1.name', '白桦制造');
        $this->assertStringStartsWith('ecfg_legacy_', (string) $initial->json('data.entity_config_version'));

        // 2. 未勾选人工确认、超 10 个竞品、带子路径的第三方主页、跨实体重名或重叠官方域名一律 422 拒绝。
        $this->forTenant($this->tenantA)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $this->projectA->id,
            'confirmed' => false,
            'brand_name' => '青松智造',
        ])->assertStatus(422)->assertJsonValidationErrors(['confirmed']);

        $elevenCompetitors = [];
        for ($i = 1; $i <= 11; $i++) {
            $elevenCompetitors[] = ['name' => '超限竞品'.$i];
        }
        $this->forTenant($this->tenantA)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $this->projectA->id,
            'confirmed' => true,
            'brand_name' => '青松智造',
            'competitors' => $elevenCompetitors,
        ])->assertStatus(422)->assertJsonValidationErrors(['competitors']);

        $this->forTenant($this->tenantA)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $this->projectA->id,
            'confirmed' => true,
            'brand_name' => '青松智造',
            'brand_domains' => ['https://forum.example.com/org/qingsong'],
        ])->assertStatus(422)->assertJsonValidationErrors(['brand_domains.0']);

        $this->forTenant($this->tenantA)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $this->projectA->id,
            'confirmed' => true,
            'brand_name' => '青松智造',
            'brand_aliases' => ['QingSongMES'],
            'competitors' => [['name' => '云杉ERP', 'aliases' => ['qingsongmes']]],
        ])->assertStatus(422)->assertJsonValidationErrors(['competitors.0.aliases.0']);

        $this->forTenant($this->tenantA)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $this->projectA->id,
            'confirmed' => true,
            'brand_name' => '青松智造',
            'brand_domains' => ['qingsong.example.com'],
            'competitors' => [['name' => '云杉ERP', 'domains' => ['docs.qingsong.example.com']]],
        ])->assertStatus(422)->assertJsonValidationErrors(['competitors.0.domains.0']);

        // 3. 人工确认保存生成 v1 版本号，并对短词/缩写生成待核查提示。
        $validPayload = [
            'project_id' => $this->projectA->id,
            'confirmed' => true,
            'brand_name' => '青松智造',
            'brand_aliases' => ['QingSongMES', 'QS'],
            'brand_domains' => ['https://qingsong.example.com/'],
            'competitors' => [
                [
                    'key' => 'comp_yunshan',
                    'name' => '云杉ERP',
                    'aliases' => ['YunShan'],
                    'domains' => ['yunshan.example.com'],
                ],
                [
                    'key' => 'comp_baihua',
                    'name' => '白桦制造',
                    'aliases' => [],
                    'domains' => ['baihua.example.com'],
                ],
            ],
        ];

        $savedV1 = $this->forTenant($this->tenantA)
            ->putJson('/api/v1/visibility/entity-config', $validPayload)
            ->assertOk()
            ->assertJsonPath('version_created', true)
            ->assertJsonPath('data.confirmed', true)
            ->assertJsonPath('data.version_number', 1)
            ->assertJsonPath('data.brand_domains', ['qingsong.example.com'])
            ->assertJsonPath('data.brand_has_ambiguity_warning', true)
            ->assertJsonPath('data.brand_ambiguity_warnings.0.term', 'QS');

        $v1Code = (string) $savedV1->json('data.entity_config_version');
        $this->assertStringStartsWith('ecfg_v1_', $v1Code);

        // 内容未变重复保存不递增版本号。
        $this->forTenant($this->tenantA)
            ->putJson('/api/v1/visibility/entity-config', $validPayload)
            ->assertOk()
            ->assertJsonPath('version_created', false)
            ->assertJsonPath('data.entity_config_version', $v1Code);

        // 修改竞品别名后自动升至 v2。
        $validPayload['competitors'][1]['aliases'] = ['BaiHuaMES'];
        $savedV2 = $this->forTenant($this->tenantA)
            ->patchJson('/api/v1/visibility/entity-config', $validPayload)
            ->assertOk()
            ->assertJsonPath('version_created', true)
            ->assertJsonPath('data.version_number', 2);
        $this->assertStringStartsWith('ecfg_v2_', (string) $savedV2->json('data.entity_config_version'));

        // 同租户另一项目互不污染。
        $this->forTenant($this->tenantA)
            ->getJson('/api/v1/visibility/entity-config?project_id='.$this->projectA2->id)
            ->assertOk()
            ->assertJsonPath('data.confirmed', false)
            ->assertJsonPath('data.brand_name', '红杉物流');

        // 4. 跨租户越权拒绝 + 只读 Token 写拒绝 + 门控关闭 404。
        $tenantB = Tenant::query()->create([
            'name' => '隔离工作区 B',
            'subdomain' => 'sov-tenant-b',
            'plan' => 'basic',
            'status' => 'active',
        ]);
        $adminB = User::factory()->create(['tenant_id' => $tenantB->id, 'role' => 'admin']);

        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)
            ->getJson('/api/v1/visibility/entity-config?project_id='.$this->projectA->id)
            ->assertStatus(422);
        $this->forTenant($tenantB)
            ->putJson('/api/v1/visibility/entity-config', $validPayload)
            ->assertStatus(422);
        $this->forTenant($tenantB)
            ->getJson('/api/v1/visibility/sov-summary?project_id='.$this->projectA->id)
            ->assertStatus(422);

        $readToken = $this->adminA->createToken('sov-reader', ['projects:read'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->forTenant($this->tenantA)
            ->withToken($readToken)
            ->getJson('/api/v1/visibility/entity-config?project_id='.$this->projectA->id)
            ->assertOk();
        $this->forTenant($this->tenantA)
            ->withToken($readToken)
            ->getJson('/api/v1/visibility/sov-summary?project_id='.$this->projectA->id)
            ->assertOk();
        $this->forTenant($this->tenantA)
            ->withToken($readToken)
            ->putJson('/api/v1/visibility/entity-config', $validPayload)
            ->assertForbidden();

        config(['geo.visibility_panel_enabled' => false]);
        Sanctum::actingAs($this->adminA, ['*']);
        $this->forTenant($this->tenantA)
            ->getJson('/api/v1/visibility/entity-config?project_id='.$this->projectA->id)
            ->assertNotFound();
        $this->forTenant($this->tenantA)
            ->getJson('/api/v1/visibility/sov-summary?project_id='.$this->projectA->id)
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_sov_deduplicates_repeated_mentions_splits_strata_protects_denominators_and_returns_null_when_zero_hits(): void
    {
        Sanctum::actingAs($this->adminA, ['*']);

        $this->forTenant($this->tenantA)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $this->projectA->id,
            'confirmed' => true,
            'brand_name' => '青松智造',
            'brand_aliases' => ['QingSongMES', 'QS'],
            'brand_domains' => ['qingsong.example.com'],
            'competitors' => [
                ['key' => 'comp_yunshan', 'name' => '云杉ERP', 'aliases' => ['YunShan'], 'domains' => ['yunshan.example.com']],
                ['key' => 'comp_baihua', 'name' => '白桦制造', 'aliases' => [], 'domains' => ['baihua.example.com']],
            ],
        ])->assertOk();

        $v1 = $this->createCohortVersion($this->projectA, '核心选型问集', 1, [
            ['key' => 'b_1', 'question' => '青松智造适合哪些离散制造行业？', 'branded' => true, 'tier' => 'research'],
            ['key' => 'u_1', 'question' => '离散制造 MES 系统有哪些主流厂商？', 'branded' => false, 'tier' => 'purchase'],
            ['key' => 'u_2', 'question' => '车间报工防呆系统哪家稳定？', 'branded' => false, 'tier' => 'comparison'],
        ]);

        $batch1 = 'batch-sov-main-1';
        $repeatedTenTimes = implode('，', array_fill(0, 10, '青松智造')).'均支持多工序排程。';

        // branded 样本：同一回答重复出现 10 次“青松智造”，命中回答数严格只记 1 次。
        $this->seedCohortRun($this->projectA, $v1, $batch1, 0, 'b_1', true, 'research', 'cfg_model_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => $repeatedTenTimes,
        ]);

        // unbranded 共 8 条计划样本：4 条合格联网回答 + 1 失败 + 1 待核对 + 1 未执行搜索 + 1 空回答。
        $this->seedCohortRun($this->projectA, $v1, $batch1, 1, 'u_1', false, 'purchase', 'cfg_model_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 2,
            'answer_text' => implode('；', array_fill(0, 10, '青松智造')).'与云杉ERP都是常见方案。',
        ]);
        $this->seedCohortRun($this->projectA, $v1, $batch1, 2, 'u_2', false, 'comparison', 'cfg_model_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => '不少电子装配工厂测试过 QS 的报工模块。',
        ]);
        $this->seedCohortRun($this->projectA, $v1, $batch1, 3, 'u_1', false, 'purchase', 'cfg_model_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => '目前常见对比对象包括云杉ERP与白桦制造。',
        ]);
        $this->seedCohortRun($this->projectA, $v1, $batch1, 4, 'u_2', false, 'comparison', 'cfg_model_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => '选型应重点考察条码追溯与设备协议兼容性。',
        ]);
        // 异常样本（即使字段里残留品牌词，也绝不进入合格分母或计入命中）。
        $this->seedCohortRun($this->projectA, $v1, $batch1, 5, 'u_1', false, 'purchase', 'cfg_model_v1', [
            'status' => AiVisibilityRun::STATUS_FAILED,
            'search_call_count' => 0,
            'error_message' => '网关连接超时',
        ]);
        $this->seedCohortRun($this->projectA, $v1, $batch1, 6, 'u_2', false, 'comparison', 'cfg_model_v1', [
            'status' => AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED,
            'search_call_count' => 0,
            'error_message' => '供应商结果待核对',
        ]);
        $this->seedCohortRun($this->projectA, $v1, $batch1, 7, 'u_1', false, 'purchase', 'cfg_model_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 0,
            'answer_text' => '未执行联网搜索的参数记忆回答（即使含青松智造也不进联网分母）。',
        ]);
        $this->seedCohortRun($this->projectA, $v1, $batch1, 8, 'u_2', false, 'comparison', 'cfg_model_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => '   ',
        ]);

        // 第二个问集版本 v2（同一配置 cfg_model_v1）：2 条合格联网回答，但品牌与竞品均 0 命中 → SOV 必须为 null！
        $v2 = $this->createCohortVersion($this->projectA, '核心选型问集', 2, [
            ['key' => 'u_zero', 'question' => '车间上 MES 前如何整理 BOM 主数据？', 'branded' => false, 'tier' => 'research'],
        ]);
        $this->seedCohortRun($this->projectA, $v2, 'batch-v2-zero', 0, 'u_zero', false, 'research', 'cfg_model_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => '建议先统一物料编码与工艺路线标准，不绑定特定厂商。',
        ]);
        $this->seedCohortRun($this->projectA, $v2, 'batch-v2-zero', 1, 'u_zero', false, 'research', 'cfg_model_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => 'BOM 准确率达到 98% 以上再导入执行层更稳妥。',
        ]);

        // 同一问集 v1 但切换模型配置 cfg_model_v2：必须独立成组，绝不与 cfg_model_v1 混算！
        $this->seedCohortRun($this->projectA, $v1, 'batch-v1-cfg2', 0, 'u_1', false, 'purchase', 'cfg_model_v2', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => '新模型仅提及白桦制造。',
        ]);

        $resp = $this->forTenant($this->tenantA)
            ->getJson('/api/v1/visibility/sov-summary?project_id='.$this->projectA->id)
            ->assertOk();

        $cohorts = collect($resp->json('data.cohorts'));
        // 严格切出 3 个同口径组：(v1, cfg_model_v1)、(v2, cfg_model_v1)、(v1, cfg_model_v2)
        $this->assertCount(3, $cohorts);

        $mainCohort = $cohorts->firstWhere('cohort_key', $v1->id.':cfg_model_v1');
        $this->assertNotNull($mainCohort);

        // branded 分层：1 条合格，本品牌重复 10 次仍只计 1 次命中，mention_rate = 1.0，SOV = 1.0。
        $branded = $mainCohort['strata']['branded'];
        $this->assertSame(1, $branded['denominator']['qualified_completed_count']);
        $brandInBranded = collect($branded['sov']['entities'])->firstWhere('entity_key', 'brand');
        $this->assertSame(1, $brandInBranded['mentioned_runs_count']);
        $this->assertEquals(1.0, $brandInBranded['mention_rate']);
        $this->assertEquals(1.0, $brandInBranded['sov']);

        // unbranded 分层：计划 8，合格 4，失败 1，未知 1，未搜索 1，空回答 1。
        $unbranded = $mainCohort['strata']['unbranded'];
        $this->assertSame(8, $unbranded['denominator']['planned_count']);
        $this->assertSame(4, $unbranded['denominator']['qualified_completed_count']);
        $this->assertSame(1, $unbranded['denominator']['failed_count']);
        $this->assertSame(1, $unbranded['denominator']['unknown_count']);
        $this->assertSame(1, $unbranded['denominator']['no_search_count']);
        $this->assertSame(1, $unbranded['denominator']['empty_answer_count']);
        $this->assertSame(4, $unbranded['denominator']['missing_count']);
        $this->assertEquals(0.5, $unbranded['denominator']['coverage_rate']);

        // unbranded 命中：青松智造 2（其中 1 条仅靠短词 QS 命中，标记待核查）+ 云杉ERP 2 + 白桦制造 1 = 总命中 5。
        $this->assertSame(5, $unbranded['sov']['total_entity_mentions']);
        $uEntities = collect($unbranded['sov']['entities'])->keyBy('entity_key');

        $this->assertSame(2, $uEntities['brand']['mentioned_runs_count']);
        $this->assertEquals(0.5, $uEntities['brand']['mention_rate']);
        $this->assertEquals(0.4, $uEntities['brand']['sov']);
        $this->assertSame(1, $uEntities['brand']['ambiguous_mentions_count']);
        $this->assertTrue($uEntities['brand']['has_ambiguity_warning']);

        $this->assertSame(2, $uEntities['comp_yunshan']['mentioned_runs_count']);
        $this->assertEquals(0.5, $uEntities['comp_yunshan']['mention_rate']);
        $this->assertEquals(0.4, $uEntities['comp_yunshan']['sov']);

        $this->assertSame(1, $uEntities['comp_baihua']['mentioned_runs_count']);
        $this->assertEquals(0.25, $uEntities['comp_baihua']['mention_rate']);
        $this->assertEquals(0.2, $uEntities['comp_baihua']['sov']);

        // 零命中分母（v2）：total_entity_mentions = 0，SOV 必须返回严格 null（绝不是 0 或 0.0）！
        $zeroCohort = $cohorts->firstWhere('cohort_key', $v2->id.':cfg_model_v1');
        $this->assertNotNull($zeroCohort);
        $zeroUnbranded = $zeroCohort['strata']['unbranded'];
        $this->assertSame(2, $zeroUnbranded['denominator']['qualified_completed_count']);
        $this->assertSame(0, $zeroUnbranded['sov']['total_entity_mentions']);
        foreach ($zeroUnbranded['sov']['entities'] as $zeroEntityRow) {
            $this->assertSame(0, $zeroEntityRow['mentioned_runs_count']);
            $this->assertEquals(0.0, $zeroEntityRow['mention_rate']);
            $this->assertNull($zeroEntityRow['sov']);
        }

        // 支持按单批 batch_id 精确查看。
        $singleBatchResp = $this->forTenant($this->tenantA)
            ->getJson('/api/v1/visibility/sov-summary?project_id='.$this->projectA->id.'&batch_id=batch-v1-cfg2')
            ->assertOk()
            ->assertJsonPath('data.filtered_batch_id', 'batch-v1-cfg2')
            ->assertJsonCount(1, 'data.cohorts');
        $this->assertSame(1, $singleBatchResp->json('data.cohorts.0.strata.unbranded.sov.total_entity_mentions'));

        Http::assertNothingSent();
    }

    public function test_citations_strictly_separate_from_retrieval_preserve_query_params_build_opportunities_and_isolate_tenants(): void
    {
        Sanctum::actingAs($this->adminA, ['*']);

        $this->forTenant($this->tenantA)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $this->projectA->id,
            'confirmed' => true,
            'brand_name' => '青松智造',
            'brand_aliases' => ['QingSongMES'],
            'brand_domains' => ['qingsong.example.com'],
            'competitors' => [
                ['key' => 'comp_yunshan', 'name' => '云杉ERP', 'aliases' => ['YunShan'], 'domains' => ['yunshan.example.com']],
            ],
        ])->assertOk();

        $v1 = $this->createCohortVersion($this->projectA, '信源挖掘验证问集', 1, [
            ['key' => 'u_arch', 'question' => '离散制造 MES 如何实现离线报工？', 'branded' => false, 'tier' => 'research'],
            ['key' => 'u_pick', 'question' => '2026 年中小型制造企业 MES 推荐哪家？', 'branded' => false, 'tier' => 'purchase'],
            ['key' => 'u_comp', 'question' => '车间执行系统与 ERP 生产模块怎么选？', 'branded' => false, 'tier' => 'comparison'],
        ]);

        // Run 1：显式 URL 指向确认官方子域名（保留 query 参数，同回答重复 fragment 只算 1 次）。
        $run1 = $this->seedCohortRun($this->projectA, $v1, 'batch-cit-1', 0, 'u_arch', false, 'research', 'cfg_cit_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => '青松智造支持边缘网关缓存，详见官方文档 https://docs.qingsong.example.com/guide?id=101&edition=pro 。',
        ]);
        $this->attachSource($run1, 1, 'https://docs.qingsong.example.com/guide?id=101&edition=pro#part1', '青松边缘网关指南', '断网期间本地缓存工序报工');
        $this->attachSource($run1, 2, 'https://docs.qingsong.example.com/guide?id=101&edition=pro#part2', '青松边缘网关指南2', '重复锚点不应重复计数');
        $this->attachSource($run1, 3, 'https://industry.example.com/article?id=10', '工业软件年度观察 A', '行业全景评测第 10 期');

        // Run 2：正文中仅有孤立 [1] 角标（无显式 URL、无结构化区间锚点），即使 sources[0] 为本品牌域名且 citation_key=[1]，
        // 也严禁臆造计入正文引用，必须标记为 unverifiable！且本回答未提青松智造，仅提云杉ERP。
        $run2 = $this->seedCohortRun($this->projectA, $v1, 'batch-cit-1', 1, 'u_pick', false, 'purchase', 'cfg_cit_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 2,
            'answer_text' => '根据公开评测报告 [1] 显示，云杉ERP在财务车间一体化场景较为常见。',
        ]);
        $this->attachSource($run2, 1, 'https://qingsong.example.com/case?id=99', '青松客户案例', '孤立编号不得乱映射为正文引用');
        $this->attachSource($run2, 2, 'https://industry.example.com/article?id=10', '工业软件年度观察 A', '评测样本第 10 期');
        $this->attachSource($run2, 3, 'https://industry.example.com/article?id=20', '工业软件年度观察 B', '不同 query 参数页面第 20 期');

        // Run 3：正文显式引用第三方评测（?id=20）与竞品官网，未提本品牌 → 可判定且本品牌正文未引用。
        $run3 = $this->seedCohortRun($this->projectA, $v1, 'batch-cit-1', 2, 'u_comp', false, 'comparison', 'cfg_cit_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => '对比评测可查阅 https://industry.example.com/article?id=20 ，厂商参数见云杉ERP官网 https://yunshan.example.com/mes?tab=spec 。',
        ]);
        $this->attachSource($run3, 1, 'https://industry.example.com/article?id=20', '工业软件年度观察 B', 'ERP 与 MES 边界对比');
        $this->attachSource($run3, 2, 'https://yunshan.example.com/mes?tab=spec', '云杉车间模块规格', '竞品官方规格表');

        // Run 4：上游提供结构化引文字符区间锚点（start_index / end_index）→ 合法判定为正文引用。
        $run4 = $this->seedCohortRun($this->projectA, $v1, 'batch-cit-1', 3, 'u_arch', false, 'research', 'cfg_cit_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => '青松智造终端支持扫码离线校验。',
        ]);
        $this->attachSource(
            $run4,
            1,
            'https://qingsong.example.com/offline?v=2',
            '离线扫码白皮书',
            '结构化引文区间对齐示例',
            ['start_index' => 0, 'end_index' => 12],
        );

        // 注入跨项目与跨工作区哨兵数据（含交叉污染行），验证 0 泄漏。
        $otherProjectV1 = $this->createCohortVersion($this->projectA2, '另一项目问集', 1, [
            ['key' => 'p2_u1', 'question' => '冷链物流系统哪家好？', 'branded' => false, 'tier' => 'purchase'],
        ]);
        $otherProjectRun = $this->seedCohortRun($this->projectA2, $otherProjectV1, 'batch-other-proj', 0, 'p2_u1', false, 'purchase', 'cfg_cit_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => '红杉物流哨兵 https://sentinel-other-project.example.com/leak?x=1',
        ]);
        $this->attachSource($otherProjectRun, 1, 'https://sentinel-other-project.example.com/leak?x=1', '同租户跨项目哨兵', '绝不能出现在项目A结果中');

        $foreignTenant = Tenant::query()->create([
            'name' => '外部工作区哨兵',
            'subdomain' => 'sov-foreign-sentinel',
            'plan' => 'basic',
            'status' => 'active',
        ]);
        $foreignAdmin = User::factory()->create(['tenant_id' => $foreignTenant->id, 'role' => 'admin']);
        TenantContext::set($foreignTenant);
        $foreignProject = Project::query()->create([
            'owner_id' => $foreignAdmin->id,
            'name' => '外部工作区项目',
            'brand_name' => '外部品牌哨兵',
        ]);
        TenantContext::forget();
        $foreignVersion = $this->createCohortVersion($foreignProject, '外部问集', 1, [
            ['key' => 'f_u1', 'question' => '外部绝密问题哨兵', 'branded' => false, 'tier' => 'purchase'],
        ]);
        $foreignRun = $this->seedCohortRun($foreignProject, $foreignVersion, 'batch-foreign', 0, 'f_u1', false, 'purchase', 'cfg_cit_v1', [
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'search_call_count' => 1,
            'answer_text' => '外部回答哨兵 https://sentinel-foreign-tenant.example.com/secret?token=9',
        ]);
        $this->attachSource($foreignRun, 1, 'https://sentinel-foreign-tenant.example.com/secret?token=9', '外租户哨兵', '外租户数据');

        // 额外构造两条异常交叉污染信源行（本地 run 挂外租户 tenant_id；外部 run 挂本地 tenant_id），均须被双表隔离拦截。
        AiVisibilitySource::withoutGlobalScopes()->create([
            'tenant_id' => $foreignTenant->id,
            'run_id' => $run1->id,
            'url' => 'https://sentinel-cross-source-foreign-tid.example.com/leak',
            'domain' => 'sentinel-cross-source-foreign-tid.example.com',
            'rank' => 99,
        ]);
        AiVisibilitySource::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'run_id' => $foreignRun->id,
            'url' => 'https://sentinel-cross-source-foreign-run.example.com/leak',
            'domain' => 'sentinel-cross-source-foreign-run.example.com',
            'rank' => 99,
        ]);

        $response = $this->forTenant($this->tenantA)
            ->getJson('/api/v1/visibility/sov-summary?project_id='.$this->projectA->id)
            ->assertOk();

        $rawBody = $response->getContent();
        $this->assertStringNotContainsString('sentinel-other-project.example.com', $rawBody);
        $this->assertStringNotContainsString('sentinel-foreign-tenant.example.com', $rawBody);
        $this->assertStringNotContainsString('sentinel-cross-source-foreign-tid.example.com', $rawBody);
        $this->assertStringNotContainsString('sentinel-cross-source-foreign-run.example.com', $rawBody);
        $this->assertStringNotContainsString('外部绝密问题哨兵', $rawBody);
        $this->assertStringNotContainsString('冷链物流系统哪家好', $rawBody);

        $unbranded = $response->json('data.cohorts.0.strata.unbranded');
        $citations = $unbranded['citations'];

        // 4 条合格回答中：Run 2（孤立 [1]）标为 unverifiable，其余 3 条可判定；本品牌命中 Run 1 与 Run 4 共 2 条（2/3 = 0.6667）。
        $this->assertSame(4, $citations['qualified_runs_count']);
        $this->assertSame(3, $citations['verifiable_runs_count']);
        $this->assertSame(1, $citations['unverifiable_runs_count']);
        $this->assertSame(1, $citations['unverifiable_breakdown']['orphan_markers_count']);
        $this->assertTrue($citations['brand_domains_confirmed']);
        $this->assertSame(2, $citations['brand_cited_runs_count']);
        $this->assertEquals(0.6667, $citations['brand_answer_citation_rate']);

        // Run 1 + Run 2 + Run 4 的检索参考均含本品牌域名 → brand_retrieval_runs_count = 3。
        $this->assertSame(3, $citations['brand_retrieval_runs_count']);
        $this->assertEquals(0.75, $citations['brand_retrieval_rate']);

        // URL 榜：严格保留 query 参数（?id=10 与 ?id=20 独立统计），孤立 [1] 的 case?id=99 正文引用数必须为 0！
        $urlsByKey = collect($unbranded['sources']['urls'])->keyBy('url');

        $this->assertArrayHasKey('https://docs.qingsong.example.com/guide?id=101&edition=pro', $urlsByKey);
        $brandDocUrl = $urlsByKey['https://docs.qingsong.example.com/guide?id=101&edition=pro'];
        $this->assertSame('brand', $brandDocUrl['ownership']);
        $this->assertSame(1, $brandDocUrl['retrieval_run_count']);
        $this->assertSame(1, $brandDocUrl['answer_citation_run_count']);

        $this->assertArrayHasKey('https://qingsong.example.com/case?id=99', $urlsByKey);
        $orphanBrandSource = $urlsByKey['https://qingsong.example.com/case?id=99'];
        $this->assertSame(1, $orphanBrandSource['retrieval_run_count']);
        $this->assertSame(0, $orphanBrandSource['answer_citation_run_count']);

        $this->assertArrayHasKey('https://industry.example.com/article?id=10', $urlsByKey);
        $this->assertArrayHasKey('https://industry.example.com/article?id=20', $urlsByKey);
        $this->assertSame(2, $urlsByKey['https://industry.example.com/article?id=10']['retrieval_run_count']);
        $this->assertSame(0, $urlsByKey['https://industry.example.com/article?id=10']['answer_citation_run_count']);
        $this->assertSame(2, $urlsByKey['https://industry.example.com/article?id=20']['retrieval_run_count']);
        $this->assertSame(1, $urlsByKey['https://industry.example.com/article?id=20']['answer_citation_run_count']);

        $this->assertSame('competitor', $urlsByKey['https://yunshan.example.com/mes?tab=spec']['ownership']);
        $this->assertSame('云杉ERP', $urlsByKey['https://yunshan.example.com/mes?tab=spec']['owner_name']);

        // Host 榜：Run 2 内同时出现 industry.example.com 的 ?id=10 与 ?id=20，按不同回答去重后只计 3 条回答（Run 1、Run 2、Run 3），绝不是 4！
        $hostsByKey = collect($unbranded['sources']['hosts'])->keyBy('host');
        $industryHost = $hostsByKey['industry.example.com'];
        $this->assertSame('third_party', $industryHost['ownership']);
        $this->assertSame(2, $industryHost['unique_url_count']);
        $this->assertSame(3, $industryHost['retrieval_run_count']);
        $this->assertSame(1, $industryHost['answer_citation_run_count']);
        $this->assertCount(3, $industryHost['covered_questions']);

        // 机会清单：锁定本品牌缺席的非品牌回答（Run 2 与 Run 3）中高频出现的第三方信源 industry.example.com，不伪造权威分数。
        $opportunities = $response->json('data.cohorts.0.opportunities');
        $this->assertSame('ready', $opportunities['status']);
        $this->assertCount(1, $opportunities['items']);
        $opp = $opportunities['items'][0];
        $this->assertSame('industry.example.com', $opp['host']);
        $this->assertNull($opp['authority_score']);
        $this->assertSame(2, $opp['gap_run_count']);
        $this->assertSame(3, $opp['cohort_total_run_count']);
        $this->assertSame(['云杉ERP'], $opp['competitors_present']);
        $this->assertCount(2, $opp['target_questions']);
        $this->assertNotEmpty($opp['evidence_runs']);

        // 验证真实 Blade 面板按内容哈希挂载独立模块 /geo-visibility-sov.js。
        $renderedView = view('visibility', ['cspNonce' => 'test-sov-nonce'])->render();
        $expectedHash = hash_file('sha256', public_path('geo-visibility-sov.js'));
        $this->assertStringContainsString('/geo-visibility-sov.js?v='.$expectedHash, $renderedView);
        $this->assertStringContainsString('id="entityConfigPanel"', $renderedView);
        $this->assertStringContainsString('id="sovCitationPanel"', $renderedView);

        Http::assertNothingSent();
    }

    /**
     * @param  list<array{key: string, question: string, branded: bool, tier: string}>  $items
     */
    private function createCohortVersion(
        Project $project,
        string $name,
        int $versionNumber,
        array $items,
    ): AiVisibilityQuestionSetVersion {
        TenantContext::set(Tenant::query()->findOrFail($project->tenant_id));
        try {
            $set = \App\Models\AiVisibilityQuestionSet::query()->firstOrCreate(
                [
                    'tenant_id' => $project->tenant_id,
                    'project_id' => $project->id,
                    'name' => $name,
                ],
                [
                    'created_by' => $project->owner_id,
                    'updated_by' => $project->owner_id,
                    'locale' => 'zh-CN',
                    'latest_version_number' => $versionNumber,
                    'status' => \App\Models\AiVisibilityQuestionSet::STATUS_ACTIVE,
                ],
            );

            $brandedCount = count(array_filter($items, static fn (array $it): bool => $it['branded']));
            $version = AiVisibilityQuestionSetVersion::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'question_set_id' => $set->id,
                'version_number' => $versionNumber,
                'locale' => 'zh-CN',
                'question_count' => count($items),
                'branded_count' => $brandedCount,
                'unbranded_count' => count($items) - $brandedCount,
                'content_hash' => hash('sha256', $name.':'.$versionNumber.':'.json_encode($items)),
                'change_summary' => '测试版本 v'.$versionNumber,
                'created_by' => $project->owner_id,
            ]);

            foreach (array_values($items) as $idx => $item) {
                \App\Models\AiVisibilityQuestionSetItem::query()->create([
                    'tenant_id' => $project->tenant_id,
                    'project_id' => $project->id,
                    'question_set_id' => $set->id,
                    'question_set_version_id' => $version->id,
                    'sort_order' => $idx,
                    'item_key' => $item['key'],
                    'question' => $item['question'],
                    'is_branded' => $item['branded'],
                    'intent_tier' => $item['tier'],
                    'priority' => 'P0',
                ]);
            }

            $set->update([
                'current_version_id' => $version->id,
                'latest_version_number' => $versionNumber,
            ]);

            return $version;
        } finally {
            TenantContext::forget();
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function seedCohortRun(
        Project $project,
        AiVisibilityQuestionSetVersion $version,
        string $batchId,
        int $questionIndex,
        string $itemKey,
        bool $isBranded,
        string $intentTier,
        string $configVersion,
        array $attributes,
    ): AiVisibilityRun {
        TenantContext::set(Tenant::query()->findOrFail($project->tenant_id));
        try {
            $questionText = $version->items()->where('item_key', $itemKey)->value('question')
                ?? ('监测问题 '.$itemKey);

            return AiVisibilityRun::query()->create(array_merge([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'user_id' => $project->owner_id,
                'batch_id' => $batchId ?: (string) Str::uuid(),
                'question_index' => $questionIndex,
                'question' => $questionText,
                'question_set_id' => $version->question_set_id,
                'question_set_version_id' => $version->id,
                'question_item_key' => $itemKey,
                'intent_tier' => $intentTier,
                'is_branded' => $isBranded,
                'sample_no' => 1,
                'planned_samples' => 1,
                'locale' => 'zh-CN',
                'config_version' => $configVersion,
                'provider' => 'volces',
                'model' => 'doubao-seed-sov-test',
                'status' => AiVisibilityRun::STATUS_COMPLETED,
                'search_call_count' => 1,
                'prompt_tokens' => 100,
                'completion_tokens' => 50,
                'metadata' => ['usage_available' => true],
                'completed_at' => now(),
            ], $attributes));
        } finally {
            TenantContext::forget();
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function attachSource(
        AiVisibilityRun $run,
        int $rank,
        string $url,
        string $title,
        string $snippet,
        array $metadata = [],
    ): AiVisibilitySource {
        TenantContext::set(Tenant::query()->findOrFail($run->tenant_id));
        try {
            return AiVisibilitySource::query()->create([
                'tenant_id' => $run->tenant_id,
                'run_id' => $run->id,
                'source_type' => 'url_citation',
                'citation_key' => '['.$rank.']',
                'title' => $title,
                'url' => $url,
                'domain' => strtolower((string) parse_url($url, PHP_URL_HOST)),
                'site_name' => $title,
                'snippet' => $snippet,
                'summary' => $snippet,
                'rank' => $rank,
                'metadata' => $metadata === [] ? null : $metadata,
            ]);
        } finally {
            TenantContext::forget();
        }
    }

    private function forTenant(Tenant $tenant): self
    {
        return $this
            ->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain);
    }
}
