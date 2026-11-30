<?php

namespace Tests\Feature;

use App\Models\AiVisibilityQuestionSet;
use App\Models\AiVisibilityQuestionSetItem;
use App\Models\AiVisibilityQuestionSetVersion;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\Article;
use App\Models\ArticlePublication;
use App\Models\ManualPublication;
use App\Models\Project;
use App\Models\ProjectPeriodicReport;
use App\Models\ProjectSiteAudit;
use App\Models\PublishingChannel;
use App\Models\SkillExecution;
use App\Models\Tenant;
use App\Models\TenantAiKey;
use App\Models\User;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\Support\FixtureIdentity;
use Tests\TestCase;

class ClientPeriodicReportTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $anchorTime;

    private bool $previousAutoDistribution = true;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'app.tenant_domain' => 'geo.example.test',
            'geo.visibility_panel_enabled' => true,
        ]);

        // 严格锚定固定时间基准，禁止在循环或分页构造中调用 now()->subSeconds()（LESSONS.md R11 口径）。
        $this->anchorTime = CarbonImmutable::now('UTC')->startOfSecond();
        $this->previousAutoDistribution = Article::$autoDistributionEnabled;
        Article::$autoDistributionEnabled = false;
    }

    protected function tearDown(): void
    {
        Article::$autoDistributionEnabled = $this->previousAutoDistribution;
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_empty_period_generates_honest_missing_data_snapshot_without_zero_percent_disguise_or_model_calls(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('periodic-empty');
        $project = $this->createProjectFor($tenant, $admin, '远山工控', 'https://yuanshan.example.com');

        $periodStart = $this->anchorTime->subDays(7)->format('Y-m-d');
        $periodEnd = $this->anchorTime->format('Y-m-d');

        Sanctum::actingAs($admin, ['*']);

        $createRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'notes_summary' => '本周完成官网基础信息梳理与词库准备。',
                'notes_limitations' => '客户尚未配置联网监测模型密钥，本期无采样记录。',
                'notes_next_actions' => '下周确认固定问集 v1 并启动首次可比采样。',
            ],
        )->assertCreated();

        $createRes->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $reportData = $createRes->json('data');
        $reportId = (int) $reportData['id'];

        $this->assertSame('missing_data', $reportData['monitoring_status']);
        $this->assertNull($reportData['coverage_rate'], '无样本时覆盖率必须为 null，严禁伪装成 0%');
        $this->assertNull($reportData['snapshot_payload']['monitoring']['denominator']['coverage_rate']);
        $this->assertNull($reportData['snapshot_payload']['monitoring']['strata']['unbranded']['sov']['entities'][0]['sov']);
        $this->assertNull($reportData['snapshot_payload']['monitoring']['strata']['unbranded']['sov']['entities'][0]['mention_rate']);
        $this->assertFalse($reportData['comparable']);
        $this->assertNull($reportData['snapshot_payload']['comparison']['deltas']);

        $htmlRes = $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/html")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $html = (string) $htmlRes->getContent();
        $this->assertStringContainsString('缺数 / 无样本', $html);
        $this->assertStringContainsString('样本回答声量（SOV）非市场份额', $html);
        $this->assertStringContainsString('供应商联网 API 采样边界', $html);
        $this->assertStringNotContainsString('0.0%', $html, '无监测样本时绝不能渲染 0.0% 假声量或假覆盖率');

        Http::assertNothingSent();
    }

    public function test_snapshot_immutability_and_strict_verified_public_link_vs_draft_separation(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('periodic-immutable');
        $project = $this->createProjectFor($tenant, $admin, '青岚协作', 'https://qinglan.example.com');

        Sanctum::actingAs($admin, ['*']);

        // 1. 人工确认品牌与竞品实体配置 v1
        $this->forTenant($tenant)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $project->id,
            'confirmed' => true,
            'brand_name' => '青岚协作',
            'brand_aliases' => ['QingLanWork'],
            'brand_domains' => ['qinglan.example.com'],
            'competitors' => [
                [
                    'key' => 'comp_xingyun',
                    'name' => '星云办公',
                    'aliases' => ['XingYunSuite'],
                    'domains' => ['xingyun.example.com'],
                ],
            ],
        ])->assertOk();

        // 2. 创建固定问集版本 v1
        [$qSet, $qVer1] = $this->createQuestionSetVersion($tenant, $project, $admin, '核心采购问集', 1, [
            ['key' => 'q1', 'question' => '制造业研发项目协同软件哪家好？', 'is_branded' => false, 'intent_tier' => 'comparison'],
            ['key' => 'q2', 'question' => '青岚协作私有化部署支持哪些系统？', 'is_branded' => true, 'intent_tier' => 'purchase'],
        ]);

        $inPeriodAt = $this->anchorTime->subDays(3);
        $periodStart = $this->anchorTime->subDays(6)->format('Y-m-d');
        $periodEnd = $this->anchorTime->subDays(1)->format('Y-m-d');

        // 3. 写入本周期监测运行：2 条非品牌合格（1 条提本品牌+竞品，1 条仅提竞品）+ 1 条品牌词合格 + 1 条失败 + 1 条未知 + 1 条未联网搜索
        $run1 = $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-main',
            'question_index' => 0,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'intent_tier' => 'comparison',
            'is_branded' => false,
            'sample_no' => 1,
            'planned_samples' => 2,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '主流研发协同工具包括青岚协作（详见 https://qinglan.example.com/docs/spec ）与星云办公。',
            'search_call_count' => 1,
            'created_at' => $inPeriodAt->subMinutes(30),
            'completed_at' => $inPeriodAt->subMinutes(29),
        ], [
            ['url' => 'https://qinglan.example.com/docs/spec', 'domain' => 'qinglan.example.com', 'title' => '青岚协作规格说明'],
            ['url' => 'https://review.example.org/devops-2026', 'domain' => 'review.example.org', 'title' => '第三方研发工具横评'],
        ]);

        $run2 = $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-main',
            'question_index' => 1,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'intent_tier' => 'comparison',
            'is_branded' => false,
            'sample_no' => 2,
            'planned_samples' => 2,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '不少中型团队会评估星云办公的标准版方案 [1]。',
            'search_call_count' => 1,
            'created_at' => $inPeriodAt->subMinutes(28),
            'completed_at' => $inPeriodAt->subMinutes(27),
        ], [
            ['url' => 'https://review.example.org/devops-2026', 'domain' => 'review.example.org', 'title' => '第三方研发工具横评'],
        ]);

        $run3 = $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-main',
            'question_index' => 2,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q2',
            'intent_tier' => 'purchase',
            'is_branded' => true,
            'sample_no' => 1,
            'planned_samples' => 1,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '青岚协作支持 Linux 与国产服务器私有化部署，详见 https://qinglan.example.com/deploy 。',
            'search_call_count' => 1,
            'created_at' => $inPeriodAt->subMinutes(25),
            'completed_at' => $inPeriodAt->subMinutes(24),
        ], [
            ['url' => 'https://qinglan.example.com/deploy', 'domain' => 'qinglan.example.com', 'title' => '私有化部署手册'],
        ]);

        // 异常/缺失样本（失败、未知待核对、未联网搜索）—— 必须单列而不混入品牌提及分母
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-main',
            'question_index' => 3,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q2',
            'intent_tier' => 'purchase',
            'is_branded' => true,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_FAILED,
            'error_message' => 'upstream timeout',
            'created_at' => $inPeriodAt->subMinutes(20),
        ]);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-main',
            'question_index' => 4,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q2',
            'intent_tier' => 'purchase',
            'is_branded' => true,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED,
            'created_at' => $inPeriodAt->subMinutes(18),
        ]);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-main',
            'question_index' => 5,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'intent_tier' => 'comparison',
            'is_branded' => false,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '未执行搜索的纯参数回答不应计入联网分母。',
            'search_call_count' => 0,
            'metadata' => ['search_performed' => false],
            'created_at' => $inPeriodAt->subMinutes(15),
            'completed_at' => $inPeriodAt->subMinutes(14),
        ]);

        // 4. 写入已完成工作：技能执行、官网体检、文章与真假发布记录对照
        TenantContext::set($tenant);
        SkillExecution::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'skill_id' => 'yao-geo-intent-miner',
            'skill_name' => 'GEO 搜索意图挖掘',
            'category' => 'geo-research',
            'status' => 'completed',
            'input_data' => [],
            'output_data' => [],
            'created_at' => $inPeriodAt->subHours(5),
            'updated_at' => $inPeriodAt->subHours(5),
        ]);
        SkillExecution::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'skill_id' => 'yao-geo-explainer-builder',
            'skill_name' => '解释型长文生成（失败不计完成）',
            'category' => 'geo-content',
            'status' => 'failed',
            'input_data' => [],
            'output_data' => [],
            'created_at' => $inPeriodAt->subHours(4),
            'updated_at' => $inPeriodAt->subHours(4),
        ]);

        ProjectSiteAudit::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'created_by' => $admin->id,
            'requested_url' => 'https://qinglan.example.com/',
            'final_url' => 'https://qinglan.example.com/',
            'http_status' => 200,
            'verdict' => ProjectSiteAudit::VERDICT_READY,
            'crawl_facts' => ['indexability' => ['has_noindex' => false], 'canonical' => ['status' => 'self']],
            'robots_diagnosis' => ['search_status' => 'all_allowed', 'training_status' => 'all_restricted'],
            'json_ld_diagnosis' => ['status' => 'ok'],
            'audited_at' => $inPeriodAt->subHours(3),
            'created_at' => $inPeriodAt->subHours(3),
            'updated_at' => $inPeriodAt->subHours(3),
        ]);

        $publishedArticle = Article::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => '青岚协作私有化选型全指南',
            'body_markdown' => '# 指南正文',
            'content_type' => 'explainer',
            'status' => Article::STATUS_PUBLISHED,
            'word_count' => 1800,
            'created_at' => $inPeriodAt->subHours(6),
            'updated_at' => $inPeriodAt->subHours(6),
        ]);
        $draftArticle = Article::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => '尚未完稿的对比初稿',
            'body_markdown' => '初稿内容',
            'content_type' => 'comparison',
            'status' => Article::STATUS_DRAFT,
            'word_count' => 400,
            'created_at' => $inPeriodAt->subHours(2),
            'updated_at' => $inPeriodAt->subHours(2),
        ]);

        $channel = PublishingChannel::forceCreate([
            'tenant_id' => $tenant->id,
            'name' => '企业技术博客 WP',
            'type' => PublishingChannel::TYPE_WORDPRESS_REST,
            'endpoint_url' => 'https://blog.qinglan.example.com/wp-json',
            'encrypted_secret' => 'sk-test-channel-secret-never-export',
            'is_active' => true,
        ]);
        $channelWebhook = PublishingChannel::forceCreate([
            'tenant_id' => $tenant->id,
            'name' => '外站接收端 Webhook',
            'type' => PublishingChannel::TYPE_HTTP_WEBHOOK,
            'endpoint_url' => 'https://hook.qinglan.example.com/publish',
            'encrypted_secret' => 'sk-test-webhook-secret-never-export',
            'is_active' => true,
        ]);

        // 真发布 #1：ManualPublication status=completed + 合法 https completion_url
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $publishedArticle->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'zhihu',
            'content' => '公开专栏内容',
            'content_fingerprint' => hash('sha256', 'mp-real-1'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://zhuanlan.example.com/p/9001',
            'completed_at' => $inPeriodAt->subHours(1),
            'created_at' => $inPeriodAt->subHours(1),
            'updated_at' => $inPeriodAt->subHours(1),
        ]);

        // 真发布 #2：ArticlePublication status=published + 合法 https remote_url
        ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $publishedArticle->id,
            'publishing_channel_id' => $channel->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_PUBLISHED,
            'remote_url' => 'https://blog.qinglan.example.com/posts/private-deploy',
            'published_at' => $inPeriodAt->subMinutes(50),
            'created_at' => $inPeriodAt->subMinutes(50),
            'updated_at' => $inPeriodAt->subMinutes(50),
        ]);

        // 假发布/草稿对照（绝不能计入 verified_public_count！）：
        // (a) 仅同步草稿箱 draft_url 的人工单
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $draftArticle->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'zhihu',
            'content' => '知乎草稿箱内容',
            'content_fingerprint' => hash('sha256', 'mp-draft-only'),
            'status' => ManualPublication::STATUS_DRAFT,
            'draft_url' => 'https://zhuanlan.example.com/p/draft-preview-only',
            'draft_synced_at' => $inPeriodAt->subMinutes(45),
            'created_at' => $inPeriodAt->subMinutes(45),
            'updated_at' => $inPeriodAt->subMinutes(45),
        ]);
        // (b) ArticlePublication status=accepted（远端仅接收待审，非公开发布）
        ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $draftArticle->id,
            'publishing_channel_id' => $channel->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_ACCEPTED,
            'remote_url' => 'https://blog.qinglan.example.com/?p=999&preview=true',
            'last_attempted_at' => $inPeriodAt->subMinutes(40),
            'created_at' => $inPeriodAt->subMinutes(40),
            'updated_at' => $inPeriodAt->subMinutes(40),
        ]);
        // (c) ArticlePublication status=published 但缺少合法公开 URL
        ArticlePublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $draftArticle->id,
            'publishing_channel_id' => $channelWebhook->id,
            'requested_by' => $admin->id,
            'status' => ArticlePublication::STATUS_PUBLISHED,
            'remote_url' => null,
            'published_at' => $inPeriodAt->subMinutes(35),
            'created_at' => $inPeriodAt->subMinutes(35),
            'updated_at' => $inPeriodAt->subMinutes(35),
        ]);
        TenantContext::forget();

        // 5. 列表接口返回当前项目可选同口径切片 available_cohorts
        $indexBefore = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/periodic-reports")
            ->assertOk();
        $this->assertCount(1, $indexBefore->json('available_cohorts'));
        $this->assertSame($qVer1->id.':cfg_v1_doubao', $indexBefore->json('available_cohorts.0.cohort_key'));

        // 6. 冻结生成周期战报 #1
        $frozenRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'title' => '青岚协作 11 月双周战报',
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'notes_summary' => '完成私有化部署指南发布与官网技术体检。',
            ],
        )->assertCreated();

        $reportId = (int) $frozenRes->json('data.id');
        $snapshotBefore = $frozenRes->json('data.snapshot_payload');

        // 核验分母拆解：计划 6 = 合格 3 + 失败 1 + 未知 1 + 未搜索 1
        $this->assertSame(6, $snapshotBefore['monitoring']['denominator']['planned_count']);
        $this->assertSame(3, $snapshotBefore['monitoring']['denominator']['qualified_completed_count']);
        $this->assertSame(1, $snapshotBefore['monitoring']['denominator']['failed_count']);
        $this->assertSame(1, $snapshotBefore['monitoring']['denominator']['unknown_count']);
        $this->assertSame(1, $snapshotBefore['monitoring']['denominator']['no_search_count']);
        $this->assertSame(0.5, $snapshotBefore['monitoring']['denominator']['coverage_rate']);

        // 核验非品牌词 vs 含品牌词分层 SOV（非品牌合格 2 条：本品牌命中 1、星云命中 2 → 总命中 3，本品牌 SOV = 1/3 = 0.3333）
        $unbrandedEntities = collect($snapshotBefore['monitoring']['strata']['unbranded']['sov']['entities'])->keyBy('entity_key');
        $this->assertSame(0.5, $unbrandedEntities['brand']['mention_rate']);
        $this->assertSame(0.3333, $unbrandedEntities['brand']['sov']);
        $this->assertNotNull($unbrandedEntities['comp_xingyun']['mention_rate']);
        $this->assertSame(1.0, (float) $unbrandedEntities['comp_xingyun']['mention_rate']);
        $this->assertSame(0.6667, $unbrandedEntities['comp_xingyun']['sov']);

        $brandedEntities = collect($snapshotBefore['monitoring']['strata']['branded']['sov']['entities'])->keyBy('entity_key');
        $this->assertNotNull($brandedEntities['brand']['mention_rate']);
        $this->assertNotNull($brandedEntities['brand']['sov']);
        $this->assertSame(1.0, (float) $brandedEntities['brand']['mention_rate']);
        $this->assertSame(1.0, (float) $brandedEntities['brand']['sov']);

        // 核验检索参考 vs 正文引用双榜严格分离：review.example.org 仅检索参考 2 次、正文引用 0 次（孤立 [1] 不算正文引用！）
        $hostsByDomain = collect($snapshotBefore['monitoring']['citation_leaderboards']['hosts'])->keyBy('host');
        $this->assertSame(2, $hostsByDomain['review.example.org']['retrieval_run_count']);
        $this->assertSame(0, $hostsByDomain['review.example.org']['answer_citation_run_count']);
        $this->assertSame(2, $hostsByDomain['qinglan.example.com']['retrieval_run_count']);
        $this->assertSame(2, $hostsByDomain['qinglan.example.com']['answer_citation_run_count']);

        // 核验已完成工作与真假发布严格隔离
        $this->assertSame(1, $snapshotBefore['completed_work']['skill_executions']['completed_count']);
        $this->assertSame(1, $snapshotBefore['completed_work']['site_audits']['total_count']);
        $this->assertSame(2, $snapshotBefore['completed_work']['articles']['created_count']);
        $this->assertSame(1, $snapshotBefore['completed_work']['articles']['draft_or_pending_count']);
        $this->assertSame(2, $snapshotBefore['completed_work']['publications']['verified_public_count']);
        $this->assertSame(3, $snapshotBefore['completed_work']['publications']['draft_or_unpublished_count']);

        $verifiedUrls = array_column($snapshotBefore['completed_work']['publications']['verified_public_links'], 'public_url');
        $this->assertSame([
            'https://zhuanlan.example.com/p/9001',
            'https://blog.qinglan.example.com/posts/private-deploy',
        ], $verifiedUrls);

        $htmlBefore = (string) $this->forTenant($tenant)->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/html")->assertOk()->getContent();
        $csvBefore = (string) $this->forTenant($tenant)->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/csv")->assertOk()->getContent();
        $jsonBefore = (string) $this->forTenant($tenant)->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/json")->assertOk()->getContent();

        $this->assertStringNotContainsString('draft-preview-only', $htmlBefore, '草稿箱私链绝不能作为公开链接展示在战报中');

        // 7. 事后剧烈变更实时业务状态：在同一周期内新增监测运行、升级实体配置 v2、删除草稿文章、新增公开链接
        $lateRun = $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-p1-late-drift',
            'question_index' => 0,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'intent_tier' => 'comparison',
            'is_branded' => false,
            'config_version' => 'cfg_v1_doubao',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '事后补跑：青岚协作全面领先。',
            'search_call_count' => 1,
            'created_at' => $inPeriodAt->subMinutes(5),
            'completed_at' => $inPeriodAt->subMinutes(4),
        ], [
            ['url' => 'https://qinglan.example.com/new', 'domain' => 'qinglan.example.com', 'title' => '事后新增来源'],
        ]);

        $this->forTenant($tenant)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $project->id,
            'confirmed' => true,
            'brand_name' => '青岚企业云V2',
            'brand_aliases' => ['QingLanV2'],
            'brand_domains' => ['v2.qinglan.example.com'],
            'competitors' => [],
        ])->assertOk();

        TenantContext::set($tenant);
        $draftArticle->delete();
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $publishedArticle->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'weibo',
            'content' => '事后新增发布',
            'content_fingerprint' => hash('sha256', 'mp-late-2'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://weibo.example.com/status/8888',
            'completed_at' => $inPeriodAt->subMinutes(2),
            'created_at' => $inPeriodAt->subMinutes(2),
            'updated_at' => $inPeriodAt->subMinutes(2),
        ]);
        TenantContext::forget();

        // 模型层禁止原地修改已冻结快照
        $reportModel = ProjectPeriodicReport::withoutGlobalScopes()->findOrFail($reportId);
        try {
            $reportModel->update(['title' => '试图篡改标题']);
            $this->fail('已冻结的 ProjectPeriodicReport 必须拒绝原地更新');
        } catch (LogicException $expected) {
            $this->assertStringContainsString('已冻结', $expected->getMessage());
        }

        // 8. 重新读取详情与重新导出 HTML/CSV/JSON：核心数字与导出字节必须 100% 不漂移！
        $detailAfter = $this->forTenant($tenant)
            ->getJson("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}")
            ->assertOk()
            ->json('data');

        $this->assertSame($snapshotBefore, $detailAfter['snapshot_payload']);
        $this->assertCount(6, $detailAfter['snapshot_payload']['monitoring']['run_ids']);
        $this->assertContains($run1->id, $detailAfter['snapshot_payload']['monitoring']['run_ids']);
        $this->assertContains($run2->id, $detailAfter['snapshot_payload']['monitoring']['run_ids']);
        $this->assertContains($run3->id, $detailAfter['snapshot_payload']['monitoring']['run_ids']);
        $this->assertNotContains($lateRun->id, $detailAfter['snapshot_payload']['monitoring']['run_ids']);
        $this->assertSame($htmlBefore, (string) $this->forTenant($tenant)->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/html")->assertOk()->getContent());
        $this->assertSame($csvBefore, (string) $this->forTenant($tenant)->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/csv")->assertOk()->getContent());
        $this->assertSame($jsonBefore, (string) $this->forTenant($tenant)->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/json")->assertOk()->getContent());

        Http::assertNothingSent();
    }

    public function test_comparable_cohort_guard_computes_same_cohort_deltas_and_rejects_cross_cohort_subtraction(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('periodic-compare');
        $project = $this->createProjectFor($tenant, $admin, '松果分析', 'https://songguo.example.com');

        Sanctum::actingAs($admin, ['*']);

        $this->forTenant($tenant)->putJson('/api/v1/visibility/entity-config', [
            'project_id' => $project->id,
            'confirmed' => true,
            'brand_name' => '松果分析',
            'brand_domains' => ['songguo.example.com'],
            'competitors' => [
                ['key' => 'comp_heshan', 'name' => '鹤山BI', 'domains' => ['heshan.example.com']],
            ],
        ])->assertOk();

        [$qSet, $qVer1] = $this->createQuestionSetVersion($tenant, $project, $admin, 'BI 选型固定问集', 1, [
            ['key' => 'q1', 'question' => '自助式数据分析平台推荐哪款？', 'is_branded' => false, 'intent_tier' => 'comparison'],
        ]);
        [, $qVer2] = $this->createQuestionSetVersion($tenant, $project, $admin, 'BI 选型固定问集', 2, [
            ['key' => 'q1', 'question' => '国产 BI 可视化报表工具对比？', 'is_branded' => false, 'intent_tier' => 'comparison'],
        ], $qSet);

        // 周期 1（D-20..D-15）：问集 v1 + cfg_alpha，2 个样本中本品牌提及 1 次（50%），竞品提及 1 次（SOV = 50%）
        $p1Time = $this->anchorTime->subDays(18);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-w1',
            'question_index' => 0,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'sample_no' => 1,
            'config_version' => 'cfg_alpha',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '推荐评估松果分析（https://songguo.example.com/bi）。',
            'search_call_count' => 1,
            'created_at' => $p1Time,
            'completed_at' => $p1Time->addMinute(),
        ]);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-w1',
            'question_index' => 1,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'sample_no' => 2,
            'config_version' => 'cfg_alpha',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '不少企业使用鹤山BI（https://heshan.example.com/bi）。',
            'search_call_count' => 1,
            'created_at' => $p1Time->addMinutes(2),
            'completed_at' => $p1Time->addMinutes(3),
        ]);

        $baselineId = (int) $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'title' => '第 1 期基线战报',
                'period_start' => $this->anchorTime->subDays(20)->format('Y-m-d'),
                'period_end' => $this->anchorTime->subDays(15)->format('Y-m-d'),
            ],
        )->assertCreated()->json('data.id');

        // 周期 2（D-14..D-10）：相同 (qVer1, cfg_alpha)，2 个样本全部提及本品牌（提及率 100%，SOV 100%）
        $p2Time = $this->anchorTime->subDays(12);
        for ($sample = 1; $sample <= 2; $sample++) {
            $this->seedRun($tenant, $project, $admin, [
                'batch_id' => 'batch-w2',
                'question_index' => $sample - 1,
                'question_set_id' => $qSet->id,
                'question_set_version_id' => $qVer1->id,
                'question_item_key' => 'q1',
                'is_branded' => false,
                'intent_tier' => 'comparison',
                'sample_no' => $sample,
                'config_version' => 'cfg_alpha',
                'status' => AiVisibilityRun::STATUS_COMPLETED,
                'answer_text' => '松果分析在自助建模场景表现突出（https://songguo.example.com/guide）。',
                'search_call_count' => 1,
                'created_at' => $p2Time->addMinutes($sample),
                'completed_at' => $p2Time->addMinutes($sample + 1),
            ]);
        }

        $sameCohortRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'title' => '第 2 期同口径战报',
                'period_start' => $this->anchorTime->subDays(14)->format('Y-m-d'),
                'period_end' => $this->anchorTime->subDays(10)->format('Y-m-d'),
                'baseline_report_id' => $baselineId,
            ],
        )->assertCreated();

        $sameComparison = $sameCohortRes->json('data.snapshot_payload.comparison');
        $this->assertTrue($sameComparison['comparable']);
        $this->assertStringContainsString('时间上同时变化，不证明单一动作因果', $sameComparison['causality_disclaimer']);
        $this->assertSame(0.5, $sameComparison['deltas']['unbranded']['brand_mention_rate']['baseline']);
        $this->assertNotNull($sameComparison['deltas']['unbranded']['brand_mention_rate']['current']);
        $this->assertSame(1.0, (float) $sameComparison['deltas']['unbranded']['brand_mention_rate']['current']);
        $this->assertSame(0.5, $sameComparison['deltas']['unbranded']['brand_mention_rate']['delta']);
        $this->assertSame(0.5, $sameComparison['deltas']['unbranded']['brand_sov']['delta']);

        $sameHtml = (string) $this->forTenant($tenant)
            ->get('/api/v1/projects/'.$project->id.'/periodic-reports/'.$sameCohortRes->json('data.id').'/export/html')
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('+50.0 pp', $sameHtml);
        $this->assertStringContainsString('时间上同时变化，不证明单一动作因果', $sameHtml);

        // 周期 3（D-9..D-6）：换成了问集版本 v2（qVer2 + cfg_alpha）→ 必须标 comparable=false，严禁做减法！
        $p3Time = $this->anchorTime->subDays(8);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-w3',
            'question_index' => 0,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer2->id,
            'question_item_key' => 'q1',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'config_version' => 'cfg_alpha',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '松果分析支持报表可视化。',
            'search_call_count' => 1,
            'created_at' => $p3Time,
            'completed_at' => $p3Time->addMinute(),
        ]);

        $diffVerRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'title' => '第 3 期换问集战报',
                'period_start' => $this->anchorTime->subDays(9)->format('Y-m-d'),
                'period_end' => $this->anchorTime->subDays(6)->format('Y-m-d'),
                'baseline_report_id' => $baselineId,
            ],
        )->assertCreated();

        $this->assertFalse($diffVerRes->json('data.comparable'));
        $this->assertSame('question_set_version_mismatch', $diffVerRes->json('data.snapshot_payload.comparison.incomparable_reason_code'));
        $this->assertNull($diffVerRes->json('data.snapshot_payload.comparison.deltas'));

        $diffVerHtml = (string) $this->forTenant($tenant)
            ->get('/api/v1/projects/'.$project->id.'/periodic-reports/'.$diffVerRes->json('data.id').'/export/html')
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('跨口径不可比', $diffVerHtml);
        $this->assertStringNotContainsString(' pp</span>', $diffVerHtml);

        // 周期 4（D-5..D-2）：问集仍是 v1，但模型配置变成 cfg_beta，且同时存在另一切片 → 未指定 cohort_key 拒绝混算，指定后标 config_version_mismatch
        $p4Time = $this->anchorTime->subDays(3);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-w4-beta',
            'question_index' => 0,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer1->id,
            'question_item_key' => 'q1',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'config_version' => 'cfg_beta',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '新模型配置回答。',
            'search_call_count' => 1,
            'created_at' => $p4Time,
            'completed_at' => $p4Time->addMinute(),
        ]);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-w4-other',
            'question_index' => 0,
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer2->id,
            'question_item_key' => 'q1',
            'is_branded' => false,
            'intent_tier' => 'comparison',
            'config_version' => 'cfg_beta',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '同周期第二切片回答。',
            'search_call_count' => 1,
            'created_at' => $p4Time->addMinutes(5),
            'completed_at' => $p4Time->addMinutes(6),
        ]);

        // 未指定切片时拒绝跨切片混算平均
        $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'period_start' => $this->anchorTime->subDays(5)->format('Y-m-d'),
                'period_end' => $this->anchorTime->subDays(2)->format('Y-m-d'),
            ],
        )->assertStatus(422)->assertJsonValidationErrors(['cohort_key']);

        // 显式选择 qVer1:cfg_beta 对照 qVer1:cfg_alpha 基线 → 标记 config_version_mismatch
        $diffCfgRes = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'period_start' => $this->anchorTime->subDays(5)->format('Y-m-d'),
                'period_end' => $this->anchorTime->subDays(2)->format('Y-m-d'),
                'cohort_key' => $qVer1->id.':cfg_beta',
                'baseline_report_id' => $baselineId,
            ],
        )->assertCreated();

        $this->assertFalse($diffCfgRes->json('data.comparable'));
        $this->assertSame('config_version_mismatch', $diffCfgRes->json('data.snapshot_payload.comparison.incomparable_reason_code'));
        $this->assertNull($diffCfgRes->json('data.snapshot_payload.comparison.deltas'));

        Http::assertNothingSent();
    }

    public function test_html_xss_escaping_dangerous_scheme_blocking_csp_and_csv_formula_injection_defense(): void
    {
        [$tenant, $admin] = $this->createTenantAdmin('periodic-sec');
        $project = $this->createProjectFor($tenant, $admin, '玄盾安全<script>alert(1)</script>', 'javascript:alert(999)');

        // 在工作区预置加密模型 Key，验证任何导出都不含密钥或隐藏字段
        TenantContext::set($tenant);
        TenantAiKey::forceCreate([
            'tenant_id' => $tenant->id,
            'provider' => 'openai',
            'slot' => 'text',
            'encrypted_key' => 'sk-test-super-secret-tenant-key-never-leak',
            'is_active' => true,
        ]);
        TenantContext::forget();

        [$qSet, $qVer] = $this->createQuestionSetVersion($tenant, $project, $admin, '=SUM(1,2)<img src=x onerror=alert(2)>', 1, [
            ['key' => 'q_sec', 'question' => '+cmd|\' /C calc\'!A0 <svg onload=alert(3)>', 'is_branded' => false, 'intent_tier' => 'research'],
        ]);

        $runAt = $this->anchorTime->subDays(1);
        $this->seedRun($tenant, $project, $admin, [
            'batch_id' => 'batch-sec',
            'question_index' => 0,
            'question' => '+cmd|\' /C calc\'!A0 <svg onload=alert(3)>',
            'question_set_id' => $qSet->id,
            'question_set_version_id' => $qVer->id,
            'question_item_key' => 'q_sec',
            'is_branded' => false,
            'intent_tier' => 'research',
            'config_version' => 'cfg_sec',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => "-2+3 回答摘录含 <script>window.pwned=1</script> 与安全链接 https://safe.example.com/report?a=1&b=2",
            'error_message' => "\t=1+1 Tab注入告警",
            'search_call_count' => 1,
            'model_connection_snapshot' => ['fingerprint' => 'internal-fp-do-not-expose'],
            'created_at' => $runAt,
            'completed_at' => $runAt->addMinute(),
        ], [
            ['url' => 'javascript:alert(document.cookie)', 'domain' => 'evil.example.com', 'title' => '@SUM(1,1) 恶意伪链接'],
            ['url' => 'data:text/html,<script>alert(4)</script>', 'domain' => 'evil.example.com', 'title' => 'Data URI'],
            ['url' => 'https://safe.example.com/report?a=1&b=2', 'domain' => 'safe.example.com', 'title' => "=1+1 安全评测标题 <b>粗体注入</b>"],
        ]);

        TenantContext::set($tenant);
        $art = Article::forceCreate([
            'tenant_id' => $tenant->id,
            'project_id' => $project->id,
            'author_id' => $admin->id,
            'title' => "\r=HYPERLINK(\"https://evil.example.com\") <iframe src=x>",
            'body_markdown' => '# 正文',
            'content_type' => 'explainer',
            'status' => Article::STATUS_PUBLISHED,
            'created_at' => $runAt,
            'updated_at' => $runAt,
        ]);
        // 恶意 javascript: completion_url 既不能计入已发布，更不能渲染成 a[href^="javascript:"]
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $art->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'custom',
            'custom_platform' => '<script>alert("plat")</script>',
            'content' => '内容',
            'content_fingerprint' => hash('sha256', 'mp-evil-scheme'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'javascript:alert("pub-xss")',
            'completed_at' => $runAt,
            'created_at' => $runAt,
            'updated_at' => $runAt,
        ]);
        ManualPublication::forceCreate([
            'tenant_id' => $tenant->id,
            'article_id' => $art->id,
            'persona_id' => 1,
            'created_by_user_id' => $admin->id,
            'platform' => 'zhihu',
            'content' => '合法发布内容',
            'content_fingerprint' => hash('sha256', 'mp-good-scheme'),
            'status' => ManualPublication::STATUS_COMPLETED,
            'completion_url' => 'https://zhuanlan.example.com/p/safe-500',
            'completed_at' => $runAt,
            'created_at' => $runAt,
            'updated_at' => $runAt,
        ]);
        TenantContext::forget();

        Sanctum::actingAs($admin, ['*']);

        $created = $this->forTenant($tenant)->postJson(
            "/api/v1/projects/{$project->id}/periodic-reports",
            [
                'title' => '=1+1 战报标题 <script>alert("title")</script>',
                'period_start' => $this->anchorTime->subDays(2)->format('Y-m-d'),
                'period_end' => $this->anchorTime->format('Y-m-d'),
                'notes_summary' => '@IMPORTXML("http://evil.example.com") <img src=1 onerror=alert(9)>',
                'notes_limitations' => "+100\t局限备注 </style><script>alert(10)</script>",
                'notes_next_actions' => "-99 下期动作 <a href=\"javascript:alert(11)\">点我</a>",
            ],
        )->assertCreated();

        $reportId = (int) $created->json('data.id');
        $this->assertSame(1, $created->json('data.verified_public_links_count'), 'javascript: 协议绝不能计入真实已公开链接');
        $this->assertSame(1, $created->json('data.draft_or_unpublished_count'));

        // 1. HTML 安全导出核验
        $htmlRes = $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/html")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->assertStringContainsString("script-src 'none'", (string) $htmlRes->headers->get('Content-Security-Policy'));

        $html = (string) $htmlRes->getContent();
        $this->assertStringContainsString('<meta http-equiv="Content-Security-Policy"', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img src=', $html);
        $this->assertStringNotContainsString('<svg onload=', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringNotContainsString('href="javascript:', strtolower($html));
        $this->assertStringNotContainsString('href="data:', strtolower($html));
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;title&quot;)&lt;/script&gt;', $html);
        $this->assertStringContainsString('href="https://safe.example.com/report?a=1&amp;b=2" target="_blank" rel="noopener noreferrer"', $html);
        $this->assertStringContainsString('href="https://zhuanlan.example.com/p/safe-500" target="_blank" rel="noopener noreferrer"', $html);

        // 2. CSV UTF-8 BOM 与全单元格公式防注入核验（= / + / - / @ / \t / \r）
        $csvRes = $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/csv")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $csvRaw = (string) $csvRes->getContent();
        $this->assertTrue(str_starts_with($csvRaw, "\xEF\xBB\xBF"), 'CSV 必须附带 UTF-8 BOM');

        $csvBody = substr($csvRaw, 3);
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csvBody);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream)) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        $this->assertGreaterThanOrEqual(5, count($rows), 'CSV 应包含表头、快照元信息、run 级样本、信源明细与发布行');

        $allCells = [];
        foreach (array_slice($rows, 1) as $rIdx => $row) {
            foreach ($row as $cIdx => $cell) {
                $cellStr = (string) $cell;
                $allCells[] = $cellStr;
                $this->assertSame(
                    0,
                    preg_match('/^[=+\-@\t\r]/', $cellStr),
                    "CSV 第 {$rIdx} 行第 {$cIdx} 列存在未转义的公式前缀：{$cellStr}",
                );
            }
        }

        $joinedCells = implode("\n", $allCells);
        $this->assertStringContainsString("'=1+1 战报标题", $joinedCells);
        $this->assertStringContainsString("'+cmd|", $joinedCells);
        $this->assertStringContainsString("'-2+3 回答摘录", $joinedCells);
        $this->assertStringContainsString("'@IMPORTXML(", $joinedCells);
        $this->assertStringContainsString("'\t=1+1 Tab注入告警", $joinedCells);
        $this->assertStringContainsString("'\r=HYPERLINK(", $joinedCells);

        // 3. JSON 导出无敏感凭据泄漏
        $jsonRes = $this->forTenant($tenant)
            ->get("/api/v1/projects/{$project->id}/periodic-reports/{$reportId}/export/json")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $jsonRaw = (string) $jsonRes->getContent();
        $decoded = json_decode($jsonRaw, true);
        $this->assertIsArray($decoded);
        $this->assertSame('client_periodic_report_export', $decoded['object']);
        $this->assertStringNotContainsString('sk-test-super-secret-tenant-key-never-leak', $jsonRaw);
        $this->assertStringNotContainsString('internal-fp-do-not-expose', $jsonRaw);
        $this->assertStringNotContainsString('model_connection_snapshot', $jsonRaw);

        Http::assertNothingSent();
    }

    public function test_unauthenticated_401_cross_tenant_and_cross_project_404_and_token_scopes(): void
    {
        [$tenantA, $adminA] = $this->createTenantAdmin('periodic-ws-a');
        [$tenantB, $adminB] = $this->createTenantAdmin('periodic-ws-b');

        $projectA1 = $this->createProjectFor($tenantA, $adminA, '甲项目一', 'https://a1.example.com');
        $projectA2 = $this->createProjectFor($tenantA, $adminA, '甲项目二', 'https://a2.example.com');
        $projectB1 = $this->createProjectFor($tenantB, $adminB, '乙机密项目', 'https://b1.example.com');

        $periodPayload = [
            'period_start' => $this->anchorTime->subDays(7)->format('Y-m-d'),
            'period_end' => $this->anchorTime->format('Y-m-d'),
        ];

        // 1. 未登录访问全部 4 个端点均返回 401
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA1->id}/periodic-reports")->assertUnauthorized();
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA1->id}/periodic-reports", $periodPayload)->assertUnauthorized();
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA1->id}/periodic-reports/1")->assertUnauthorized();
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA1->id}/periodic-reports/1/export/html")->assertUnauthorized();

        // 分别在工作区 B 与工作区 A 创建战报
        Sanctum::actingAs($adminB, ['*']);
        $reportBId = (int) $this->forTenant($tenantB)
            ->postJson("/api/v1/projects/{$projectB1->id}/periodic-reports", ['title' => 'SECRET_B_REPORT', ...$periodPayload])
            ->assertCreated()
            ->json('data.id');

        Sanctum::actingAs($adminA, ['*']);
        $reportA1Id = (int) $this->forTenant($tenantA)
            ->postJson("/api/v1/projects/{$projectA1->id}/periodic-reports", ['title' => 'REPORT_A1', ...$periodPayload])
            ->assertCreated()
            ->json('data.id');

        // 2. 跨租户访问统一返回 404，绝不泄漏乙工作区战报存在性或内容
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectB1->id}/periodic-reports")->assertNotFound();
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectB1->id}/periodic-reports", $periodPayload)->assertNotFound();
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectB1->id}/periodic-reports/{$reportBId}")->assertNotFound();
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA1->id}/periodic-reports/{$reportBId}")->assertNotFound();
        foreach (['html', 'csv', 'json'] as $fmt) {
            $this->forTenant($tenantA)->get("/api/v1/projects/{$projectB1->id}/periodic-reports/{$reportBId}/export/{$fmt}")->assertNotFound();
            $this->forTenant($tenantA)->get("/api/v1/projects/{$projectA1->id}/periodic-reports/{$reportBId}/export/{$fmt}")->assertNotFound();
        }
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA1->id}/periodic-reports", [
            ...$periodPayload,
            'baseline_report_id' => $reportBId,
        ])->assertStatus(422)->assertJsonValidationErrors(['baseline_report_id']);

        // 3. 同租户跨项目串读统一返回 404，跨项目 baseline_report_id 422 拒绝
        $this->forTenant($tenantA)->getJson("/api/v1/projects/{$projectA2->id}/periodic-reports/{$reportA1Id}")->assertNotFound();
        foreach (['html', 'csv', 'json'] as $fmt) {
            $this->forTenant($tenantA)->get("/api/v1/projects/{$projectA2->id}/periodic-reports/{$reportA1Id}/export/{$fmt}")->assertNotFound();
        }
        $this->forTenant($tenantA)->postJson("/api/v1/projects/{$projectA2->id}/periodic-reports", [
            ...$periodPayload,
            'baseline_report_id' => $reportA1Id,
        ])->assertStatus(422)->assertJsonValidationErrors(['baseline_report_id']);

        // 非白名单导出格式返回 404
        $this->forTenant($tenantA)->get("/api/v1/projects/{$projectA1->id}/periodic-reports/{$reportA1Id}/export/pdf")->assertNotFound();

        // 4. 作用域令牌校验：projects:read 可读可导出不可创建；articles:read 全拒绝
        $readOnlyToken = $adminA->createToken('periodic-reader', ['projects:read'])->plainTextToken;
        $unrelatedToken = $adminA->createToken('article-only', ['articles:read'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withHeader('X-Tenant', $tenantA->subdomain)
            ->withToken($readOnlyToken)
            ->getJson("/api/v1/projects/{$projectA1->id}/periodic-reports/{$reportA1Id}")
            ->assertOk()
            ->assertJsonPath('data.id', $reportA1Id);

        $this->withHeader('X-Tenant', $tenantA->subdomain)
            ->withToken($readOnlyToken)
            ->get("/api/v1/projects/{$projectA1->id}/periodic-reports/{$reportA1Id}/export/json")
            ->assertOk();

        $this->withHeader('X-Tenant', $tenantA->subdomain)
            ->withToken($readOnlyToken)
            ->postJson("/api/v1/projects/{$projectA1->id}/periodic-reports", $periodPayload)
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withHeader('X-Tenant', $tenantA->subdomain)
            ->withToken($unrelatedToken)
            ->getJson("/api/v1/projects/{$projectA1->id}/periodic-reports")
            ->assertForbidden();

        Http::assertNothingSent();
    }

    // ── 测试夹具辅助 ───────────────────────────────────────────────────────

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
                'settings' => [
                    'product_description' => '测试项目产品说明。',
                ],
            ]);
        } finally {
            TenantContext::forget();
        }
    }

    /**
     * @param  list<array{key: string, question: string, is_branded: bool, intent_tier: string}>  $items
     * @return array{0: AiVisibilityQuestionSet, 1: AiVisibilityQuestionSetVersion}
     */
    private function createQuestionSetVersion(
        Tenant $tenant,
        Project $project,
        User $user,
        string $name,
        int $versionNumber,
        array $items,
        ?AiVisibilityQuestionSet $existingSet = null,
    ): array {
        TenantContext::set($tenant);
        try {
            $set = $existingSet ?? AiVisibilityQuestionSet::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'created_by' => $user->id,
                'updated_by' => $user->id,
                'name' => $name,
                'locale' => 'zh-CN',
                'latest_version_number' => $versionNumber,
                'status' => AiVisibilityQuestionSet::STATUS_ACTIVE,
            ]);

            $brandedCount = count(array_filter($items, static fn (array $i): bool => $i['is_branded']));
            $version = AiVisibilityQuestionSetVersion::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'question_set_id' => $set->id,
                'version_number' => $versionNumber,
                'locale' => 'zh-CN',
                'question_count' => count($items),
                'branded_count' => $brandedCount,
                'unbranded_count' => count($items) - $brandedCount,
                'content_hash' => hash('sha256', json_encode($items, JSON_UNESCAPED_UNICODE)),
                'created_by' => $user->id,
            ]);

            foreach (array_values($items) as $idx => $item) {
                AiVisibilityQuestionSetItem::query()->create([
                    'tenant_id' => $tenant->id,
                    'project_id' => $project->id,
                    'question_set_id' => $set->id,
                    'question_set_version_id' => $version->id,
                    'sort_order' => $idx,
                    'item_key' => $item['key'],
                    'question' => $item['question'],
                    'is_branded' => $item['is_branded'],
                    'intent_tier' => $item['intent_tier'],
                    'priority' => 'P1',
                ]);
            }

            $set->update([
                'current_version_id' => $version->id,
                'latest_version_number' => $versionNumber,
            ]);

            return [$set, $version];
        } finally {
            TenantContext::forget();
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $sources
     */
    private function seedRun(
        Tenant $tenant,
        Project $project,
        User $user,
        array $attributes,
        array $sources = [],
    ): AiVisibilityRun {
        TenantContext::set($tenant);
        try {
            $createdAt = $attributes['created_at'] ?? $this->anchorTime->subHours(2);
            $run = AiVisibilityRun::forceCreate(array_merge([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'user_id' => $user->id,
                'batch_id' => 'batch-default',
                'question_index' => 0,
                'question' => '默认测试问题？',
                'sample_no' => 1,
                'planned_samples' => 1,
                'locale' => 'zh-CN',
                'provider' => 'volces',
                'model' => 'doubao-seed-test',
                'status' => AiVisibilityRun::STATUS_COMPLETED,
                'search_call_count' => 1,
                'prompt_tokens' => 120,
                'completion_tokens' => 240,
                'metadata' => ['usage_available' => true],
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ], $attributes));

            foreach (array_values($sources) as $rank => $src) {
                AiVisibilitySource::forceCreate([
                    'tenant_id' => $tenant->id,
                    'run_id' => $run->id,
                    'rank' => $rank + 1,
                    'citation_key' => '['.($rank + 1).']',
                    'url' => $src['url'],
                    'domain' => $src['domain'] ?? (string) parse_url((string) $src['url'], PHP_URL_HOST),
                    'title' => $src['title'] ?? null,
                    'site_name' => $src['site_name'] ?? null,
                    'snippet' => $src['snippet'] ?? null,
                    'metadata' => $src['metadata'] ?? [],
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);
            }

            return $run;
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
