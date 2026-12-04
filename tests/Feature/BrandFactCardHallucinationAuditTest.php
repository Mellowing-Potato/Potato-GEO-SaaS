<?php

namespace Tests\Feature;

use App\Models\AiVisibilityRun;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeDocument;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Models\ProjectFactAuditRun;
use App\Models\ProjectFactConflict;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Knowledge\KnowledgeDeletion;
use App\Services\Knowledge\WorkspaceKnowledgePurge;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

class BrandFactCardHallucinationAuditTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $anchorTime;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();
        config([
            'app.tenant_domain' => 'geo.example.test',
            'geo.visibility_panel_enabled' => true,
        ]);

        // 锚定固定时间基准，避免跨整秒排序抖动（LESSONS.md R11）。
        $this->anchorTime = CarbonImmutable::now('UTC')->startOfSecond();
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_fact_card_evidence_gate_approval_version_increment_and_public_export_boundary(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('facts-lifecycle');
        $project = $this->createProjectFor($tenant, $admin, '青岚协作', 'https://qinglan.example.com');
        $otherProject = $this->createProjectFor($tenant, $admin, '北辰制造', 'https://beichen.example.com');

        [$base, $doc] = $this->seedKnowledgeDoc($tenant, $project, $admin, '青岚官网产品手册 v2');
        [, $otherDoc] = $this->seedKnowledgeDoc($tenant, $otherProject, $admin, '北辰机密方案');

        Sanctum::actingAs($admin, ['*']);

        // 1. 无证据事实卡允许保存草稿，但禁止审批为生效真值。
        $draftRes = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/fact-cards", [
            'fact_type' => 'pricing',
            'subject' => '青岚协作',
            'predicate' => '年度起步价格',
            'fact_value' => '999 元/年',
            'numeric_value' => 999,
            'unit' => '元/年',
            'evidence_tier' => 'none',
            'is_public_exportable' => true,
        ])->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $draftId = (int) $draftRes->json('data.id');
        $this->assertSame('draft', $draftRes->json('data.review_status'));
        $this->assertFalse($draftRes->json('data.has_valid_evidence'));

        $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/fact-cards/{$draftId}/review", ['action' => 'approve'])
            ->assertStatus(422);

        // 2. 禁止跨项目绑定知识库文档。
        $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/fact-cards", [
            'fact_type' => 'product_scope',
            'subject' => '青岚协作',
            'predicate' => '部署形态',
            'fact_value' => '仅支持私有化自部署',
            'evidence_tier' => 'self_reported',
            'evidence_document_id' => $otherDoc->id,
        ])->assertStatus(422);

        // 3. 绑定本项目知识文档（私有）并审批，但未勾选公开导出。
        $privateCardRes = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/fact-cards", [
            'fact_type' => 'product_scope',
            'subject' => '青岚协作',
            'predicate' => '部署形态',
            'fact_value' => '仅支持私有化自部署',
            'evidence_tier' => 'self_reported',
            'evidence_document_id' => $doc->id,
            'is_public_exportable' => false,
        ])->assertCreated();
        $privateCardId = (int) $privateCardRes->json('data.id');

        $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/fact-cards/{$privateCardId}/review", ['action' => 'approve'])
            ->assertOk();

        // 4. 创建第三方独立证据 + 公开可导出卡片并审批；实质修改递增版本号。
        $publicCardRes = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/fact-cards", [
            'fact_type' => 'official_website',
            'subject' => '青岚协作',
            'predicate' => '官方网站',
            'fact_value' => 'https://qinglan.example.com',
            'evidence_tier' => 'third_party',
            'evidence_url' => 'https://registry.example.com/qinglan',
            'evidence_document_id' => $doc->id,
            'expires_at' => $this->anchorTime->addDays(90)->format('Y-m-d'),
            'is_public_exportable' => true,
        ])->assertCreated();
        $publicCardId = (int) $publicCardRes->json('data.id');
        $this->assertSame(1, $publicCardRes->json('data.version_number'));

        $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/fact-cards/{$publicCardId}/review", ['action' => 'approve'])
            ->assertOk();

        $updatedRes = $this->forTenant($tenant)
            ->patchJson("/api/v1/projects/{$project->id}/fact-cards/{$publicCardId}", [
                'aliases' => ['QingLanWork', '青岚'],
            ])->assertOk();
        $this->assertSame(2, $updatedRes->json('data.version_number'));

        // 5. 创建已过期事实卡：禁止审批通过。
        $expiredCardRes = $this->forTenant($tenant)->postJson("/api/v1/projects/{$project->id}/fact-cards", [
            'fact_type' => 'qualification',
            'subject' => '青岚协作',
            'predicate' => '年度奖项',
            'fact_value' => '2024 推荐工具',
            'evidence_tier' => 'third_party',
            'evidence_url' => 'https://awards.example.com/2024',
            'expires_at' => $this->anchorTime->subDays(1)->format('Y-m-d'),
            'is_public_exportable' => true,
        ])->assertCreated();
        $expiredCardId = (int) $expiredCardRes->json('data.id');

        $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/fact-cards/{$expiredCardId}/review", ['action' => 'approve'])
            ->assertStatus(422);

        // 6. 公开导出 JSON 与 Markdown：仅导出 is_public_exportable=true 且已审批未过期卡片，绝不泄出私有知识文档信息。
        $exportJsonRes = $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/fact-cards/export/json")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $exported = json_decode((string) $exportJsonRes->getContent(), true);
        $this->assertSame(1, $exported['exported_count']);
        $this->assertSame($publicCardId, $exported['facts'][0]['fact_id']);
        $this->assertSame(2, $exported['facts'][0]['version']);
        $this->assertSame('third_party', $exported['facts'][0]['evidence_tier']);
        $this->assertArrayNotHasKey('evidence_document_id', $exported['facts'][0]);
        $this->assertArrayNotHasKey('evidence_document_title', $exported['facts'][0]);
        $this->assertStringNotContainsString('青岚官网产品手册', (string) $exportJsonRes->getContent());

        $exportMdRes = $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/fact-cards/export/markdown")
            ->assertOk();
        $this->assertStringContainsString('https://qinglan.example.com', (string) $exportMdRes->getContent());
        $this->assertStringNotContainsString('仅支持私有化自部署', (string) $exportMdRes->getContent());

        Http::assertNothingSent();
    }

    public function test_deterministic_hallucination_audit_rules_denominator_human_review_and_immutability(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('facts-audit');
        $project = $this->createProjectFor($tenant, $admin, '青岚协作', 'https://qinglan.example.com');

        Sanctum::actingAs($admin, ['*']);

        // 1. 审批三条有效真值卡：官网、价格、产品范围（含常见误述）
        $websiteId = $this->createAndApproveCard($tenant, $project, [
            'fact_type' => 'official_website',
            'subject' => '青岚协作',
            'predicate' => '官方网站',
            'fact_value' => 'https://qinglan.example.com',
            'evidence_tier' => 'self_reported',
            'evidence_url' => 'https://qinglan.example.com/about',
        ]);

        $pricingId = $this->createAndApproveCard($tenant, $project, [
            'fact_type' => 'pricing',
            'subject' => '青岚协作',
            'predicate' => '年度起步价格',
            'fact_value' => '999 元/年',
            'numeric_value' => 999,
            'unit' => '元/年',
            'evidence_tier' => 'self_reported',
            'evidence_url' => 'https://qinglan.example.com/pricing',
        ]);

        $scopeId = $this->createAndApproveCard($tenant, $project, [
            'fact_type' => 'product_scope',
            'subject' => '青岚协作',
            'predicate' => '部署形态',
            'fact_value' => '仅支持私有化自部署',
            'forbidden_claims' => ['提供云端托管 SaaS'],
            'evidence_tier' => 'third_party',
            'evidence_url' => 'https://review.example.com/qinglan',
        ]);

        // 2. 另建一条已过期（模拟已审批后自然过期）卡片与一条草稿卡：均绝不能参与自动判错。
        TenantContext::set($tenant);
        ProjectBrandFactCard::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'fact_type' => 'pricing',
            'subject' => '青岚协作',
            'predicate' => '旧版测试价',
            'fact_value' => '199 元/年',
            'numeric_value' => 199,
            'unit' => '元/年',
            'evidence_tier' => 'self_reported',
            'evidence_url' => 'https://qinglan.example.com/old',
            'expires_at' => $this->anchorTime->subDays(3)->format('Y-m-d'),
            'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
            'reviewed_by' => $admin->id,
            'reviewed_at' => $this->anchorTime->subDays(10),
        ]);
        TenantContext::forget();

        // 3. 写入监测运行：2 条合格 completed 回答 + 1 条 failed + 1 条 reconciliation_required（必须从分母跳过）
        $runConflict = $this->seedRun($tenant, $project, $admin, [
            'question' => '青岚协作官网和价格是多少？',
            'answer_text' => '青岚协作官方网站为 https://fake-qinglan.example.com ，目前起步价格为 2999 元/年，并且提供云端托管 SaaS 服务。',
        ]);
        $runCleanAndUnmentioned = $this->seedRun($tenant, $project, $admin, [
            'question' => '市面上的开源协作工具有哪些？',
            'answer_text' => '常见开源工具有若干方案，本文仅介绍其他开源产品，不涉及目标品牌。',
        ]);
        $this->seedRun($tenant, $project, $admin, [
            'status' => AiVisibilityRun::STATUS_FAILED,
            'answer_text' => '青岚协作价格为 8888 元/年',
        ]);
        $this->seedRun($tenant, $project, $admin, [
            'status' => AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED,
            'answer_text' => '',
        ]);

        // 4. 执行确定性规则核查（0 次额外模型调用）
        $auditRes = $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/fact-audits", [])
            ->assertCreated();

        $auditData = $auditRes->json('data');
        $auditId = (int) $auditData['id'];

        $this->assertSame(2, $auditData['checked_runs_count']);
        $this->assertSame(2, $auditData['skipped_runs_count']);
        $this->assertSame(3, $auditData['active_facts_count']);
        $this->assertSame(1, $auditData['expired_or_unapproved_facts_count']);
        $this->assertSame(3, $auditData['suspected_conflict_count'], '官网域名、价格数值与禁用误述均应精准命中疑似错误');
        $this->assertSame(3, $auditData['not_mentioned_count'], '未提到品牌的回答必须计入未覆盖而非错误');
        $this->assertSame(0, $auditData['summary_payload']['model_calls_made']);

        $conflictsByCardAndRun = [];
        foreach ($auditData['conflicts'] as $item) {
            $conflictsByCardAndRun[$item['fact_card_id'].':'.$item['visibility_run_id']] = $item;
        }

        $websiteConflict = $conflictsByCardAndRun[$websiteId.':'.$runConflict->id];
        $this->assertSame('suspected_error', $websiteConflict['verdict']);
        $this->assertSame('official_domain_mismatch', $websiteConflict['rule_code']);
        $this->assertSame('fake-qinglan.example.com', $websiteConflict['observed_claim']);

        $pricingConflict = $conflictsByCardAndRun[$pricingId.':'.$runConflict->id];
        $this->assertSame('suspected_error', $pricingConflict['verdict']);
        $this->assertSame('numeric_value_mismatch', $pricingConflict['rule_code']);

        $scopeConflict = $conflictsByCardAndRun[$scopeId.':'.$runConflict->id];
        $this->assertSame('suspected_error', $scopeConflict['verdict']);
        $this->assertSame('forbidden_claim_matched', $scopeConflict['rule_code']);

        $unmentioned = $conflictsByCardAndRun[$websiteId.':'.$runCleanAndUnmentioned->id];
        $this->assertSame('not_mentioned', $unmentioned['verdict']);

        // 5. 人工复核裁决，并验证删除事实卡后历史冲突快照保持不变、核查批次快照不可原地篡改。
        $this->forTenant($tenant)
            ->patchJson("/api/v1/projects/{$project->id}/fact-conflicts/{$pricingConflict['id']}", [
                'human_status' => ProjectFactConflict::HUMAN_CONFIRMED,
                'human_note' => '确认模型把起步价 999 误报成 2999，已排期更新定价页首段。',
                'remediation_target_url' => 'https://qinglan.example.com/pricing',
            ])->assertOk()
            ->assertJsonPath('data.human_status', ProjectFactConflict::HUMAN_CONFIRMED);

        $this->forTenant($tenant)
            ->deleteJson("/api/v1/projects/{$project->id}/fact-cards/{$pricingId}")
            ->assertOk();

        $reloaded = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/fact-audits/{$auditId}?verdict=suspected_error")
            ->assertOk();
        $this->assertCount(3, $reloaded->json('data.conflicts'));

        $this->expectException(LogicException::class);
        $auditModel = ProjectFactAuditRun::withoutGlobalScopes()->findOrFail($auditId);
        $auditModel->update(['checked_runs_count' => 999]);
    }

    public function test_r5_reindex_preserves_fact_source_id_and_r6_purge_demotes_knowledge_only_cards(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('facts-kb-sync');
        $project = $this->createProjectFor($tenant, $admin, '远山工控', 'https://yuanshan.example.com');
        [$base, $docA] = $this->seedKnowledgeDoc($tenant, $project, $admin, '远山交付手册');
        [, $docB] = $this->seedKnowledgeDoc($tenant, $project, $admin, '远山质保白皮书');

        Sanctum::actingAs($admin, ['*']);

        // 卡片 1：仅依赖知识文档 docA（无独立公开 URL）
        $docOnlyId = $this->createAndApproveCard($tenant, $project, [
            'fact_type' => 'metric_claim',
            'subject' => '远山工控',
            'predicate' => '标准交付周期',
            'fact_value' => '14 天',
            'numeric_value' => 14,
            'unit' => '天',
            'evidence_tier' => 'self_reported',
            'evidence_document_id' => $docA->id,
        ]);

        // 卡片 2：同时挂知识文档 docB 与独立公开 URL
        $dualEvidenceId = $this->createAndApproveCard($tenant, $project, [
            'fact_type' => 'metric_claim',
            'subject' => '远山工控',
            'predicate' => '质保年限',
            'fact_value' => '36 个月',
            'numeric_value' => 36,
            'unit' => '个月',
            'evidence_tier' => 'self_reported',
            'evidence_url' => 'https://yuanshan.example.com/warranty',
            'evidence_document_id' => $docB->id,
        ]);

        // R5 模拟代际切换（仅递增 active_embedding_generation 与写入影子向量表，不删 KnowledgeDocument）：
        // 事实卡来源 ID 与审批状态必须保持完整不变。
        $tenant->update(['active_embedding_generation' => 2]);
        $docA->update(['embedding_generation' => 2]);

        $afterR5 = ProjectBrandFactCard::withoutGlobalScopes()->findOrFail($docOnlyId);
        $this->assertSame($docA->id, $afterR5->evidence_document_id);
        $this->assertSame(ProjectBrandFactCard::SOURCE_STATUS_INTACT, $afterR5->evidence_source_status);
        $this->assertSame(ProjectBrandFactCard::REVIEW_APPROVED, $afterR5->review_status);

        // R6 清空预览必须报告受影响的衍生事实卡数量（2 条）
        TenantContext::set($tenant);
        $purge = app(WorkspaceKnowledgePurge::class);
        $preview = $purge->preview($tenant, $admin);
        $this->assertSame(2, $preview['counts']['affected_fact_cards_count']);

        // 执行 R6 工作区一键清空
        $result = $purge->execute($tenant, $admin, $preview['confirm_text'], $preview['confirmation_token']);
        $this->assertSame(2, $result['affected_fact_cards_count']);
        TenantContext::forget();

        // 仅依赖知识文档的卡片 1 保留文字但自动降级为 needs_revalidation 且失去真值资格；
        // 拥有独立公开 URL 的卡片 2 保持 approved 有效真值，但标注原知识文档已随清空撤除。
        $card1 = ProjectBrandFactCard::withoutGlobalScopes()->findOrFail($docOnlyId);
        $this->assertNull($card1->evidence_document_id);
        $this->assertSame('远山交付手册', $card1->evidence_document_title);
        $this->assertSame(ProjectBrandFactCard::SOURCE_STATUS_WORKSPACE_PURGED, $card1->evidence_source_status);
        $this->assertSame(ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION, $card1->review_status);
        $this->assertFalse($card1->isActiveGroundTruth());

        $card2 = ProjectBrandFactCard::withoutGlobalScopes()->findOrFail($dualEvidenceId);
        $this->assertNull($card2->evidence_document_id);
        $this->assertSame(ProjectBrandFactCard::SOURCE_STATUS_WORKSPACE_PURGED, $card2->evidence_source_status);
        $this->assertSame(ProjectBrandFactCard::REVIEW_APPROVED, $card2->review_status);
        $this->assertTrue($card2->isActiveGroundTruth());

        // 单篇文档删除亦触发 source_deleted 降级
        [, $docC] = $this->seedKnowledgeDoc($tenant, $project, $admin, '远山新材料');
        $docCId = $this->createAndApproveCard($tenant, $project, [
            'fact_type' => 'brand_identity',
            'subject' => '远山工控',
            'predicate' => '总部城市',
            'fact_value' => '苏州',
            'evidence_tier' => 'self_reported',
            'evidence_document_id' => $docC->id,
        ]);

        TenantContext::set($tenant);
        app(KnowledgeDeletion::class)->document($base, $docC);
        TenantContext::forget();

        $card3 = ProjectBrandFactCard::withoutGlobalScopes()->findOrFail($docCId);
        $this->assertNull($card3->evidence_document_id);
        $this->assertSame(ProjectBrandFactCard::SOURCE_STATUS_DELETED, $card3->evidence_source_status);
        $this->assertSame(ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION, $card3->review_status);
    }

    public function test_cross_tenant_and_cross_project_isolation_on_all_fact_card_and_audit_endpoints(): void
    {
        [$tenantA, $adminA] = $this->createTenantAdmin('facts-iso-a');
        [$tenantB, $adminB] = $this->createTenantAdmin('facts-iso-b');

        $projectA1 = $this->createProjectFor($tenantA, $adminA, '甲一品牌', 'https://a1.example.com');
        $projectA2 = $this->createProjectFor($tenantA, $adminA, '甲二品牌', 'https://a2.example.com');
        $projectB = $this->createProjectFor($tenantB, $adminB, '乙品牌', 'https://b.example.com');

        Sanctum::actingAs($adminA, ['*']);
        $cardA1 = $this->createAndApproveCard($tenantA, $projectA1, [
            'fact_type' => 'official_website',
            'subject' => '甲一品牌',
            'predicate' => '官网',
            'fact_value' => 'https://a1.example.com',
            'evidence_tier' => 'self_reported',
            'evidence_url' => 'https://a1.example.com',
            'is_public_exportable' => true,
        ]);
        $this->seedRun($tenantA, $projectA1, $adminA, [
            'question' => '甲一品牌官网是什么？',
            'answer_text' => '甲一品牌官网是 https://wrong-a1.example.com 。',
        ]);
        $auditA1Res = $this->forTenant($tenantA)
            ->postJson("/api/v1/projects/{$projectA1->id}/fact-audits", [])
            ->assertCreated();
        $auditA1Id = (int) $auditA1Res->json('data.id');
        $conflictA1Id = (int) $auditA1Res->json('data.conflicts.0.id');

        // 1. 同租户跨项目操作必须返回 404
        $this->forTenant($tenantA)->patchJson("/api/v1/projects/{$projectA2->id}/fact-cards/{$cardA1}", ['subject' => '篡改'])->assertNotFound();
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA2->id}/fact-cards/{$cardA1}/review", ['action' => 'archive'])->assertNotFound();
        $this->forTenant($tenantA)->deleteJson("/api/v1/projects/{$projectA2->id}/fact-cards/{$cardA1}")->assertNotFound();
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA2->id}/fact-audits/{$auditA1Id}")->assertNotFound();
        $this->forTenant($tenantA)->patchJson("/api/v1/projects/{$projectA2->id}/fact-conflicts/{$conflictA1Id}", ['human_status' => 'false_positive'])->assertNotFound();

        // 2. 跨租户全部端点必须返回 404
        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)->getJson("/api/v1/projects/{$projectA1->id}/fact-cards")->assertNotFound();
        $this->forTenant($tenantB)->get("/api/v1/projects/{$projectA1->id}/fact-cards/export/json")->assertNotFound();
        $this->forTenant($tenantB)->postJson("/api/v1/projects/{$projectA1->id}/fact-cards", [
            'fact_type' => 'custom', 'subject' => 'X', 'predicate' => 'Y', 'fact_value' => 'Z',
        ])->assertNotFound();
        $this->forTenant($tenantB)->patchJson("/api/v1/projects/{$projectA1->id}/fact-cards/{$cardA1}", ['subject' => '跨租户'])->assertNotFound();
        $this->forTenant($tenantB)->postJson("/api/v1/projects/{$projectA1->id}/fact-audits", [])->assertNotFound();
        $this->forTenant($tenantB)->getJson("/api/v1/projects/{$projectA1->id}/fact-audits/{$auditA1Id}")->assertNotFound();
        $this->forTenant($tenantB)->patchJson("/api/v1/projects/{$projectA1->id}/fact-conflicts/{$conflictA1Id}", ['human_status' => 'resolved'])->assertNotFound();
        $this->forTenant($tenantB)->getJson("/api/v1/projects/{$projectB->id}/fact-audits/{$auditA1Id}")->assertNotFound();
    }

    /** @return array{0: Tenant, 1: User} */
    private function createTenantAdmin(string $subdomain): array
    {
        $tenant = Tenant::query()->create([
            'subdomain' => $subdomain,
            'name' => '工作区-'.$subdomain,
            'plan' => 'basic',
            'status' => 'active',
        ]);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'phone' => FixtureIdentity::phone($subdomain),
            'role' => 'admin',
        ]);

        return [$tenant, $admin];
    }

    private function createProjectFor(Tenant $tenant, User $owner, string $brandName, string $brandUrl): Project
    {
        TenantContext::set($tenant);
        try {
            return Project::query()->create([
                'owner_id' => $owner->id,
                'name' => $brandName.' GEO 项目',
                'brand_name' => $brandName,
                'brand_url' => $brandUrl,
                'status' => 'active',
                'settings' => [],
            ]);
        } finally {
            TenantContext::forget();
        }
    }

    /** @return array{0: KnowledgeBase, 1: KnowledgeDocument} */
    private function seedKnowledgeDoc(Tenant $tenant, Project $project, User $uploader, string $title): array
    {
        TenantContext::set($tenant);
        try {
            $base = KnowledgeBase::query()
                ->where('tenant_id', $tenant->id)
                ->where('project_id', $project->id)
                ->first();
            if (! $base) {
                $base = KnowledgeBase::query()->create([
                    'tenant_id' => $tenant->id,
                    'project_id' => $project->id,
                    'name' => $project->name.' 知识库',
                    'status' => 'active',
                ]);
            }

            $doc = KnowledgeDocument::query()->create([
                'tenant_id' => $tenant->id,
                'knowledge_base_id' => $base->id,
                'project_id' => $project->id,
                'uploaded_by' => $uploader->id,
                'title' => $title,
                'source_type' => 'text',
                'status' => 'ready',
                'review_status' => 'approved',
                'chunk_count' => 1,
                'metadata' => [],
            ]);

            return [$base, $doc];
        } finally {
            TenantContext::forget();
        }
    }

    /** @param array<string, mixed> $payload */
    private function createAndApproveCard(Tenant $tenant, Project $project, array $payload): int
    {
        $res = $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/fact-cards", $payload)
            ->assertCreated();
        $id = (int) $res->json('data.id');
        $this->forTenant($tenant)
            ->postJson("/api/v1/projects/{$project->id}/fact-cards/{$id}/review", ['action' => 'approve'])
            ->assertOk();

        return $id;
    }

    /** @param array<string, mixed> $attributes */
    private function seedRun(Tenant $tenant, Project $project, User $user, array $attributes): AiVisibilityRun
    {
        TenantContext::set($tenant);
        try {
            $createdAt = $attributes['created_at'] ?? $this->anchorTime->subHours(1);

            return AiVisibilityRun::forceCreate(array_merge([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'user_id' => $user->id,
                'batch_id' => 'batch-fact-audit',
                'question_index' => 0,
                'question' => '默认核查问题？',
                'sample_no' => 1,
                'planned_samples' => 1,
                'locale' => 'zh-CN',
                'provider' => 'volces',
                'model' => 'doubao-seed-test',
                'status' => AiVisibilityRun::STATUS_COMPLETED,
                'search_call_count' => 1,
                'prompt_tokens' => 100,
                'completion_tokens' => 200,
                'metadata' => ['usage_available' => true],
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ], $attributes));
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
