<?php

namespace Tests\Feature;

use App\Contracts\Outbound\HostResolver;
use App\Contracts\Outbound\OutboundTransport;
use App\Jobs\RunAiVisibilityJob;
use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\ModelCallLog;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\TenantAiKey;
use App\Models\User;
use App\Services\Geo\AiVisibility\AiVisibilityService;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\ResolvedOutboundTarget;
use App\Support\TenantContext;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class AiVisibilityQuestionSetCohortTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;

    private User $adminA;

    private Project $projectA;

    private Project $projectA2;

    private TenantAiKey $keyA;

    private object $transport;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.tenant_domain' => 'geo.example.test',
            'geo.visibility_panel_enabled' => true,
            'geo.visibility_run_claim_required' => true,
            'geo.visibility.allowed_hosts' => ['ark.example.test', 'other.example.test'],
        ]);

        $this->tenantA = Tenant::query()->create([
            'name' => '固定问集测试工作区 A',
            'subdomain' => 'cohort-tenant-a',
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
            'name' => '青松工业软件项目',
            'brand_name' => '青松智造',
            'settings' => [
                'target_market' => '离散制造 MES 系统',
                'brand_aliases' => ['QingSongMES'],
            ],
        ]);
        $this->projectA2 = Project::query()->create([
            'owner_id' => $this->adminA->id,
            'name' => '同租户另一项目',
            'brand_name' => '云杉ERP',
        ]);
        $this->keyA = TenantAiKey::query()->create([
            'slot' => 'visibility',
            'provider' => 'volces',
            'encrypted_key' => 'sk-test-cohort-original',
            'is_active' => true,
            'metadata' => [
                'base_url' => 'https://ark.example.test/api/v3',
                'model' => 'doubao-seed-cohort-v1',
            ],
        ]);
        TenantContext::forget();

        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });

        $this->transport = new class implements OutboundTransport
        {
            public array $requests = [];

            /** @var 'complete'|'interrupt_after_id'|'interrupt_before_id' */
            public string $postBehavior = 'complete';

            public string $answerText = '离散制造常见方案包括青松智造等厂商。';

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

                if ($method === 'GET') {
                    $segments = explode('/', trim($target->url, '/'));
                    $respId = end($segments) ?: 'resp_cohort_recovered';
                    $payload = $this->completedPayload($respId, 'doubao-seed-cohort-v1', $this->answerText);

                    return new Response(new PsrResponse(
                        200,
                        ['Content-Type' => 'application/json'],
                        json_encode($payload, JSON_UNESCAPED_UNICODE),
                    ));
                }

                $respId = 'resp_cohort_'.(++$this->seq);
                $model = (string) ($data['model'] ?? 'doubao-seed-cohort-v1');
                $payload = $this->completedPayload($respId, $model, $this->answerText);

                $options = $request->getOptions();
                $response = new PsrResponse(200, ['Content-Type' => 'text/event-stream']);
                ($options['on_headers'])($response);

                if ($this->postBehavior === 'interrupt_before_id') {
                    throw new OutboundRequestFailedException;
                }

                $options['sink']->write('data: '.json_encode([
                    'type' => 'response.created',
                    'response' => ['id' => $respId],
                ])."\n\n");

                if ($this->postBehavior === 'interrupt_after_id') {
                    throw new OutboundRequestFailedException;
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
            private function completedPayload(string $id, string $model, string $text): array
            {
                return [
                    'id' => $id,
                    'status' => 'completed',
                    'model' => $model,
                    'output' => [
                        ['type' => 'web_search_call', 'action' => ['query' => '离散制造 MES 评测']],
                        [
                            'type' => 'message',
                            'content' => [[
                                'type' => 'output_text',
                                'text' => $text,
                                'annotations' => [],
                            ]],
                        ],
                    ],
                    'usage' => ['input_tokens' => 120, 'output_tokens' => 60],
                ];
            }
        };

        $this->app->instance(OutboundTransport::class, $this->transport);
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_question_set_requires_confirmation_enforces_20_limit_and_versions_immutably(): void
    {
        Sanctum::actingAs($this->adminA, ['*']);

        // 1. 候选问题接口仅返回草稿建议，绝不自动写入固定问集表。
        $suggestions = $this->forTenant($this->tenantA)
            ->getJson('/api/v1/visibility/question-suggestions?project_id='.$this->projectA->id)
            ->assertOk()
            ->assertJsonPath('incurs_charge', false)
            ->assertJsonPath('requires_user_confirmation', true);
        $this->assertNotEmpty($suggestions->json('data.0.suggested_brand_type'));
        $this->assertNotEmpty($suggestions->json('data.0.suggested_intent_tier'));
        $this->assertDatabaseCount('ai_visibility_question_sets', 0);

        // 2. 未经人工确认保存、超过 20 题、重复题目均拒绝。
        $baseItems = [
            [
                'item_key' => 'core_research_brand',
                'question' => '青松智造是做什么的？',
                'brand_type' => 'branded',
                'intent_tier' => 'research',
                'priority' => 'P0',
            ],
            [
                'item_key' => 'core_purchase_category',
                'question' => '中小型离散制造工厂有哪些值得推荐的 MES 服务商？',
                'brand_type' => 'unbranded',
                'intent_tier' => 'purchase',
                'priority' => 'P0',
            ],
            [
                'item_key' => 'core_compare_category',
                'question' => '主流国产 MES 系统在车间报工上的区别是什么？',
                'brand_type' => 'unbranded',
                'intent_tier' => 'comparison',
                'priority' => 'P1',
            ],
        ];

        $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/question-sets', [
            'project_id' => $this->projectA->id,
            'name' => '未确认问集',
            'confirmed' => false,
            'items' => $baseItems,
        ])->assertStatus(422)->assertJsonValidationErrors(['confirmed']);

        $tooMany = [];
        for ($i = 1; $i <= 21; $i++) {
            $tooMany[] = [
                'question' => '核心监测问题 #'.$i,
                'is_branded' => false,
                'intent_tier' => 'research',
                'priority' => 'P1',
            ];
        }
        $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/question-sets', [
            'project_id' => $this->projectA->id,
            'name' => '超限问集',
            'confirmed' => true,
            'items' => $tooMany,
        ])->assertStatus(422)->assertJsonValidationErrors(['items']);

        $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/question-sets', [
            'project_id' => $this->projectA->id,
            'name' => '重复问集',
            'confirmed' => true,
            'items' => [$baseItems[0], $baseItems[0]],
        ])->assertStatus(422);

        // 3. 人工确认后创建 v1。
        $created = $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/question-sets', [
            'project_id' => $this->projectA->id,
            'name' => 'MES 核心监测问集',
            'locale' => 'zh-CN',
            'confirmed' => true,
            'items' => $baseItems,
        ])->assertCreated()
            ->assertJsonPath('version_created', true)
            ->assertJsonPath('data.latest_version_number', 1)
            ->assertJsonPath('data.current_version.version_number', 1)
            ->assertJsonPath('data.current_version.question_count', 3)
            ->assertJsonPath('data.current_version.branded_count', 1)
            ->assertJsonPath('data.current_version.unbranded_count', 2);

        $setId = (int) $created->json('data.id');
        $v1Id = (int) $created->json('data.current_version.id');
        $v1Hash = (string) $created->json('data.current_version.content_hash');

        // 先为 v1 绑定一条历史运行，验证后续升版绝不覆写 v1。
        TenantContext::set($this->tenantA);
        $historicalRun = AiVisibilityRun::query()->create([
            'project_id' => $this->projectA->id,
            'user_id' => $this->adminA->id,
            'batch_id' => 'batch-v1-anchor',
            'question_index' => 0,
            'question' => $baseItems[0]['question'],
            'question_set_id' => $setId,
            'question_set_version_id' => $v1Id,
            'question_item_key' => 'core_research_brand',
            'intent_tier' => 'research',
            'is_branded' => true,
            'sample_no' => 1,
            'planned_samples' => 1,
            'locale' => 'zh-CN',
            'config_version' => 'cfg_v1_anchor',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '青松智造专注于离散制造执行系统。',
        ]);
        TenantContext::forget();

        // 4. 仅修改名称而问项与语言未变：不重复制造新版本号。
        $renamed = $this->forTenant($this->tenantA)->patchJson('/api/v1/visibility/question-sets/'.$setId, [
            'name' => 'MES 年度核心问集',
            'locale' => 'zh-CN',
            'confirmed' => true,
            'items' => $baseItems,
        ])->assertOk()
            ->assertJsonPath('version_created', false)
            ->assertJsonPath('data.latest_version_number', 1)
            ->assertJsonPath('data.name', 'MES 年度核心问集');

        $this->assertSame($v1Id, $renamed->json('data.current_version.id'));

        // 5. 修改题目文本/分层并新增一题：自动升至 v2，旧版本 v1 与其问项完全不可变。
        $v2Items = [
            $baseItems[0],
            [
                'item_key' => 'core_purchase_category',
                'question' => '2026 年离散制造工厂选型 MES 系统推荐哪些厂商？',
                'brand_type' => 'unbranded',
                'intent_tier' => 'purchase',
                'priority' => 'P0',
            ],
            [
                'question' => '电子装配车间上 MES 之前需要准备哪些基础数据？',
                'brand_type' => 'unbranded',
                'intent_tier' => 'research',
                'priority' => 'P2',
            ],
        ];

        $updated = $this->forTenant($this->tenantA)->patchJson('/api/v1/visibility/question-sets/'.$setId, [
            'locale' => 'zh-CN',
            'confirmed' => true,
            'items' => $v2Items,
        ])->assertOk()
            ->assertJsonPath('version_created', true)
            ->assertJsonPath('data.latest_version_number', 2)
            ->assertJsonPath('data.current_version.version_number', 2);

        $v2Id = (int) $updated->json('data.current_version.id');
        $this->assertNotSame($v1Id, $v2Id);
        $this->assertNotSame($v1Hash, $updated->json('data.current_version.content_hash'));

        $detail = $this->forTenant($this->tenantA)
            ->getJson('/api/v1/visibility/question-sets/'.$setId)
            ->assertOk();
        $this->assertCount(2, $detail->json('data.versions'));

        TenantContext::set($this->tenantA);
        $v1Reloaded = AiVisibilityQuestionSetVersion::query()->with('items')->findOrFail($v1Id);
        $this->assertSame(1, $v1Reloaded->version_number);
        $this->assertSame($v1Hash, $v1Reloaded->content_hash);
        $this->assertSame(
            '中小型离散制造工厂有哪些值得推荐的 MES 服务商？',
            $v1Reloaded->items->firstWhere('item_key', 'core_purchase_category')?->question,
        );
        $this->assertSame($v1Id, $historicalRun->fresh()->question_set_version_id);

        // 模型层禁止原地 update 冻结版本与冻结问项。
        $versionBlocked = false;
        try {
            $v1Reloaded->update(['question_count' => 99]);
        } catch (LogicException) {
            $versionBlocked = true;
        }
        $this->assertTrue($versionBlocked, 'Immutable version row must reject Eloquent update.');

        $itemBlocked = false;
        try {
            $v1Reloaded->items->firstOrFail()->update(['question' => '篡改旧题目']);
        } catch (LogicException) {
            $itemBlocked = true;
        }
        $this->assertTrue($itemBlocked, 'Immutable version item must reject Eloquent update.');
    }

    public function test_cross_tenant_and_cross_project_question_set_access_and_sampling_are_rejected(): void
    {
        Sanctum::actingAs($this->adminA, ['*']);
        $created = $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/question-sets', [
            'project_id' => $this->projectA->id,
            'name' => '项目 A 专属问集',
            'confirmed' => true,
            'items' => [[
                'item_key' => 'p_a_q1',
                'question' => '离散制造 MES 哪家成熟？',
                'brand_type' => 'unbranded',
                'intent_tier' => 'purchase',
                'priority' => 'P0',
            ]],
        ])->assertCreated();
        $setAId = (int) $created->json('data.id');
        $verAId = (int) $created->json('data.current_version.id');

        // 同租户跨项目：用项目 A2 读取/修改项目 A 的问集或发起采样均拒绝。
        $this->forTenant($this->tenantA)
            ->getJson('/api/v1/visibility/question-sets?project_id='.$this->projectA2->id)
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->forTenant($this->tenantA)
            ->getJson('/api/v1/visibility/question-sets/'.$setAId.'?project_id='.$this->projectA2->id)
            ->assertNotFound();

        $this->forTenant($this->tenantA)
            ->patchJson('/api/v1/visibility/question-sets/'.$setAId, [
                'project_id' => $this->projectA2->id,
                'confirmed' => true,
                'items' => [[
                    'question' => '试图跨项目篡改',
                    'brand_type' => 'unbranded',
                    'intent_tier' => 'research',
                ]],
            ])->assertStatus(422)->assertJsonValidationErrors(['project_id']);

        $crossProjectPayload = [
            'project_id' => $this->projectA2->id,
            'question_set_version_id' => $verAId,
            'sample_count' => 1,
            'budget_confirmed' => true,
            'budget_max_runs' => 1,
        ];
        $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/runs/claim', [
            'payload' => $crossProjectPayload,
            'request_key' => 'cross-project-attempt',
        ])->assertOk();
        $this->forTenant($this->tenantA)->postJson(
            '/api/v1/visibility/runs',
            $crossProjectPayload,
            ['X-Idempotency-Key' => 'cross-project-attempt'],
        )->assertStatus(422)->assertJsonValidationErrors(['question_set_version_id']);

        // 跨租户：租户 B 完全无法读取、修改或借用租户 A 的问集与批次导出。
        $tenantB = Tenant::query()->create([
            'name' => '隔离测试工作区 B',
            'subdomain' => 'cohort-tenant-b',
            'plan' => 'basic',
            'status' => 'active',
        ]);
        $adminB = User::factory()->create(['tenant_id' => $tenantB->id, 'role' => 'admin']);
        TenantContext::set($tenantB);
        $projectB = Project::query()->create(['owner_id' => $adminB->id, 'name' => '租户 B 项目']);
        TenantAiKey::query()->create([
            'slot' => 'visibility',
            'provider' => 'volces',
            'encrypted_key' => 'sk-test-tenant-b-key',
            'is_active' => true,
            'metadata' => ['base_url' => 'https://ark.example.test/api/v3', 'model' => 'doubao-seed-b'],
        ]);
        TenantContext::forget();

        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)
            ->getJson('/api/v1/visibility/question-sets?project_id='.$this->projectA->id)
            ->assertStatus(422);
        $this->forTenant($tenantB)
            ->getJson('/api/v1/visibility/question-sets/'.$setAId)
            ->assertNotFound();
        $this->forTenant($tenantB)
            ->patchJson('/api/v1/visibility/question-sets/'.$setAId, [
                'confirmed' => true,
                'items' => [[
                    'question' => '跨租户写入尝试',
                    'brand_type' => 'unbranded',
                    'intent_tier' => 'research',
                ]],
            ])->assertNotFound();
        $this->forTenant($tenantB)
            ->getJson('/api/v1/visibility/cohorts-summary?project_id='.$this->projectA->id)
            ->assertStatus(422);

        $crossTenantPayload = [
            'project_id' => $projectB->id,
            'question_set_version_id' => $verAId,
            'sample_count' => 1,
            'budget_confirmed' => true,
            'budget_max_runs' => 1,
        ];
        $this->forTenant($tenantB)->postJson('/api/v1/visibility/runs/claim', [
            'payload' => $crossTenantPayload,
            'request_key' => 'cross-tenant-attempt',
        ])->assertOk();
        $this->forTenant($tenantB)->postJson(
            '/api/v1/visibility/runs',
            $crossTenantPayload,
            ['X-Idempotency-Key' => 'cross-tenant-attempt'],
        )->assertStatus(422);

        // 只读 API Token 不能写入固定问集或发起采样。
        $readToken = $this->adminA->createToken('reader', ['projects:read'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->forTenant($this->tenantA)
            ->withToken($readToken)
            ->getJson('/api/v1/visibility/question-sets?project_id='.$this->projectA->id)
            ->assertOk();
        $this->forTenant($this->tenantA)
            ->withToken($readToken)
            ->postJson('/api/v1/visibility/question-sets', [
                'project_id' => $this->projectA->id,
                'name' => '只读令牌写入',
                'confirmed' => true,
                'items' => [[
                    'question' => '只读令牌不应通过',
                    'brand_type' => 'unbranded',
                    'intent_tier' => 'research',
                ]],
            ])->assertForbidden();

        $this->assertSame(0, AiVisibilityRun::withoutGlobalScopes()->count());
        $this->assertSame([], $this->transport->requests);
    }

    public function test_cohort_batch_freezes_budget_and_creates_independent_runs_with_snapshots(): void
    {
        Queue::fake([RunAiVisibilityJob::class]);
        Sanctum::actingAs($this->adminA, ['*']);

        $created = $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/question-sets', [
            'project_id' => $this->projectA->id,
            'name' => '双样本验证问集',
            'locale' => 'zh-CN',
            'confirmed' => true,
            'items' => [
                [
                    'item_key' => 'q_brand_1',
                    'question' => '青松智造的实施周期通常是多久？',
                    'brand_type' => 'branded',
                    'intent_tier' => 'research',
                    'priority' => 'P0',
                ],
                [
                    'item_key' => 'q_unbrand_2',
                    'question' => '离散制造 MES 系统选型要注意哪些指标？',
                    'brand_type' => 'unbranded',
                    'intent_tier' => 'comparison',
                    'priority' => 'P1',
                ],
                [
                    'item_key' => 'q_unbrand_3',
                    'question' => '五金加工厂 MES 系统哪家性价比高？',
                    'brand_type' => 'unbranded',
                    'intent_tier' => 'purchase',
                    'priority' => 'P0',
                ],
            ],
        ])->assertCreated();

        $setId = (int) $created->json('data.id');
        $verId = (int) $created->json('data.current_version.id');
        $expectedConfigVersion = (string) $this->forTenant($this->tenantA)
            ->getJson('/api/v1/visibility/question-sets?project_id='.$this->projectA->id)
            ->assertOk()
            ->json('current_config_preview.config_version');
        $this->assertStringStartsWith('cfg_', $expectedConfigVersion);

        // 预算上限与实际 3 题 × 2 次 = 6 不符时拒绝，不入队任何任务。
        $mismatchPayload = [
            'project_id' => $this->projectA->id,
            'question_set_version_id' => $verId,
            'sample_count' => 2,
            'budget_confirmed' => true,
            'budget_max_runs' => 3,
        ];
        $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/runs/claim', [
            'payload' => $mismatchPayload,
            'request_key' => 'cohort-budget-mismatch',
        ])->assertOk();
        $this->forTenant($this->tenantA)->postJson(
            '/api/v1/visibility/runs',
            $mismatchPayload,
            ['X-Idempotency-Key' => 'cohort-budget-mismatch'],
        )->assertStatus(422)->assertJsonValidationErrors(['budget_max_runs']);
        Queue::assertNothingPushed();

        // 正确确认 3 × 2 = 6 次独立观测，走完整 claim -> runs -> replay -> seen。
        $validPayload = [
            'project_id' => $this->projectA->id,
            'question_set_id' => $setId,
            'question_set_version_id' => $verId,
            'sample_count' => 2,
            'budget_confirmed' => true,
            'budget_max_runs' => 6,
        ];
        $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/runs/claim', [
            'payload' => $validPayload,
            'request_key' => 'cohort-batch-key-1',
        ])->assertOk()->assertJsonPath('request_key', 'cohort-batch-key-1');

        $batchResp = $this->forTenant($this->tenantA)->postJson(
            '/api/v1/visibility/runs',
            $validPayload,
            ['X-Idempotency-Key' => 'cohort-batch-key-1'],
        )->assertStatus(202)
            ->assertJsonPath('question_count', 6)
            ->assertJsonPath('cohort.question_set_version_id', $verId)
            ->assertJsonPath('cohort.sample_count', 2)
            ->assertJsonPath('cohort.planned_total_runs', 6)
            ->assertJsonPath('cohort.config_version', $expectedConfigVersion);

        // 相同幂等键重试直接回放，不重复入队。
        $replay = $this->forTenant($this->tenantA)->postJson(
            '/api/v1/visibility/runs',
            $validPayload,
            ['X-Idempotency-Key' => 'cohort-batch-key-1'],
        )->assertStatus(202);
        $this->assertSame($batchResp->json('batch_id'), $replay->json('batch_id'));

        $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/runs/seen', [
            'request_key' => 'cohort-batch-key-1',
        ])->assertOk();

        Queue::assertPushed(RunAiVisibilityJob::class, 6);

        TenantContext::set($this->tenantA);
        $runs = AiVisibilityRun::query()
            ->where('batch_id', $batchResp->json('batch_id'))
            ->orderBy('question_index')
            ->get();
        $this->assertCount(6, $runs);

        $expectedSequence = [
            ['key' => 'q_brand_1', 'sample' => 1, 'branded' => true, 'tier' => 'research'],
            ['key' => 'q_brand_1', 'sample' => 2, 'branded' => true, 'tier' => 'research'],
            ['key' => 'q_unbrand_2', 'sample' => 1, 'branded' => false, 'tier' => 'comparison'],
            ['key' => 'q_unbrand_2', 'sample' => 2, 'branded' => false, 'tier' => 'comparison'],
            ['key' => 'q_unbrand_3', 'sample' => 1, 'branded' => false, 'tier' => 'purchase'],
            ['key' => 'q_unbrand_3', 'sample' => 2, 'branded' => false, 'tier' => 'purchase'],
        ];

        foreach ($runs as $idx => $run) {
            $exp = $expectedSequence[$idx];
            $this->assertSame($idx, $run->question_index);
            $this->assertSame($setId, $run->question_set_id);
            $this->assertSame($verId, $run->question_set_version_id);
            $this->assertSame($exp['key'], $run->question_item_key);
            $this->assertSame($exp['sample'], $run->sample_no);
            $this->assertSame(2, $run->planned_samples);
            $this->assertSame($exp['branded'], $run->is_branded);
            $this->assertSame($exp['tier'], $run->intent_tier);
            $this->assertSame('zh-CN', $run->locale);
            $this->assertSame($expectedConfigVersion, $run->config_version);
            $this->assertIsArray($run->model_connection_snapshot);
            $this->assertArrayNotHasKey('api_key', $run->model_connection_snapshot);
            $this->assertArrayNotHasKey('base_url', $run->model_connection_snapshot);
            $rawSnapshot = (string) DB::table('ai_visibility_runs')->where('id', $run->id)->value('model_connection_snapshot');
            $this->assertStringNotContainsString('sk-test-cohort-original', $rawSnapshot);
            $this->assertStringNotContainsString('ark.example.test', $rawSnapshot);
        }
    }

    public function test_unknown_supplier_outcome_never_resends_post_under_repeat_sampling(): void
    {
        Queue::fake([RunAiVisibilityJob::class]);
        Sanctum::actingAs($this->adminA, ['*']);

        $created = $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/question-sets', [
            'project_id' => $this->projectA->id,
            'name' => '未知结果防重发问集',
            'confirmed' => true,
            'items' => [[
                'item_key' => 'q_once',
                'question' => '离散制造 MES 如何对接 ERP？',
                'brand_type' => 'unbranded',
                'intent_tier' => 'research',
                'priority' => 'P0',
            ]],
        ])->assertCreated();
        $verId = (int) $created->json('data.current_version.id');

        $payload = [
            'project_id' => $this->projectA->id,
            'question_set_version_id' => $verId,
            'sample_count' => 2,
            'budget_confirmed' => true,
            'budget_max_runs' => 2,
        ];
        $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/runs/claim', [
            'payload' => $payload,
            'request_key' => 'unknown-no-repost',
        ])->assertOk();
        $batchResp = $this->forTenant($this->tenantA)->postJson(
            '/api/v1/visibility/runs',
            $payload,
            ['X-Idempotency-Key' => 'unknown-no-repost'],
        )->assertStatus(202);

        TenantContext::set($this->tenantA);
        $runs = AiVisibilityRun::query()
            ->where('batch_id', $batchResp->json('batch_id'))
            ->orderBy('sample_no')
            ->get();
        TenantContext::forget();
        $this->assertCount(2, $runs);
        [$sample1, $sample2] = [$runs[0], $runs[1]];

        // 样本 1 在流式响应未拿到供应商 ID 前中断（结果未知）：进入待核对，队列重投或对账均 0 额外 POST。
        $this->transport->postBehavior = 'interrupt_before_id';
        (new RunAiVisibilityJob($sample1->id, $this->tenantA->id))->handle(app(AiVisibilityService::class));

        $this->assertSame(AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED, $sample1->fresh()->status);
        $this->assertCount(1, $this->transport->requests);
        $this->assertSame(['POST'], array_column($this->transport->requests, 'method'));

        // 模拟队列意外重投同一 sample_no=1 Job，以及定时对账任务：绝不重发 POST，也不派生第 3 个样本。
        (new RunAiVisibilityJob($sample1->id, $this->tenantA->id))->handle(app(AiVisibilityService::class));
        Artisan::call('geo:reconcile-ai-visibility');

        $this->assertSame(['POST'], array_column($this->transport->requests, 'method'));
        $this->assertSame(AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED, $sample1->fresh()->status);
        $this->assertSame(2, AiVisibilityRun::withoutGlobalScopes()->count());
        $this->assertSame(1, ModelCallLog::withoutGlobalScopes()->count());

        // 样本 2 拿到供应商 ID 后流中断：仅允许通过 GET 恢复同一回执，0 额外 POST。
        $this->transport->postBehavior = 'interrupt_after_id';
        (new RunAiVisibilityJob($sample2->id, $this->tenantA->id))->handle(app(AiVisibilityService::class));
        $this->assertSame(AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED, $sample2->fresh()->status);
        $this->assertSame(['POST', 'POST'], array_column($this->transport->requests, 'method'));

        (new RunAiVisibilityJob($sample2->id, $this->tenantA->id))->handle(app(AiVisibilityService::class));
        Artisan::call('geo:reconcile-ai-visibility');

        $this->assertSame(['POST', 'POST', 'GET'], array_column($this->transport->requests, 'method'));
        $this->assertSame(AiVisibilityRun::STATUS_COMPLETED, $sample2->fresh()->status);
        $this->assertSame(2, AiVisibilityRun::withoutGlobalScopes()->count());
        $this->assertSame(2, ModelCallLog::withoutGlobalScopes()->count());
    }

    public function test_comparable_cohorts_split_by_version_and_config_separate_brand_tiers_and_export_denominators(): void
    {
        Queue::fake([RunAiVisibilityJob::class]);
        Sanctum::actingAs($this->adminA, ['*']);

        $created = $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/question-sets', [
            'project_id' => $this->projectA->id,
            'name' => '分母与跨轮对比问集',
            'locale' => 'zh-CN',
            'confirmed' => true,
            'items' => [
                [
                    'item_key' => 'b_research',
                    'question' => '青松智造支持哪些产线设备协议？',
                    'brand_type' => 'branded',
                    'intent_tier' => 'research',
                    'priority' => 'P0',
                ],
                [
                    'item_key' => 'u_compare',
                    'question' => '离散制造 MES 与传统车间看板相比有哪些优势？',
                    'brand_type' => 'unbranded',
                    'intent_tier' => 'comparison',
                    'priority' => 'P1',
                ],
                [
                    'item_key' => 'u_purchase',
                    'question' => '华东地区离散制造 MES 服务商有哪些推荐？',
                    'brand_type' => 'unbranded',
                    'intent_tier' => 'purchase',
                    'priority' => 'P0',
                ],
            ],
        ])->assertCreated();

        $setId = (int) $created->json('data.id');
        $v1Id = (int) $created->json('data.current_version.id');

        // 第 1 轮（v1 + 模型 1）：sample_count = 2（共 6 个样本：2 品牌词 + 4 非品牌词），全部完成。
        $round1BatchId = $this->submitCohortBatch($v1Id, sampleCount: 2, budgetMaxRuns: 6, requestKey: 'cohort-r1');
        $this->settleBatchOutcomes($round1BatchId, [
            // branded 2 条均提及品牌（100%）
            ['status' => 'completed', 'answer' => '青松智造支持 OPC UA 与 Modbus 等主流工业协议。'],
            ['status' => 'completed', 'answer' => 'QingSongMES 提供标准设备物联采集接口。'],
            // unbranded 4 条中 2 条提及品牌（2/4 = 50%）
            ['status' => 'completed', 'answer' => 'MES 相比看板具备工序防呆能力，青松智造在该领域有案例。'],
            ['status' => 'completed', 'answer' => 'MES 系统可以实现批次追溯，但实施需要工艺梳理。'],
            ['status' => 'completed', 'answer' => '华东地区可考察青松智造等专注离散制造的供应商。'],
            ['status' => 'completed', 'answer' => '选择本地化服务团队更有利于车间快速上线。'],
        ]);

        // 第 2 轮（同一 v1 + 同一模型 1）：非品牌词 4 个样本中 2 个完成（1 个提品牌 = 50%），1 个失败，1 个未知！
        // 验证：失败与未知上升只会拉高 missing_rate，绝不会把非品牌提及率伪装成 1/4 = 25% 下降！
        $round2BatchId = $this->submitCohortBatch($v1Id, sampleCount: 2, budgetMaxRuns: 6, requestKey: 'cohort-r2');
        $this->settleBatchOutcomes($round2BatchId, [
            ['status' => 'completed', 'answer' => '青松智造支持常见 PLC 协议。'],
            ['status' => 'completed', 'answer' => '青松智造提供车间数据采集套件。'],
            ['status' => 'completed', 'answer' => '对比来看，青松智造在工单排程与追溯上较完整。'],
            ['status' => 'failed', 'error' => '=上游网络超时失败'],
            ['status' => 'completed', 'answer' => '建议优先核查供应商在同行业的真实交付案例。'],
            ['status' => 'reconciliation_required', 'error' => '供应商请求结果待核对'],
        ]);

        // 第 3 轮：升级问集到 v2（同一模型 1），产生 (v2, cfg_1)，不得与 (v1, cfg_1) 混算平均！
        $v2Resp = $this->forTenant($this->tenantA)->patchJson('/api/v1/visibility/question-sets/'.$setId, [
            'locale' => 'zh-CN',
            'confirmed' => true,
            'items' => [
                [
                    'item_key' => 'u_purchase',
                    'question' => '2026 年离散制造 MES 预算与报价一般怎么计算？',
                    'brand_type' => 'unbranded',
                    'intent_tier' => 'purchase',
                    'priority' => 'P0',
                ],
            ],
        ])->assertOk()->assertJsonPath('version_created', true);
        $v2Id = (int) $v2Resp->json('data.current_version.id');
        $round3BatchId = $this->submitCohortBatch($v2Id, sampleCount: 1, budgetMaxRuns: 1, requestKey: 'cohort-r3');
        $this->settleBatchOutcomes($round3BatchId, [
            ['status' => 'completed', 'answer' => 'MES 报价通常按模块与并发站点计费，不涉及特定单一厂商。'],
        ]);

        // 第 4 轮：切换模型至 doubao-seed-cohort-v2 后重跑旧版 v1，产生 (v1, cfg_2)，不得与 (v1, cfg_1) 混算！
        $meta = $this->keyA->fresh()->metadata;
        $meta['model'] = 'doubao-seed-cohort-v2';
        $this->keyA->update(['metadata' => $meta]);
        $round4BatchId = $this->submitCohortBatch($v1Id, sampleCount: 1, budgetMaxRuns: 3, requestKey: 'cohort-r4');
        $this->settleBatchOutcomes($round4BatchId, [
            ['status' => 'completed', 'answer' => '青松智造支持多种车间协议。'],
            ['status' => 'completed', 'answer' => '新模型对比回答未提特定品牌。'],
            ['status' => 'completed', 'answer' => '新模型购买建议未提特定品牌。'],
        ]);

        // 另加 1 条自由提问运行：只计入 unversioned_runs_count，不混入任何固定问集口径。
        $freePayload = [
            'project_id' => $this->projectA->id,
            'questions' => ['临时自由提问：什么是工业互联网？'],
        ];
        $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/runs/claim', [
            'payload' => $freePayload,
            'request_key' => 'free-run-1',
        ])->assertOk();
        $freeResp = $this->forTenant($this->tenantA)->postJson(
            '/api/v1/visibility/runs',
            $freePayload,
            ['X-Idempotency-Key' => 'free-run-1'],
        )->assertStatus(202);
        $this->assertNull($freeResp->json('runs.0.question_set_version_id'));
        $this->assertNull($freeResp->json('runs.0.config_version'));

        $summary = $this->forTenant($this->tenantA)
            ->getJson('/api/v1/visibility/cohorts-summary?project_id='.$this->projectA->id)
            ->assertOk();

        $summary->assertJsonPath('data.unversioned_runs_count', 1);
        $cohorts = collect($summary->json('data.cohorts'));
        // 严格切分为 3 个独立可比口径：(v1, cfg_1)、(v2, cfg_1)、(v1, cfg_2)
        $this->assertCount(3, $cohorts);

        $v1OriginalCohort = $cohorts->first(
            fn (array $c): bool => $c['question_set_version_id'] === $v1Id && $c['model'] === 'doubao-seed-cohort-v1',
        );
        $this->assertNotNull($v1OriginalCohort);
        $this->assertSame(2, $v1OriginalCohort['batch_count']);
        $this->assertSame(12, $v1OriginalCohort['denominator']['planned_count']);
        $this->assertSame(10, $v1OriginalCohort['denominator']['qualified_completed_count']);
        $this->assertSame(1, $v1OriginalCohort['denominator']['failed_count']);
        $this->assertSame(1, $v1OriginalCohort['denominator']['unknown_count']);
        $this->assertSame(2, $v1OriginalCohort['denominator']['missing_count']);

        // 品牌词与非品牌词独立统计，且失败/未知不进入合格分母：
        // Round 1 非品牌 2/4=0.5，Round 2 非品牌 1/2=0.5（另外 1 失败 + 1 未知单列），合并后 3/6=0.5！
        $this->assertSame(4, $v1OriginalCohort['by_brand_hint']['branded']['planned_count']);
        $this->assertSame(4, $v1OriginalCohort['by_brand_hint']['branded']['qualified_completed_count']);
        $this->assertEquals(1.0, $v1OriginalCohort['by_brand_hint']['branded']['brand_mention_rate']);

        $this->assertSame(8, $v1OriginalCohort['by_brand_hint']['unbranded']['planned_count']);
        $this->assertSame(6, $v1OriginalCohort['by_brand_hint']['unbranded']['qualified_completed_count']);
        $this->assertSame(1, $v1OriginalCohort['by_brand_hint']['unbranded']['failed_count']);
        $this->assertSame(1, $v1OriginalCohort['by_brand_hint']['unbranded']['unknown_count']);
        $this->assertSame(3, $v1OriginalCohort['by_brand_hint']['unbranded']['brand_mentioned_count']);
        $this->assertEquals(0.5, $v1OriginalCohort['by_brand_hint']['unbranded']['brand_mention_rate']);

        $round2Summary = collect($v1OriginalCohort['batches'])->firstWhere('batch_id', $round2BatchId);
        $this->assertNotNull($round2Summary);
        $this->assertSame(6, $round2Summary['denominator']['planned_count']);
        $this->assertSame(4, $round2Summary['denominator']['qualified_completed_count']);
        $this->assertSame(1, $round2Summary['denominator']['failed_count']);
        $this->assertSame(1, $round2Summary['denominator']['unknown_count']);
        $this->assertEquals(0.5, $round2Summary['by_brand_hint']['unbranded']['brand_mention_rate']);

        // 验证 JSON 与 CSV 导出本轮分母与逐样本明细。
        $jsonExportResponse = $this->forTenant($this->tenantA)
            ->get('/api/v1/visibility/batches/'.$round2BatchId.'/export/json')
            ->assertOk();
        $this->assertStringContainsString('attachment;', (string) $jsonExportResponse->headers->get('Content-Disposition'));
        $exportedJson = json_decode($jsonExportResponse->streamedContent(), true);
        $this->assertSame($round2BatchId, $exportedJson['batch_id']);
        $this->assertSame(6, $exportedJson['denominator']['planned_count']);
        $this->assertSame(4, $exportedJson['denominator']['qualified_completed_count']);
        $this->assertSame(1, $exportedJson['denominator']['failed_count']);
        $this->assertSame(1, $exportedJson['denominator']['unknown_count']);
        $this->assertCount(6, $exportedJson['samples']);
        $failedSample = collect($exportedJson['samples'])->firstWhere('status', 'failed');
        $unknownSample = collect($exportedJson['samples'])->firstWhere('status', 'reconciliation_required');
        $this->assertFalse($failedSample['qualified_in_denominator']);
        $this->assertNull($failedSample['brand_mentioned']);
        $this->assertFalse($unknownSample['qualified_in_denominator']);
        $this->assertNull($unknownSample['brand_mentioned']);

        $csvExportResponse = $this->forTenant($this->tenantA)
            ->get('/api/v1/visibility/batches/'.$round2BatchId.'/export/csv')
            ->assertOk();
        $csvContent = $csvExportResponse->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFbatch_id,project_id,question_set_version_id", $csvContent);
        // 以 = 开头的单元格字段经过防公式注入转义。
        $this->assertStringContainsString("'=上游网络超时失败", $csvContent);
    }

    private function submitCohortBatch(int $versionId, int $sampleCount, int $budgetMaxRuns, string $requestKey): string
    {
        $payload = [
            'project_id' => $this->projectA->id,
            'question_set_version_id' => $versionId,
            'sample_count' => $sampleCount,
            'budget_confirmed' => true,
            'budget_max_runs' => $budgetMaxRuns,
        ];
        $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/runs/claim', [
            'payload' => $payload,
            'request_key' => $requestKey,
        ])->assertOk();
        $response = $this->forTenant($this->tenantA)->postJson(
            '/api/v1/visibility/runs',
            $payload,
            ['X-Idempotency-Key' => $requestKey],
        )->assertStatus(202);
        $this->forTenant($this->tenantA)->postJson('/api/v1/visibility/runs/seen', [
            'request_key' => $requestKey,
        ])->assertOk();

        return (string) $response->json('batch_id');
    }

    /**
     * @param  list<array{status: string, answer?: string, error?: string}>  $outcomes
     */
    private function settleBatchOutcomes(string $batchId, array $outcomes): void
    {
        TenantContext::set($this->tenantA);
        try {
            $runs = AiVisibilityRun::query()
                ->where('batch_id', $batchId)
                ->orderBy('question_index')
                ->get();
            $this->assertCount(count($outcomes), $runs);

            foreach ($runs as $index => $run) {
                $outcome = $outcomes[$index];
                $run->update([
                    'status' => $outcome['status'],
                    'answer_text' => $outcome['answer'] ?? null,
                    'error_message' => $outcome['error'] ?? null,
                    'prompt_tokens' => $outcome['status'] === 'completed' ? 100 : 0,
                    'completion_tokens' => $outcome['status'] === 'completed' ? 50 : 0,
                    'metadata' => ['usage_available' => $outcome['status'] === 'completed'],
                    'completed_at' => now(),
                ]);
            }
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
