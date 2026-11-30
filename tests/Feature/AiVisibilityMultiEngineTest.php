<?php

namespace Tests\Feature;

use App\Contracts\Outbound\HostResolver;
use App\Contracts\Outbound\OutboundTransport;
use App\Jobs\RunAiVisibilityJob;
use App\Models\AiVisibilityRun;
use App\Models\ModelCallLog;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\TenantAiKey;
use App\Models\User;
use App\Services\Geo\AiVisibility\AiProviderEndpointPolicy;
use App\Services\Geo\AiVisibility\AiVisibilityService;
use App\Services\Geo\AiVisibility\VisibilityAdapterRegistry;
use App\Services\Geo\AiVisibility\VisibilityConnectionTarget;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\ResolvedOutboundTarget;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * GEO-01 多引擎 AI 可见性监测一期（BYOK）特征测试。
 *
 * 全程使用离线假 DNS 与假 OutboundTransport（0 次真实公网请求），覆盖：
 *  1. volces / dashscope / openai 三个官方 Responses + web_search 适配器契约；
 *  2. 检索参考（web_search_call.action.sources）与正文引用（annotations/url_citation）严格分离；
 *  3. 跨供应商主机白名单隔离（百炼 Key 发往方舟/OpenAI 主机等均 0 外发请求拒绝）；
 *  4. 连接 CRUD、旧 slot=visibility 共存、显式探针测试、改 Key/模型/地址/停用/删除后的排队任务前置拦截；
 *  5. 多引擎同对比组故障隔离、GET /responses/{id} 未知恢复（0 重复 POST）、未触发搜索诚实失败；
 *  6. 每日调用硬上限（含 reconciliation_required 未知尝试计入当日预算）与跨租户严格隔离。
 */
class AiVisibilityMultiEngineTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $fixedNow;

    private object $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixedNow = CarbonImmutable::parse('2026-11-30T10:00:00+08:00')->startOfSecond();
        Carbon::setTestNow($this->fixedNow);
        CarbonImmutable::setTestNow($this->fixedNow);

        config([
            'app.tenant_domain' => 'geo.example.test',
            'geo.visibility_panel_enabled' => true,
            'geo.visibility_run_claim_required' => false,
            'geo.visibility.daily_max_calls' => 200,
            'geo.visibility.max_engines_per_batch' => 4,
            'geo.visibility.allowed_hosts' => ['ark.example.test'],
            'geo.visibility.provider_allowed_hosts' => [
                'volces' => ['ark.example.test', 'ark.cn-beijing.volces.com'],
                'dashscope' => [
                    'dashscope.example.test',
                    'dashscope.aliyuncs.com',
                    'dashscope-intl.aliyuncs.com',
                    '*.cn-beijing.maas.aliyuncs.com',
                    '*.ap-southeast-1.maas.aliyuncs.com',
                    '*.cn-hongkong.maas.aliyuncs.com',
                    '*.us-east-1.maas.aliyuncs.com',
                    '*.eu-central-1.maas.aliyuncs.com',
                    '*.ap-northeast-1.maas.aliyuncs.com',
                ],
                'openai' => ['openai.example.test', 'api.openai.com'],
            ],
        ]);

        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });

        $this->installProgrammableTransport();
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_default_provider_endpoint_policies_enforce_strict_official_https_hosts(): void
    {
        $registry = $this->app->make(VisibilityAdapterRegistry::class);

        $dashscopePolicy = $registry->forProvider('dashscope')->endpointPolicy();
        $this->assertTrue($this->policyAllows($dashscopePolicy, 'https://dashscope.aliyuncs.com/compatible-mode/v1/responses'));
        $this->assertTrue($this->policyAllows($dashscopePolicy, 'https://dashscope-intl.aliyuncs.com/api/v2/apps/protocols/compatible-mode/v1/responses'));
        $this->assertTrue($this->policyAllows($dashscopePolicy, 'https://ws.cn-beijing.maas.aliyuncs.com/compatible-mode/v1/responses'));
        $this->assertTrue($this->policyAllows($dashscopePolicy, 'https://ws.ap-southeast-1.maas.aliyuncs.com/compatible-mode/v1/responses'));
        $this->assertTrue($this->policyAllows($dashscopePolicy, 'https://ws.cn-hongkong.maas.aliyuncs.com/compatible-mode/v1/responses'));
        $this->assertTrue($this->policyAllows($dashscopePolicy, 'https://ws.us-east-1.maas.aliyuncs.com/compatible-mode/v1/responses'));
        $this->assertTrue($this->policyAllows($dashscopePolicy, 'https://ws.eu-central-1.maas.aliyuncs.com/compatible-mode/v1/responses'));
        $this->assertTrue($this->policyAllows($dashscopePolicy, 'https://ws.ap-northeast-1.maas.aliyuncs.com/compatible-mode/v1/responses'));

        // Wildcard *.cn-beijing.maas.aliyuncs.com must reject bare suffix without subdomain label and non-HTTPS.
        $this->assertFalse($this->policyAllows(new AiProviderEndpointPolicy(['*.cn-beijing.maas.aliyuncs.com']), 'https://cn-beijing.maas.aliyuncs.com/v1/responses'));
        $this->assertFalse($this->policyAllows($dashscopePolicy, 'http://dashscope.aliyuncs.com/compatible-mode/v1/responses'));
        $this->assertFalse($this->policyAllows($dashscopePolicy, 'https://api.openai.com/v1/responses'));
        $this->assertFalse($this->policyAllows($dashscopePolicy, 'https://ark.cn-beijing.volces.com/api/v3/responses'));

        $openAiPolicy = $registry->forProvider('openai')->endpointPolicy();
        $this->assertTrue($this->policyAllows($openAiPolicy, 'https://api.openai.com/v1/responses'));
        $this->assertFalse($this->policyAllows($openAiPolicy, 'https://dashscope.aliyuncs.com/compatible-mode/v1/responses'));
        $this->assertFalse($this->policyAllows($openAiPolicy, 'https://ark.cn-beijing.volces.com/api/v3/responses'));

        $volcesPolicy = $registry->forProvider('volces')->endpointPolicy();
        $this->assertTrue($this->policyAllows($volcesPolicy, 'https://ark.cn-beijing.volces.com/api/v3/responses'));
        $this->assertFalse($this->policyAllows($volcesPolicy, 'https://dashscope.aliyuncs.com/compatible-mode/v1/responses'));
        $this->assertFalse($this->policyAllows($volcesPolicy, 'https://api.openai.com/v1/responses'));
    }

    public static function crossProviderHostMatrix(): array
    {
        return [
            'dashscope key to volces host' => ['dashscope', 'https://ark.cn-beijing.volces.com/api/v3', 'qwen3-max'],
            'dashscope key to openai host' => ['dashscope', 'https://api.openai.com/v1', 'qwen3-max'],
            'openai key to dashscope host' => ['openai', 'https://dashscope.aliyuncs.com/compatible-mode/v1', 'gpt-4.1-mini'],
            'openai key to volces host' => ['openai', 'https://ark.cn-beijing.volces.com/api/v3', 'gpt-4.1-mini'],
            'volces key to dashscope host' => ['volces', 'https://dashscope.aliyuncs.com/compatible-mode/v1', 'doubao-seed-2-0-lite'],
            'volces key to openai host' => ['volces', 'https://api.openai.com/v1', 'doubao-seed-2-0-lite'],
            'dashscope non-https http scheme' => ['dashscope', 'http://dashscope.aliyuncs.com/compatible-mode/v1', 'qwen3-max'],
        ];
    }

    #[DataProvider('crossProviderHostMatrix')]
    public function test_cross_provider_host_is_rejected_at_api_and_adapter_with_zero_outbound_requests(
        string $provider,
        string $crossProviderBaseUrl,
        string $model,
    ): void {
        [$tenant, $admin] = $this->createTenantAdmin('cross-host');
        Sanctum::actingAs($admin, ['*']);

        $this->forTenant($tenant)->postJson('/api/v1/visibility/connections', [
            'provider' => $provider,
            'label' => '跨供应商越权连接',
            'base_url' => $crossProviderBaseUrl,
            'model' => $model,
            'api_key' => 'sk-test-cross-provider-9999',
        ])->assertStatus(422);

        $adapter = $this->app->make(VisibilityAdapterRegistry::class)->forProvider($provider);
        $result = $adapter->ask(
            connection: new VisibilityConnectionTarget(
                tenantId: $tenant->id,
                connectionKey: 'conn:999',
                visibilityConnectionId: 999,
                provider: $provider,
                label: '直调越权目标',
                baseUrl: $crossProviderBaseUrl,
                model: $model,
                apiKey: 'sk-test-cross-provider-9999',
                credentialFingerprint: hash('sha256', 'sk-test-cross-provider-9999'),
                locale: 'zh-CN',
                region: null,
                protocolVersion: $adapter->defaultProtocolVersion(),
                revision: 1,
            ),
            question: '越权测试问题',
            taskId: 'visibility-cross-host-task',
            clientRequestId: 'visibility-cross-host-req',
        );

        $this->assertFalse($result->success);
        $this->assertSame('endpoint_blocked', $result->failureCategory);
        $this->assertSame([], $this->transport->requests, '跨供应商主机拒绝必须发送 0 次外发 HTTP 请求。');
    }

    public function test_three_official_adapters_preserve_sources_vs_citations_and_align_with_sov_service(): void
    {
        [$tenant, $admin, $project] = $this->createProjectFixture('three-adapters');
        Sanctum::actingAs($admin, ['*']);

        $volcesConn = $this->createConnectionViaApi($tenant, [
            'provider' => 'volces',
            'label' => '豆包监测引擎',
            'base_url' => 'https://ark.example.test/api/v3',
            'model' => 'doubao-seed-2-0-lite',
            'api_key' => 'sk-test-volces-key-1111',
        ]);
        $dashscopeConn = $this->createConnectionViaApi($tenant, [
            'provider' => 'dashscope',
            'label' => '通义千问联网引擎',
            'base_url' => 'https://dashscope.example.test/compatible-mode/v1',
            'model' => 'qwen3.5-plus',
            'api_key' => 'sk-test-dashscope-key-2222',
        ]);
        $openAiConn = $this->createConnectionViaApi($tenant, [
            'provider' => 'openai',
            'label' => 'OpenAI Responses 引擎',
            'base_url' => 'https://openai.example.test/v1',
            'model' => 'gpt-4.1-mini',
            'api_key' => 'sk-test-openai-key-3333',
        ]);

        $versionId = $this->createLockedQuestionSet($tenant, $project, [
            [
                'question' => '言及科技有哪些核心能力与客户案例？',
                'intent_tier' => 'purchase',
                'brand_type' => 'branded',
            ],
        ]);

        $this->forTenant($tenant)->postJson('/api/v1/visibility/runs', [
            'project_id' => $project->id,
            'question_set_version_id' => $versionId,
            'sample_count' => 1,
            'connection_ids' => [$volcesConn['selection_id'], $dashscopeConn['selection_id'], $openAiConn['selection_id']],
            'budget_confirmed' => true,
            'budget_max_runs' => 3,
        ])->assertStatus(202)
            ->assertJsonPath('cohort.engine_count', 3)
            ->assertJsonPath('question_count', 3);

        $this->assertCount(3, $this->transport->requests);

        // 1) 校验每个供应商发出的真实 Responses + web_search 请求体合同
        $byHost = [];
        foreach ($this->transport->requests as $req) {
            $host = parse_url($req['url'], PHP_URL_HOST);
            $byHost[$host] = $req;
        }

        $this->assertSame('https://ark.example.test/api/v3/responses', $byHost['ark.example.test']['url']);
        $this->assertSame('web_search', $byHost['ark.example.test']['body']['tools'][0]['type']);
        $this->assertTrue($byHost['ark.example.test']['body']['store']);
        $this->assertTrue($byHost['ark.example.test']['body']['stream']);

        $this->assertSame('https://dashscope.example.test/compatible-mode/v1/responses', $byHost['dashscope.example.test']['url']);
        $this->assertSame([['type' => 'web_search']], $byHost['dashscope.example.test']['body']['tools']);
        $this->assertTrue($byHost['dashscope.example.test']['body']['store']);
        $this->assertTrue($byHost['dashscope.example.test']['body']['stream']);

        $this->assertSame('https://openai.example.test/v1/responses', $byHost['openai.example.test']['url']);
        $this->assertSame([['type' => 'web_search']], $byHost['openai.example.test']['body']['tools']);
        $this->assertSame(['web_search_call.action.sources'], $byHost['openai.example.test']['body']['include']);
        $this->assertTrue($byHost['openai.example.test']['body']['store']);
        $this->assertTrue($byHost['openai.example.test']['body']['stream']);

        // 2) 校验百炼：web_search_call.action.sources 归为检索参考，绝不冒充正文引用；兼容 x_tools.web_search.count
        $dsRun = AiVisibilityRun::withoutGlobalScopes()
            ->where('visibility_connection_id', $dashscopeConn['id'])
            ->firstOrFail();
        $this->assertSame(AiVisibilityRun::STATUS_COMPLETED, $dsRun->status);
        $this->assertTrue((bool) $dsRun->search_performed);
        $this->assertSame('dashscope_responses_v1', $dsRun->protocol_version);
        $this->assertSame(2, $dsRun->search_call_count); // usage.x_tools.web_search.count = 2, observed = 1
        $this->assertSame(2, data_get($dsRun->metadata, 'usage_detail.x_tools_web_search_count'));
        $this->assertSame(1, data_get($dsRun->metadata, 'usage_detail.observed_web_search_calls'));
        $this->assertSame([], data_get($dsRun->metadata, 'answer_citations'));

        $dsDetail = $this->forTenant($tenant)->getJson('/api/v1/visibility/runs/'.$dsRun->id)
            ->assertOk();
        $dsDetail->assertJsonPath('data.answer_citations_present', false)
            ->assertJsonCount(0, 'data.answer_citations')
            ->assertJsonCount(2, 'data.sources')
            ->assertJsonPath('data.usage.x_tools_web_search_count', 2);

        // 3) 校验 OpenAI：检索参考 2 条 vs 正文锚点 url_citation 1 条严格分离，并与 GEO-02 SOV 引文挖掘无缝对齐
        $oaRun = AiVisibilityRun::withoutGlobalScopes()
            ->where('visibility_connection_id', $openAiConn['id'])
            ->firstOrFail();
        $this->assertSame(AiVisibilityRun::STATUS_COMPLETED, $oaRun->status);
        $this->assertTrue((bool) $oaRun->search_performed);
        $this->assertSame('openai_responses_v1', $oaRun->protocol_version);
        $this->assertTrue((bool) data_get($oaRun->metadata, 'structured_citations_supported'));
        $oaCitations = data_get($oaRun->metadata, 'answer_citations');
        $this->assertIsArray($oaCitations);
        $this->assertCount(1, $oaCitations);
        $this->assertSame('url_citation', $oaCitations[0]['type']);
        $this->assertSame('https://yanji.example.test/cases', $oaCitations[0]['url']);
        $this->assertIsInt($oaCitations[0]['start_index']);
        $this->assertIsInt($oaCitations[0]['end_index']);

        $oaDetail = $this->forTenant($tenant)->getJson('/api/v1/visibility/runs/'.$oaRun->id)
            ->assertOk();
        $oaDetail->assertJsonPath('data.answer_citations_present', true)
            ->assertJsonPath('data.structured_citations_supported', true)
            ->assertJsonCount(1, 'data.answer_citations')
            ->assertJsonCount(2, 'data.sources');

        // GEO-02 SOV 对 OpenAI 的单引擎 config_version 切片：url_citation 锚点计入可核验正文引用，检索参考未被引用的域名不冒充正文引用
        $sov = $this->forTenant($tenant)->getJson(sprintf(
            '/api/v1/visibility/sov-summary?project_id=%d&question_set_version_id=%d&config_version=%s',
            $project->id,
            $versionId,
            urlencode((string) $oaRun->config_version)
        ))->assertOk();

        $sov->assertJsonCount(1, 'data.cohorts')
            ->assertJsonPath('data.cohorts.0.question_set_version_id', $versionId)
            ->assertJsonPath('data.cohorts.0.config_version', (string) $oaRun->config_version)
            ->assertJsonPath('data.cohorts.0.denominator.qualified_completed_count', 1)
            ->assertJsonPath('data.cohorts.0.strata.branded.citations.verifiable_runs_count', 1)
            ->assertJsonPath('data.cohorts.0.strata.branded.citations.brand_cited_runs_count', 1)
            ->assertJsonPath('data.cohorts.0.strata.branded.citations.brand_retrieval_runs_count', 1);

        // 百炼此轮无正文引用标注时，检索参考 yanji.example.test 只进 brand_retrieval_runs_count(1)，绝不冒充 brand_cited_runs_count(0)
        $dsSov = $this->forTenant($tenant)->getJson(sprintf(
            '/api/v1/visibility/sov-summary?project_id=%d&question_set_version_id=%d&config_version=%s',
            $project->id,
            $versionId,
            urlencode((string) $dsRun->config_version)
        ))->assertOk();
        $dsSov->assertJsonCount(1, 'data.cohorts')
            ->assertJsonPath('data.cohorts.0.config_version', (string) $dsRun->config_version)
            ->assertJsonPath('data.cohorts.0.denominator.qualified_completed_count', 1)
            ->assertJsonPath('data.cohorts.0.strata.branded.citations.verifiable_runs_count', 0)
            ->assertJsonPath('data.cohorts.0.strata.branded.citations.brand_cited_runs_count', 0)
            ->assertJsonPath('data.cohorts.0.strata.branded.citations.brand_retrieval_runs_count', 1);
    }

    public function test_connection_crud_legacy_coexistence_explicit_probe_and_safe_secret_masking(): void
    {
        Log::spy();
        [$tenant, $admin] = $this->createTenantAdmin('conn-crud');
        TenantContext::set($tenant);
        TenantAiKey::query()->create([
            'slot' => 'visibility',
            'provider' => 'volces',
            'encrypted_key' => 'sk-test-legacy-slot-7788',
            'is_active' => true,
            'metadata' => [
                'base_url' => 'https://ark.example.test/api/v3',
                'model' => 'doubao-legacy-model',
            ],
        ]);
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);

        // 新增百炼连接不会自动发起付费探针
        $created = $this->forTenant($tenant)->postJson('/api/v1/visibility/connections', [
            'provider' => 'dashscope',
            'label' => '通义连接 A',
            'base_url' => 'https://dashscope.example.test/compatible-mode/v1',
            'model' => 'qwen3.5-plus',
            'api_key' => 'sk-test-dashscope-secret-4321',
            'is_active' => false,
        ])->assertStatus(201);

        $this->assertSame([], $this->transport->requests, '新增连接不得自动发起付费探针请求。');
        $created->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.key_preview', 'sk-...4321')
            ->assertJsonPath('data.masked_key', 'sk-...4321');
        $this->assertStringNotContainsString('sk-test-dashscope-secret-4321', $created->getContent());

        $rawConnId = (int) $created->json('data.id');

        // 列表同时返回新建连接与旧 slot=visibility 兼容连接，且全部脱敏
        $list = $this->forTenant($tenant)->getJson('/api/v1/visibility/connections')->assertOk();
        $this->assertStringNotContainsString('sk-test-dashscope-secret-4321', $list->getContent());
        $this->assertStringNotContainsString('sk-test-legacy-slot-7788', $list->getContent());
        $selectionIds = array_column($list->json('data'), 'selection_id');
        $this->assertContains((string) $rawConnId, $selectionIds);
        $this->assertContains('legacy:visibility', $selectionIds);

        // PATCH 改 base_url 但不重填 api_key 必须 422 拒绝（禁止跨地址沿用旧 Key）
        $this->forTenant($tenant)->patchJson('/api/v1/visibility/connections/'.$rawConnId, [
            'base_url' => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
        ])->assertStatus(422);

        // PATCH 改模型与启用状态递增 revision
        $patched = $this->forTenant($tenant)->patchJson('/api/v1/visibility/connections/'.$rawConnId, [
            'model' => 'qwen3-max',
            'is_active' => true,
        ])->assertOk();
        $patched->assertJsonPath('data.revision', 2)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.model', 'qwen3-max');

        // 显式探针测试记录 ModelCallLog，更新 last_test_status
        $probe = $this->forTenant($tenant)->postJson('/api/v1/visibility/connections/'.$rawConnId.'/test')
            ->assertOk();
        $probe->assertJsonPath('success', true)
            ->assertJsonPath('connection.last_test_status', 'passed');
        $this->assertCount(1, $this->transport->requests);
        $this->assertSame(
            1,
            ModelCallLog::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'completed')
                ->count()
        );

        // 探针流中断落 reconciliation_required 时返回 503，绝不自动重发第二次请求
        $this->transport->interruptHosts['dashscope.example.test'] = true;
        $unknownProbe = $this->forTenant($tenant)->postJson('/api/v1/visibility/connections/'.$rawConnId.'/test')
            ->assertStatus(503);
        $unknownProbe->assertJsonPath('pending_reconciliation', true)
            ->assertJsonPath('connection.last_test_status', 'unknown');
        $this->assertCount(2, $this->transport->requests, '探针结果未知时绝不能自动重试第二次 POST。');
    }

    public static function connectionMutationsAfterEnqueue(): array
    {
        return [
            'rotate api key' => ['api_key'],
            'change model' => ['model'],
            'change base url with fresh key' => ['base_url'],
            'disable connection' => ['disable'],
            'delete connection' => ['delete'],
        ];
    }

    #[DataProvider('connectionMutationsAfterEnqueue')]
    public function test_queued_run_aborts_with_zero_outbound_requests_when_connection_changes(string $mutation): void
    {
        [$tenant, $admin, $project] = $this->createProjectFixture('snapshot-'.str_replace('_', '-', $mutation));
        Sanctum::actingAs($admin, ['*']);

        $conn = $this->createConnectionViaApi($tenant, [
            'provider' => 'openai',
            'label' => 'OpenAI 快照连接',
            'base_url' => 'https://openai.example.test/v1',
            'model' => 'gpt-4.1-mini',
            'api_key' => 'sk-test-snapshot-orig-1010',
        ]);
        $rawId = (int) $conn['id'];

        Queue::fake([RunAiVisibilityJob::class]);

        $this->forTenant($tenant)->postJson('/api/v1/visibility/runs', [
            'project_id' => $project->id,
            'questions' => ['入队后变更连接的测试问题？'],
            'connection_ids' => [$conn['selection_id']],
        ])->assertStatus(202);

        $run = AiVisibilityRun::withoutGlobalScopes()->firstOrFail();
        $rawSnapshot = (string) DB::table('ai_visibility_runs')->where('id', $run->id)->value('model_connection_snapshot');
        $this->assertStringNotContainsString('sk-test-snapshot-orig-1010', $rawSnapshot);
        $this->assertStringNotContainsString('openai.example.test', $rawSnapshot);

        if ($mutation === 'api_key') {
            $this->forTenant($tenant)->patchJson('/api/v1/visibility/connections/'.$rawId, [
                'api_key' => 'sk-test-snapshot-rotated-2020',
            ])->assertOk();
        } elseif ($mutation === 'model') {
            $this->forTenant($tenant)->patchJson('/api/v1/visibility/connections/'.$rawId, [
                'model' => 'gpt-4.1',
            ])->assertOk();
        } elseif ($mutation === 'base_url') {
            $this->forTenant($tenant)->patchJson('/api/v1/visibility/connections/'.$rawId, [
                'base_url' => 'https://api.openai.com/v1',
                'api_key' => 'sk-test-snapshot-rotated-2020',
            ])->assertOk();
        } elseif ($mutation === 'disable') {
            $this->forTenant($tenant)->patchJson('/api/v1/visibility/connections/'.$rawId, [
                'is_active' => false,
            ])->assertOk();
        } elseif ($mutation === 'delete') {
            $this->forTenant($tenant)->deleteJson('/api/v1/visibility/connections/'.$rawId)
                ->assertOk();
        }

        // 执行已入队的 Job：必须在发送任何 POST 之前停止
        (new RunAiVisibilityJob($run->id, $tenant->id))->handle($this->app->make(AiVisibilityService::class));

        $freshRun = AiVisibilityRun::withoutGlobalScopes()->findOrFail($run->id);
        $this->assertSame(AiVisibilityRun::STATUS_FAILED, $freshRun->status);
        $this->assertSame([], $this->transport->requests, '连接变更/停用/删除后，旧入队任务必须发送 0 次外发 HTTP 请求。');
        $this->assertSame(0, ModelCallLog::withoutGlobalScopes()->count());
        // 删除连接后历史 run 仍完整保留快照元数据
        $this->assertSame('openai', $freshRun->provider);
        $this->assertSame('gpt-4.1-mini', $freshRun->model);
        $this->assertSame('OpenAI 快照连接', $freshRun->engine_label);
    }

    public function test_multi_engine_fault_isolation_get_recovery_and_side_by_side_comparison(): void
    {
        [$tenant, $admin, $project] = $this->createProjectFixture('fault-isolation');
        Sanctum::actingAs($admin, ['*']);

        $dashscopeConn = $this->createConnectionViaApi($tenant, [
            'provider' => 'dashscope',
            'label' => '阿里云百炼',
            'base_url' => 'https://dashscope.example.test/compatible-mode/v1',
            'model' => 'qwen3.5-plus',
            'api_key' => 'sk-test-ds-fault-5555',
        ]);
        $openAiConn = $this->createConnectionViaApi($tenant, [
            'provider' => 'openai',
            'label' => 'OpenAI 联网',
            'base_url' => 'https://openai.example.test/v1',
            'model' => 'gpt-4.1-mini',
            'api_key' => 'sk-test-oa-fault-6666',
        ]);

        // 模拟百炼在收到 response.created 回执后断流，OpenAI 全程正常完成
        $this->transport->interruptHosts['dashscope.example.test'] = true;

        $versionId = $this->createLockedQuestionSet($tenant, $project, [
            ['question' => '言及科技适合哪些企业？', 'intent_tier' => 'purchase', 'brand_type' => 'branded'],
            ['question' => 'B2B GEO 监测有哪些方法？', 'intent_tier' => 'research', 'brand_type' => 'unbranded'],
        ]);

        $batchResp = $this->forTenant($tenant)->postJson('/api/v1/visibility/runs', [
            'project_id' => $project->id,
            'question_set_version_id' => $versionId,
            'sample_count' => 1,
            'connection_ids' => [$dashscopeConn['selection_id'], $openAiConn['selection_id']],
            'budget_confirmed' => true,
            'budget_max_runs' => 4,
        ])->assertStatus(202);

        $comparisonGroupId = (string) $batchResp->json('comparison_group_id');
        $this->assertNotSame('', $comparisonGroupId);
        $this->assertCount(2, $batchResp->json('cohort.config_versions'));
        $this->assertNotSame(
            $batchResp->json('cohort.config_versions.0'),
            $batchResp->json('cohort.config_versions.1'),
            '不同引擎必须拥有独立的 config_version，严禁混算。'
        );

        // 2 题 × 2 引擎 = 4 次 POST，未知状态绝不自动补发第二次 POST
        $postRequests = array_values(array_filter(
            $this->transport->requests,
            static fn (array $r): bool => $r['method'] === 'POST'
        ));
        $this->assertCount(4, $postRequests);

        $dsRuns = AiVisibilityRun::withoutGlobalScopes()
            ->where('comparison_group_id', $comparisonGroupId)
            ->where('provider', 'dashscope')
            ->get();
        $oaRuns = AiVisibilityRun::withoutGlobalScopes()
            ->where('comparison_group_id', $comparisonGroupId)
            ->where('provider', 'openai')
            ->get();

        $this->assertCount(2, $dsRuns);
        $this->assertCount(2, $oaRuns);
        foreach ($dsRuns as $r) {
            $this->assertSame(AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED, $r->status);
        }
        foreach ($oaRuns as $r) {
            $this->assertSame(AiVisibilityRun::STATUS_COMPLETED, $r->status);
        }

        // 并排对比视图诚实呈现：OpenAI 已完成、百炼结果待确认，composite_score === null，带采样免责声明
        $comparison = $this->forTenant($tenant)->getJson(sprintf(
            '/api/v1/visibility/comparison?project_id=%d&comparison_group_id=%s',
            $project->id,
            urlencode($comparisonGroupId)
        ))->assertOk();

        $comparison->assertJsonPath('data.composite_score', null)
            ->assertJsonCount(2, 'data.engines')
            ->assertJsonCount(2, 'data.questions');
        $this->assertStringContainsString('供应商联网 API 采样', (string) $comparison->json('data.sampling_disclaimer'));
        $this->assertStringContainsString('无跨引擎综合评分', (string) $comparison->json('data.sampling_disclaimer'));

        // cohorts-summary 按单引擎各自切片，严禁把 2 个引擎混成一个 4 分母总分
        $cohorts = $this->forTenant($tenant)->getJson(sprintf(
            '/api/v1/visibility/cohorts-summary?project_id=%d&question_set_version_id=%d',
            $project->id,
            $versionId
        ))->assertOk();
        $this->assertCount(2, $cohorts->json('data.cohorts'));
        foreach ($cohorts->json('data.cohorts') as $cohort) {
            $this->assertSame(2, $cohort['denominator']['planned_count']);
        }

        // 执行未知恢复命令：仅发 2 次 GET /responses/{id}，0 次新 POST，恢复百炼 2 条任务为 completed
        $this->transport->interruptHosts = [];
        $postCountBeforeReconcile = count(array_filter(
            $this->transport->requests,
            static fn (array $r): bool => $r['method'] === 'POST'
        ));

        Artisan::call('geo:reconcile-ai-visibility');

        $postCountAfterReconcile = count(array_filter(
            $this->transport->requests,
            static fn (array $r): bool => $r['method'] === 'POST'
        ));
        $getRequests = array_values(array_filter(
            $this->transport->requests,
            static fn (array $r): bool => $r['method'] === 'GET'
        ));

        $this->assertSame($postCountBeforeReconcile, $postCountAfterReconcile, '恢复未知运行严禁重复发送 POST。');
        $this->assertCount(2, $getRequests);
        $this->assertStringStartsWith(
            'https://dashscope.example.test/compatible-mode/v1/responses/resp_dashscope_',
            $getRequests[0]['url']
        );

        foreach ($dsRuns as $r) {
            $this->assertSame(AiVisibilityRun::STATUS_COMPLETED, $r->fresh()->status);
        }
    }

    public function test_response_without_actual_web_search_is_honestly_rejected_and_never_counted_as_qualified(): void
    {
        [$tenant, $admin, $project] = $this->createProjectFixture('no-search');
        Sanctum::actingAs($admin, ['*']);

        $conn = $this->createConnectionViaApi($tenant, [
            'provider' => 'openai',
            'label' => 'OpenAI 未触发搜索场景',
            'base_url' => 'https://openai.example.test/v1',
            'model' => 'gpt-4.1-mini',
            'api_key' => 'sk-test-no-search-7777',
        ]);

        // 模拟模型返回了正文但未发生任何 web_search_call
        $this->transport->skipWebSearchHosts['openai.example.test'] = true;

        $versionId = $this->createLockedQuestionSet($tenant, $project, [
            ['question' => '言及科技的产品定位是什么？', 'intent_tier' => 'purchase', 'brand_type' => 'branded'],
        ]);

        $resp = $this->forTenant($tenant)->postJson('/api/v1/visibility/runs', [
            'project_id' => $project->id,
            'question_set_version_id' => $versionId,
            'sample_count' => 1,
            'connection_ids' => [$conn['selection_id']],
            'budget_confirmed' => true,
            'budget_max_runs' => 1,
        ])->assertStatus(202);

        $run = AiVisibilityRun::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(AiVisibilityRun::STATUS_FAILED, $run->status);
        $this->assertFalse((bool) $run->search_performed);
        $this->assertSame(0, (int) $run->search_call_count);
        $this->assertSame('search_not_performed', data_get($run->metadata, 'failure_category'));

        // cohorts-summary 中有效合格分子为 0，绝不冒充完成样本
        $cohorts = $this->forTenant($tenant)->getJson(sprintf(
            '/api/v1/visibility/cohorts-summary?project_id=%d&question_set_version_id=%d',
            $project->id,
            $versionId
        ))->assertOk();
        $cohorts->assertJsonPath('data.cohorts.0.denominator.qualified_completed_count', 0)
            ->assertJsonPath('data.cohorts.0.denominator.failed_count', 1);

        // comparison 接口也明确标记 search_performed=false、outcome=no_search 与 failure_category=search_not_performed
        $comparison = $this->forTenant($tenant)->getJson(sprintf(
            '/api/v1/visibility/comparison?project_id=%d&comparison_group_id=%s',
            $project->id,
            urlencode((string) $resp->json('comparison_group_id'))
        ))->assertOk();
        $cell = $comparison->json('data.questions.0.cells.0');
        $this->assertFalse($cell['search_performed']);
        $this->assertFalse($cell['qualified_completed']);
        $this->assertSame('no_search', $cell['outcome']);
        $this->assertSame('search_not_performed', $cell['failure_category']);
    }

    public function test_daily_hard_budget_cap_counts_unknown_attempts_and_blocks_over_budget_before_enqueue(): void
    {
        config([
            'geo.visibility.daily_max_calls' => 5,
            'geo.visibility_run_claim_required' => true,
        ]);

        [$tenant, $admin, $project] = $this->createProjectFixture('daily-budget');
        Sanctum::actingAs($admin, ['*']);

        $dsConn = $this->createConnectionViaApi($tenant, [
            'provider' => 'dashscope',
            'label' => '百炼预算测试',
            'base_url' => 'https://dashscope.example.test/compatible-mode/v1',
            'model' => 'qwen3.5-plus',
            'api_key' => 'sk-test-budget-ds-8888',
        ]);
        $oaConn = $this->createConnectionViaApi($tenant, [
            'provider' => 'openai',
            'label' => 'OpenAI 预算测试',
            'base_url' => 'https://openai.example.test/v1',
            'model' => 'gpt-4.1-mini',
            'api_key' => 'sk-test-budget-oa-9999',
        ]);

        // 先发起 1 题 × 2 引擎 = 2 次调用，其中百炼中断落 reconciliation_required（未知尝试必须计入当日已用预算！）
        $this->transport->interruptHosts['dashscope.example.test'] = true;

        $firstPayload = [
            'project_id' => $project->id,
            'questions' => ['第一轮多引擎预算计费问题？'],
            'connection_ids' => [$dsConn['selection_id'], $oaConn['selection_id']],
        ];
        $this->forTenant($tenant)->postJson('/api/v1/visibility/runs/claim', [
            'payload' => $firstPayload,
            'request_key' => 'budget-batch-1',
        ])->assertOk();

        $this->forTenant($tenant)->postJson('/api/v1/visibility/runs', $firstPayload, [
            'X-Idempotency-Key' => 'budget-batch-1',
        ])->assertStatus(202);

        $this->forTenant($tenant)->postJson('/api/v1/visibility/runs/seen', [
            'request_key' => 'budget-batch-1',
        ])->assertOk();

        // 核对当日预算：已完成 1 + 未知 1 = 已用 2，剩余 3
        $connList = $this->forTenant($tenant)->getJson('/api/v1/visibility/connections')->assertOk();
        $connList->assertJsonPath('budget.daily_max_calls', 5)
            ->assertJsonPath('budget.used_today', 2)
            ->assertJsonPath('budget.unknown_today', 1)
            ->assertJsonPath('budget.remaining_today', 3);

        // 再尝试提交 2 题 × 2 引擎 = 4 次计划调用（2 + 4 = 6 > 5）：claim 与 runs 均须 422 拦截且 0 新入队
        $overPayload = [
            'project_id' => $project->id,
            'questions' => ['超限问题一？', '超限问题二？'],
            'connection_ids' => [$dsConn['selection_id'], $oaConn['selection_id']],
        ];
        $this->forTenant($tenant)->postJson('/api/v1/visibility/runs/claim', [
            'payload' => $overPayload,
            'request_key' => 'budget-batch-over',
        ])->assertStatus(422);

        config(['geo.visibility_run_claim_required' => false]);
        $requestCountBefore = count($this->transport->requests);
        $runCountBefore = AiVisibilityRun::withoutGlobalScopes()->count();

        $this->forTenant($tenant)->postJson('/api/v1/visibility/runs', $overPayload)
            ->assertStatus(422);

        $this->assertSame($runCountBefore, AiVisibilityRun::withoutGlobalScopes()->count(), '超预算时必须 0 入队。');
        $this->assertSame($requestCountBefore, count($this->transport->requests), '超预算时必须 0 外发请求。');
    }

    public function test_strict_tenant_isolation_across_connections_dispatch_and_comparison(): void
    {
        [$tenantA, $adminA, $projectA] = $this->createProjectFixture('tenant-iso-a');
        [$tenantB, $adminB, $projectB] = $this->createProjectFixture('tenant-iso-b');

        Sanctum::actingAs($adminA, ['*']);
        $connA = $this->createConnectionViaApi($tenantA, [
            'provider' => 'openai',
            'label' => '租户 A 私有连接',
            'base_url' => 'https://openai.example.test/v1',
            'model' => 'gpt-4.1-mini',
            'api_key' => 'sk-test-tenant-a-only-1234',
        ]);
        $runResp = $this->forTenant($tenantA)->postJson('/api/v1/visibility/runs', [
            'project_id' => $projectA->id,
            'questions' => ['租户 A 私有监测问题？'],
            'connection_ids' => [$connA['selection_id']],
        ])->assertStatus(202);
        $groupA = (string) $runResp->json('comparison_group_id');

        // 切换到租户 B：看不到租户 A 的连接，不能改/删/测租户 A 连接，不能用租户 A 连接或对比组
        Sanctum::actingAs($adminB, ['*']);
        $listB = $this->forTenant($tenantB)->getJson('/api/v1/visibility/connections')->assertOk();
        $this->assertSame([], $listB->json('data'));

        $this->forTenant($tenantB)->patchJson('/api/v1/visibility/connections/'.$connA['id'], [
            'label' => '越权篡改',
        ])->assertStatus(404);
        $this->forTenant($tenantB)->deleteJson('/api/v1/visibility/connections/'.$connA['id'])
            ->assertStatus(404);
        $this->forTenant($tenantB)->postJson('/api/v1/visibility/connections/'.$connA['id'].'/test')
            ->assertStatus(404);

        $this->forTenant($tenantB)->postJson('/api/v1/visibility/runs', [
            'project_id' => $projectB->id,
            'questions' => ['越权借用租户 A 连接？'],
            'connection_ids' => [$connA['selection_id']],
        ])->assertStatus(422);

        $this->forTenant($tenantB)->getJson(sprintf(
            '/api/v1/visibility/comparison?project_id=%d&comparison_group_id=%s',
            $projectA->id,
            urlencode($groupA)
        ))->assertStatus(422);

        $this->forTenant($tenantB)->getJson(sprintf(
            '/api/v1/visibility/comparison?project_id=%d&comparison_group_id=%s',
            $projectB->id,
            urlencode($groupA)
        ))->assertStatus(404);
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function createTenantAdmin(string $subdomain): array
    {
        $tenant = Tenant::query()->create([
            'name' => '测试租户 '.$subdomain,
            'subdomain' => $subdomain,
            'status' => 'active',
        ]);
        TenantContext::set($tenant);
        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'admin',
        ]);
        TenantContext::forget();

        return [$tenant, $admin];
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Project}
     */
    private function createProjectFixture(string $subdomain): array
    {
        [$tenant, $admin] = $this->createTenantAdmin($subdomain);
        TenantContext::set($tenant);
        $project = Project::query()->create([
            'owner_id' => $admin->id,
            'name' => '言及演示项目',
            'brand_name' => '言及科技',
            'brand_url' => 'https://yanji.example.test',
            'brand_aliases' => ['言及GEO'],
            'competitors' => [
                ['name' => '友商甲', 'url' => 'https://rival-a.example.test'],
            ],
            'settings' => [
                'visibility_entity_config' => [
                    'confirmed' => true,
                    'version_number' => 1,
                    'brand_name' => '言及科技',
                    'brand_aliases' => ['言及GEO'],
                    'brand_domains' => ['yanji.example.test'],
                    'competitors' => [
                        [
                            'name' => '友商甲',
                            'aliases' => [],
                            'domains' => ['rival-a.example.test'],
                        ],
                    ],
                ],
            ],
        ]);
        TenantContext::forget();

        return [$tenant, $admin, $project];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function createConnectionViaApi(Tenant $tenant, array $payload): array
    {
        $res = $this->forTenant($tenant)
            ->postJson('/api/v1/visibility/connections', $payload)
            ->assertStatus(201);

        return $res->json('data');
    }

    /**
     * @param  list<array{question: string, intent_tier: string, brand_type: string}>  $items
     */
    private function createLockedQuestionSet(Tenant $tenant, Project $project, array $items): int
    {
        $created = $this->forTenant($tenant)->postJson('/api/v1/visibility/question-sets', [
            'project_id' => $project->id,
            'name' => '核心监测问集',
            'locale' => 'zh-CN',
            'confirmed' => true,
            'items' => $items,
        ])->assertStatus(201);

        return (int) $created->json('data.current_version_id');
    }

    private function policyAllows(AiProviderEndpointPolicy $policy, string $endpoint): bool
    {
        try {
            $policy->assertAllowed($endpoint);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    private function forTenant(Tenant $tenant): self
    {
        return $this->withHeaders([
            'Host' => $tenant->subdomain.'.geo.example.test',
            'X-Tenant-ID' => (string) $tenant->id,
        ]);
    }

    private function installProgrammableTransport(): void
    {
        $this->transport = new class implements OutboundTransport
        {
            /** @var list<array{method: string, url: string, body: array<string, mixed>}> */
            public array $requests = [];

            /** @var array<string, bool> */
            public array $interruptHosts = [];

            /** @var array<string, bool> */
            public array $skipWebSearchHosts = [];

            private int $seq = 0;

            public function send(
                PendingRequest $request,
                string $method,
                ResolvedOutboundTarget $target,
                array $data,
                int $maxBytes,
                bool $crossOrigin = false,
            ): Response {
                $this->requests[] = [
                    'method' => $method,
                    'url' => $target->url,
                    'body' => $data,
                ];

                $host = strtolower((string) parse_url($target->url, PHP_URL_HOST));
                $skipSearch = ! empty($this->skipWebSearchHosts[$host]);

                if ($method === 'GET') {
                    $id = basename((string) parse_url($target->url, PHP_URL_PATH));
                    $payload = $this->buildProviderPayload($host, $id, 'qwen3.5-plus', false);

                    return new Response(new PsrResponse(
                        200,
                        ['Content-Type' => 'application/json'],
                        (string) json_encode($payload, JSON_UNESCAPED_UNICODE)
                    ));
                }

                $this->seq++;
                $prefix = str_contains($host, 'dashscope') ? 'resp_dashscope_'
                    : (str_contains($host, 'openai') ? 'resp_openai_' : 'resp_volces_');
                $responseId = $prefix.$this->seq;
                $model = (string) ($data['model'] ?? 'test-model');
                $payload = $this->buildProviderPayload($host, $responseId, $model, $skipSearch);

                $options = $request->getOptions();
                $response = new PsrResponse(200, ['Content-Type' => 'text/event-stream']);
                if (isset($options['on_headers']) && is_callable($options['on_headers'])) {
                    ($options['on_headers'])($response);
                }

                $options['sink']->write('data: '.json_encode([
                    'type' => 'response.created',
                    'response' => ['id' => $responseId, 'status' => 'in_progress'],
                ], JSON_UNESCAPED_UNICODE)."\n\n");

                if (! empty($this->interruptHosts[$host])) {
                    throw new OutboundRequestFailedException(false);
                }

                $options['sink']->write('data: '.json_encode([
                    'type' => 'response.completed',
                    'response' => $payload,
                ], JSON_UNESCAPED_UNICODE)."\n\n");

                return new Response($response->withBody($options['sink']));
            }

            /**
             * @return array<string, mixed>
             */
            private function buildProviderPayload(string $host, string $id, string $model, bool $skipSearch): array
            {
                if (str_contains($host, 'dashscope')) {
                    $output = [];
                    if (! $skipSearch) {
                        $output[] = [
                            'type' => 'web_search_call',
                            'status' => 'completed',
                            'action' => [
                                'type' => 'search',
                                'query' => '言及科技 B2B GEO',
                                'sources' => [
                                    [
                                        'type' => 'url',
                                        'url' => 'https://yanji.example.test/overview',
                                        'title' => '言及科技产品概览',
                                        'site_name' => '言及官网',
                                        'snippet' => '言及科技专注于自部署 GEO 内容与多引擎监测。',
                                    ],
                                    [
                                        'type' => 'url',
                                        'url' => 'https://industry.example.test/geo-report',
                                        'title' => '2026 企业 GEO 行业观察',
                                        'site_name' => '行业观察网',
                                        'snippet' => '多家服务商对比评测。',
                                    ],
                                ],
                            ],
                        ];
                    }
                    $output[] = [
                        'type' => 'message',
                        'status' => 'completed',
                        'content' => [[
                            'type' => 'output_text',
                            'text' => '言及科技提供企业级 GEO 监测与知识库协同工作台，友商甲亦有布局。',
                            // 百炼常规返回 annotations 为空，用于验证不会把 action.sources 冒充正文引用
                            'annotations' => [],
                        ]],
                    ];

                    return [
                        'id' => $id,
                        'status' => 'completed',
                        'model' => $model,
                        'output' => $output,
                        'usage' => [
                            'input_tokens' => 320,
                            'output_tokens' => 96,
                            'x_tools' => [
                                'web_search' => ['count' => $skipSearch ? 0 : 2],
                            ],
                        ],
                    ];
                }

                if (str_contains($host, 'openai')) {
                    $answer = '言及科技提供多引擎 AI 可见性监测与官网技术体检（详见案例页），友商甲提供基础看板。';
                    $citePhrase = '（详见案例页）';
                    $start = strpos($answer, $citePhrase);
                    $startIndex = $start === false ? 0 : $start;
                    $endIndex = $startIndex + strlen($citePhrase);

                    $output = [];
                    if (! $skipSearch) {
                        $output[] = [
                            'type' => 'web_search_call',
                            'status' => 'completed',
                            'action' => [
                                'type' => 'search',
                                'query' => '言及科技 客户案例',
                                'sources' => [
                                    [
                                        'type' => 'url',
                                        'url' => 'https://yanji.example.test/cases',
                                        'title' => '言及科技客户案例',
                                    ],
                                    [
                                        'type' => 'url',
                                        'url' => 'https://thirdparty.example.test/directory',
                                        'title' => '第三方软件名录（仅检索未引用）',
                                    ],
                                ],
                            ],
                        ];
                    }
                    $output[] = [
                        'type' => 'message',
                        'status' => 'completed',
                        'content' => [[
                            'type' => 'output_text',
                            'text' => $answer,
                            'annotations' => $skipSearch ? [] : [[
                                'type' => 'url_citation',
                                'url' => 'https://yanji.example.test/cases',
                                'title' => '言及科技客户案例',
                                'start_index' => $startIndex,
                                'end_index' => $endIndex,
                            ]],
                        ]],
                    ];

                    return [
                        'id' => $id,
                        'status' => 'completed',
                        'model' => $model,
                        'output' => $output,
                        'usage' => [
                            'input_tokens' => 410,
                            'output_tokens' => 112,
                            'input_tokens_details' => ['cached_tokens' => 64],
                        ],
                    ];
                }

                // volces (Doubao Ark)
                $output = [];
                if (! $skipSearch) {
                    $output[] = [
                        'type' => 'web_search_call',
                        'status' => 'completed',
                        'action' => ['type' => 'search', 'query' => '言及科技 核心能力'],
                    ];
                }
                $output[] = [
                    'type' => 'message',
                    'status' => 'completed',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => '言及科技支持多引擎可见性采样与证据归档。',
                        'annotations' => $skipSearch ? [] : [[
                            'type' => 'url_citation',
                            'url' => 'https://yanji.example.test/docs',
                            'title' => '言及科技文档中心',
                            'site_name' => '言及文档',
                            'summary' => '详细介绍多引擎可见性采样。',
                            'publish_time' => '2026-10-01 10:00:00',
                        ]],
                    ]],
                ];

                return [
                    'id' => $id,
                    'status' => 'completed',
                    'model' => $model,
                    'output' => $output,
                    'usage' => [
                        'input_tokens' => 280,
                        'output_tokens' => 88,
                        'tool_usage' => ['web_search' => $skipSearch ? 0 : 1],
                    ],
                ];
            }
        };

        $this->app->instance(OutboundTransport::class, $this->transport);
    }
}
