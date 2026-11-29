<?php

namespace Tests\Feature;

use App\Jobs\ExecuteSkillJob;
use App\Models\Article;
use App\Models\ModelCallLog;
use App\Models\Project;
use App\Models\SkillExecution;
use App\Models\SkillExecutionRelay;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\ModelUsageRecorder;
use App\Services\Content\MaterialLibraryService;
use App\Services\Content\PromptTemplateService;
use App\Services\Contracts\AiProvider;
use App\Services\Contracts\KnowledgeRetrieval;
use App\Services\Contracts\SkillRegistry;
use App\Services\DTOs\AiProviderCallResult;
use App\Services\DTOs\SkillBrief;
use App\Services\DTOs\SkillDefinition;
use App\Services\Enums\ExecutionStatus;
use App\Services\Enums\SkillCategory;
use App\Services\Reports\ReportAssetService;
use App\Services\SkillAgent\RenderBridgeService;
use App\Services\SkillAgent\RenderResult;
use App\Services\SkillAgent\SkillAgentRunnerService;
use App\Services\SkillAgent\SkillAssetLoader;
use App\Services\SkillAgent\SkillAssets;
use App\Services\SkillAgent\SkillDeliveryAssembler;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ExplainerContractFixtures;
use Tests\TestCase;

/**
 * R7 长文报告质量契约回归：贯通真实 Python renderer 质量闸门与四段编排。
 *
 * 第一步固定真实渲染脚本对短正文、缺研究依据主题类别、缺必填字段数量的精确失败检查名；
 * 第二步验证四段编排 → 分段早检 / 受控单次补写 / 早停止损 → 真实 Python renderer → 交付装配闭环。
 */
class ExplainerQualityContractTest extends TestCase
{
    use RefreshDatabase;

    private const SKILL = 'yao-geo-explainer-builder';

    private const ENVIRONMENT_FORMAT_CHECKS = [
        'pdf_exists',
        'pdf_page_count',
        'html_kami_fonts_packaged',
        'html_download_fonts_embedded',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::set('reports', Storage::fake('explainer-quality-'.Str::uuid()));
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        Storage::disk('reports')->deleteDirectory('executions');
        parent::tearDown();
    }

    public function test_real_python_renderer_locks_short_body_and_publishable_length_failures(): void
    {
        $shortBody = ExplainerContractFixtures::validReport();
        $shortBody['article_sections'] = array_map(
            static fn (int $idx): array => [
                'heading' => "第{$idx}节简述",
                'paragraphs' => ["第{$idx}节仅有简短的一句话说明。"],
            ],
            range(1, 6),
        );
        $shortBody['steps'] = [
            ['title' => '盘点', 'action' => '梳理问题。', 'check' => '已归类。'],
            ['title' => '建模', 'action' => '统一模板。', 'check' => '无漏项。'],
            ['title' => '复核', 'action' => '跟进发版。', 'check' => '已更新。'],
        ];

        $result = $this->renderThroughRealPython($shortBody, 7101);
        $this->assertTrue($result->success, '真实 Python 渲染脚本应写出编辑稿与质量报告');
        $this->assertFalse($result->qualityReport['passed']);
        $this->assertTrue($result->qualityReport['blocking']);

        $checks = array_column($result->qualityReport['checks'], null, 'name');
        $this->assertFalse($checks['article_body_paragraph_minimum']['passed']);
        $this->assertSame(6, $checks['article_body_paragraph_minimum']['count']);
        $this->assertFalse($checks['article_body_complete_length']['passed']);
        $this->assertLessThan(1400, $checks['article_body_complete_length']['chars']);
        $this->assertFalse($checks['publishable_article_2000_to_4000_chars']['passed']);
        $this->assertContains('article_body_paragraph_minimum', $result->qualityReport['issues']);
        $this->assertContains('article_body_complete_length', $result->qualityReport['issues']);
        $this->assertContains('publishable_article_2000_to_4000_chars', $result->qualityReport['issues']);

        // 1400–1999 字区间：即使满足 Python 的 12 段与 1400 字底线，仍必须被 2000–4000 字交付检查拦截。
        $midShort = ExplainerContractFixtures::validReport();
        $midShort['article_sections'] = array_map(
            static fn (int $idx): array => [
                'heading' => "第{$idx}节方法说明",
                'paragraphs' => [
                    str_repeat('围绕高频业务问题整理唯一标准口径并注明适用前提。', 5),
                    str_repeat('将条目复核并入日常版本发布流程以清理过期表述。', 6),
                ],
            ],
            range(1, 6),
        );
        $midShort['steps'] = [
            ['title' => '盘点', 'action' => '梳理问题。', 'check' => '已归类。'],
            ['title' => '建模', 'action' => '统一模板。', 'check' => '无漏项。'],
            ['title' => '复核', 'action' => '跟进发版。', 'check' => '已更新。'],
        ];

        $midResult = $this->renderThroughRealPython($midShort, 7102);
        $midChecks = array_column($midResult->qualityReport['checks'], null, 'name');
        $this->assertTrue($midChecks['article_body_paragraph_minimum']['passed']);
        $this->assertTrue($midChecks['article_body_complete_length']['passed']);
        $this->assertFalse($midChecks['publishable_article_2000_to_4000_chars']['passed']);
        $this->assertContains('publishable_article_2000_to_4000_chars', $midResult->qualityReport['issues']);
    }

    public function test_real_python_renderer_locks_missing_research_basis_topic_categories(): void
    {
        $missingTopics = ExplainerContractFixtures::validReport();
        $missingTopics['research_basis'] = array_map(
            static fn (int $idx): array => [
                'paper' => "通用内容管理观察记录 {$idx}",
                'finding' => "文档分类清晰有助于团队内部查找说明（记录 {$idx}）。",
                'design_rule' => "保持条目结论靠前并定期巡检更新（规则 {$idx}）。",
            ],
            range(1, 6),
        );

        $result = $this->renderThroughRealPython($missingTopics, 7103);
        $this->assertFalse($result->qualityReport['passed']);
        $this->assertTrue($result->qualityReport['blocking']);

        $checks = array_column($result->qualityReport['checks'], null, 'name');
        $this->assertTrue($checks['research_basis_minimum']['passed'], '6 条数量本身达标，但缺少 7 类方法论维度仍须失败');
        foreach ([
            'research_basis_geo',
            'research_basis_rag',
            'research_basis_long_context',
            'research_basis_reasoning',
            'research_basis_long_form_synthesis',
            'research_basis_structured_data',
            'research_basis_accessibility',
        ] as $expectedFailure) {
            $this->assertFalse($checks[$expectedFailure]['passed'], "缺少主题维度时 {$expectedFailure} 必须失败");
            $this->assertContains($expectedFailure, $result->qualityReport['issues']);
        }
    }

    public function test_real_python_renderer_locks_missing_problem_type_and_audience_scenario_counts(): void
    {
        $missingCounts = ExplainerContractFixtures::validReport();
        $missingCounts['problem_type_map'] = array_slice($missingCounts['problem_type_map'], 0, 1);
        $missingCounts['audience_scenarios'] = array_slice($missingCounts['audience_scenarios'], 0, 1);
        $missingCounts['sources'][0]['locator'] = '';
        $missingCounts['data_availability'] = ['status' => ''];

        $result = $this->renderThroughRealPython($missingCounts, 7104);
        $this->assertFalse($result->qualityReport['passed']);
        $this->assertTrue($result->qualityReport['blocking']);

        $checks = array_column($result->qualityReport['checks'], null, 'name');
        $this->assertFalse($checks['problem_type_map_minimum']['passed']);
        $this->assertSame(1, $checks['problem_type_map_minimum']['count']);
        $this->assertSame(3, $checks['problem_type_map_minimum']['minimum']);
        $this->assertFalse($checks['audience_scenarios_minimum']['passed']);
        $this->assertSame(1, $checks['audience_scenarios_minimum']['count']);
        $this->assertSame(2, $checks['audience_scenarios_minimum']['minimum']);
        $this->assertFalse($checks['source_ledger_fields_complete']['passed']);
        $this->assertFalse($checks['data_availability_declared']['passed']);
    }

    public function test_compliant_fixture_passes_all_real_python_content_and_document_structure_checks(): void
    {
        $result = $this->renderThroughRealPython(ExplainerContractFixtures::validReport(), 7105);
        $this->assertTrue($result->success, $result->errorMessage ?? 'real python render failed');
        $this->assertArrayHasKey('markdown', $result->renderedPaths);
        $this->assertArrayHasKey('docx', $result->renderedPaths);
        $this->assertNotNull($result->publishableArticle);

        $contentFailures = array_values(array_filter(
            $result->qualityReport['issues'] ?? [],
            static fn (string $issue): bool => ! in_array($issue, self::ENVIRONMENT_FORMAT_CHECKS, true),
        ));
        $this->assertSame([], $contentFailures, '合规四段合并数据不应触发任何内容或结构失败项: '.implode(', ', $contentFailures));
        if (getenv('GEO_TEST_TITLE_PYTHON')) {
            $this->assertTrue($result->qualityReport['passed']);
            $this->assertFalse($result->qualityReport['blocking']);
            $this->assertSame([], $result->qualityReport['issues']);
            foreach (['markdown', 'html', 'docx', 'pdf', 'quality-report'] as $format) {
                $this->assertArrayHasKey($format, $result->renderedPaths);
            }
        }
    }

    public function test_e2e_compliant_four_chunks_pass_real_python_renderer_and_create_deliverable_article(): void
    {
        $validChunks = ExplainerContractFixtures::validChunks();
        [$execution, $calls, $callsPerStep] = $this->driveRelayThroughRealPython([
            $this->jsonCallResult($validChunks['research_evidence'], 100),
            $this->jsonCallResult($validChunks['article_core'], 110),
            $this->jsonCallResult($validChunks['knowledge_method'], 120),
            $this->jsonCallResult($validChunks['brand_publish'], 130),
        ]);

        $this->assertCount(4, $calls, '合规四段输出应只调用 4 次模型，零额外补写');
        $this->assertSame([0, 1, 1, 1, 1, 0], $callsPerStep, '准备步与收尾步不调模型，每段任务只调 1 次');
        $this->assertSame(4, ModelCallLog::withoutGlobalScopes()->where('skill_execution_id', $execution->id)->count());
        $this->assertSame(460, $execution->token_usage);
        $this->assertSame(0, SkillExecutionRelay::withoutGlobalScopes()->where('skill_execution_id', $execution->id)->count());

        foreach (['markdown', 'html', 'docx', 'quality-report'] as $format) {
            $this->assertArrayHasKey($format, $execution->output_data, "真实渲染产物缺少 {$format}");
            $this->assertTrue(Storage::disk('reports')->exists($execution->output_data[$format]), "{$format} 文件未落盘");
        }

        $contentFailures = array_values(array_filter(
            $execution->quality_report['issues'] ?? [],
            static fn (string $issue): bool => ! in_array($issue, self::ENVIRONMENT_FORMAT_CHECKS, true),
        ));
        $this->assertSame([], $contentFailures, '合规四段编排不应触发任何内容或结构失败项: '.implode(', ', $contentFailures));

        if (getenv('GEO_TEST_TITLE_PYTHON')) {
            $this->assertSame(ExecutionStatus::Completed->value, $execution->status, (string) $execution->error_message);
            $this->assertArrayHasKey('pdf', $execution->output_data);
            $this->assertTrue(Storage::disk('reports')->exists($execution->output_data['pdf']));
            $this->assertTrue($execution->quality_report['passed']);
            $this->assertSame([], $execution->quality_report['issues'] ?? []);
            $this->assertNotNull($execution->article_id);

            $article = Article::withoutGlobalScopes()->findOrFail($execution->article_id);
            $this->assertSame('editing', $article->status);
            $this->assertSame($execution->id, $article->skill_execution_id);
            $chars = mb_strlen(preg_replace('/\s+/u', '', $article->body_markdown) ?? '');
            $this->assertGreaterThanOrEqual(2000, $chars);
            $this->assertLessThanOrEqual(4000, $chars);

            $checks = array_column($execution->quality_report['checks'], null, 'name');
            $this->assertTrue($checks['publishable_article_2000_to_4000_chars']['passed']);
            $this->assertTrue($checks['publishable_article_matches_review']['passed']);
        }
    }

    public function test_e2e_early_stop_on_missing_research_basis_halts_subsequent_chunks_and_blocks_article(): void
    {
        $badResearch = ExplainerContractFixtures::validChunks()['research_evidence'];
        $badResearch['research_basis'] = array_map(
            static fn (int $idx): array => [
                'paper' => "通用文档观察 {$idx}",
                'finding' => "记录说明 {$idx}",
                'design_rule' => "维护规则 {$idx}",
            ],
            range(1, 6),
        );

        [$execution, $calls, $callsPerStep] = $this->driveRelayThroughRealPython([
            $this->jsonCallResult($badResearch, 100),
            $this->jsonCallResult(['research_basis' => $badResearch['research_basis']], 100),
        ]);

        $this->assertCount(2, $calls, '第 1 段受控补写后仍缺研究依据类别时，必须早停止损，绝不继续调用第 2–4 段');
        $this->assertSame([0, 1, 1, 0], $callsPerStep);
        $this->assertSame(ExecutionStatus::Failed->value, $execution->status);
        $this->assertSame(2, ModelCallLog::withoutGlobalScopes()->where('skill_execution_id', $execution->id)->count());
        $this->assertSame(200, $execution->token_usage);

        $this->assertStringContainsString('<!-- chunk: research_evidence; call: 1 -->', $execution->output_data['result_text'] ?? '');
        $this->assertStringContainsString('<!-- chunk: research_evidence.retry; call: 2 -->', $execution->output_data['result_text'] ?? '');
        $this->assertArrayHasKey('quality-report', $execution->output_data);
        $this->assertTrue(Storage::disk('reports')->exists($execution->output_data['quality-report']));

        $this->assertFalse($execution->quality_report['passed']);
        $this->assertTrue($execution->quality_report['blocking']);
        $this->assertTrue($execution->quality_report['early_stopped']);
        $this->assertSame('research_evidence', $execution->quality_report['stopped_at_chunk']);
        $this->assertSame(['article_core', 'knowledge_method', 'brand_publish'], $execution->quality_report['skipped_chunks']);
        $this->assertContains('research_basis_geo', $execution->quality_report['issues']);
        $this->assertContains('research_basis_rag', $execution->quality_report['issues']);
        $this->assertNull($execution->article_id);
        $this->assertSame(0, Article::withoutGlobalScopes()->count(), '失败执行严禁创建可交付文章');
    }

    public function test_e2e_early_stop_on_short_body_and_missing_field_counts_records_exact_issues_without_article(): void
    {
        $validChunks = ExplainerContractFixtures::validChunks();

        // 负向 A（同步分段）：第 2 段正文过短且无补写预算 → 第 2 段后立即止损，跳过第 3–4 段
        $shortCore = $validChunks['article_core'];
        $shortCore['article_sections'] = array_map(
            static fn (int $idx): array => [
                'heading' => "第{$idx}节简述",
                'paragraphs' => ["第{$idx}节仅有简短的一句话说明。"],
            ],
            range(1, 6),
        );

        [$syncResult, $syncExecution, $syncCalls] = $this->runSyncChunkedThroughRealPython([
            $this->jsonCallResult($validChunks['research_evidence'], 90),
            $this->jsonCallResult($shortCore, 95),
        ], recoveryBudget: 0);

        $this->assertFalse($syncResult->success);
        $this->assertCount(2, $syncCalls, '短正文在第 2 段即应早停止损，不得继续发第 3–4 段请求');
        $this->assertSame(2, ModelCallLog::withoutGlobalScopes()->where('skill_execution_id', $syncExecution->id)->count());
        $this->assertSame(185, $syncResult->tokenUsage);
        $this->assertSame('article_core', $syncResult->intermediateData['early_stopped_at']);
        $this->assertSame(['knowledge_method', 'brand_publish'], $syncResult->intermediateData['skipped_chunks']);
        $this->assertContains('article_body_paragraph_minimum', $syncResult->qualityReport['issues']);
        $this->assertContains('article_body_complete_length', $syncResult->qualityReport['issues']);
        $this->assertContains('publishable_article_2000_to_4000_chars', $syncResult->qualityReport['issues']);
        $this->assertArrayHasKey('quality-report', $syncResult->outputPaths);
        $this->assertTrue(Storage::disk('reports')->exists($syncResult->outputPaths['quality-report']));
        $this->assertNotEmpty($syncResult->outputPaths['result_text']);
        $this->assertSame(0, Article::withoutGlobalScopes()->count());

        // 负向 B（异步接力）：第 3 段缺少 problem_type_map / audience_scenarios 数量 → 跳过第 4 段
        $shortMethod = $validChunks['knowledge_method'];
        $shortMethod['problem_type_map'] = array_slice($shortMethod['problem_type_map'], 0, 1);
        $shortMethod['audience_scenarios'] = array_slice($shortMethod['audience_scenarios'], 0, 1);

        [$relayExecution, $relayCalls] = $this->driveRelayThroughRealPython([
            $this->jsonCallResult($validChunks['research_evidence'], 100),
            $this->jsonCallResult($validChunks['article_core'], 110),
            $this->jsonCallResult($shortMethod, 120),
        ], recoveryBudget: 0);

        $this->assertCount(3, $relayCalls, '第 3 段字段数量不足时应跳过第 4 段调用');
        $this->assertSame(ExecutionStatus::Failed->value, $relayExecution->status);
        $this->assertSame(3, ModelCallLog::withoutGlobalScopes()->where('skill_execution_id', $relayExecution->id)->count());
        $this->assertSame(330, $relayExecution->token_usage);
        $this->assertSame('knowledge_method', $relayExecution->quality_report['stopped_at_chunk']);
        $this->assertSame(['brand_publish'], $relayExecution->quality_report['skipped_chunks']);
        $this->assertContains('problem_type_map_minimum', $relayExecution->quality_report['issues']);
        $this->assertContains('audience_scenarios_minimum', $relayExecution->quality_report['issues']);
        $this->assertArrayHasKey('quality-report', $relayExecution->output_data);
        $this->assertTrue(Storage::disk('reports')->exists($relayExecution->output_data['quality-report']));
        $this->assertNull($relayExecution->article_id);
        $this->assertSame(0, Article::withoutGlobalScopes()->count());
    }

    public function test_e2e_controlled_one_time_repair_fixes_deterministic_gap_and_completes_pipeline(): void
    {
        $validChunks = ExplainerContractFixtures::validChunks();
        $shortCore = $validChunks['article_core'];
        $shortCore['article_sections'] = array_map(
            static fn (int $idx): array => [
                'heading' => "第{$idx}节初稿",
                'paragraphs' => ["第{$idx}节初稿尚未展开。"],
            ],
            range(1, 6),
        );

        [$repairedExec, $repairedCalls] = $this->driveRelayThroughRealPython([
            $this->jsonCallResult($validChunks['research_evidence'], 100),
            $this->jsonCallResult($shortCore, 100),
            $this->jsonCallResult(['article_sections' => $validChunks['article_core']['article_sections']], 120),
            $this->jsonCallResult($validChunks['knowledge_method'], 110),
            $this->jsonCallResult($validChunks['brand_publish'], 110),
        ], recoveryBudget: 6);

        $this->assertCount(5, $repairedCalls);
        $this->assertStringContainsString('本次为受控补写（本执行最多允许 1 次补写，本次使用后剩余 0 次）', $repairedCalls[2]['prompt']);
        $this->assertStringContainsString('article_body_complete_length', $repairedCalls[2]['prompt']);
        $this->assertSame(5, ModelCallLog::withoutGlobalScopes()->where('skill_execution_id', $repairedExec->id)->count());
        $contentFailures = array_values(array_filter(
            $repairedExec->quality_report['issues'] ?? [],
            static fn (string $issue): bool => ! in_array($issue, self::ENVIRONMENT_FORMAT_CHECKS, true),
        ));
        $this->assertSame([], $contentFailures);
        if (getenv('GEO_TEST_TITLE_PYTHON')) {
            $this->assertSame(ExecutionStatus::Completed->value, $repairedExec->status);
            $this->assertNotNull($repairedExec->article_id);
        }
    }

    public function test_e2e_controlled_repair_cap_prevents_second_repair_and_stops_remaining_chunks(): void
    {
        $validChunks = ExplainerContractFixtures::validChunks();
        $incompleteResearch = $validChunks['research_evidence'];
        $incompleteResearch['sources'] = array_slice($incompleteResearch['sources'], 0, 2);
        $incompleteMethod = $validChunks['knowledge_method'];
        $incompleteMethod['problem_type_map'] = array_slice($incompleteMethod['problem_type_map'], 0, 1);

        [$cappedResult, $cappedExecution, $cappedCalls] = $this->runSyncChunkedThroughRealPython([
            $this->jsonCallResult($incompleteResearch, 100),
            $this->jsonCallResult(['sources' => $validChunks['research_evidence']['sources']], 100),
            $this->jsonCallResult($validChunks['article_core'], 100),
            $this->jsonCallResult($incompleteMethod, 100),
        ], recoveryBudget: 6);

        $this->assertFalse($cappedResult->success);
        $this->assertCount(4, $cappedCalls, '整单受控补写上限为 1 次：第 3 段不得再发第 2 次补写，且第 4 段必须被跳过');
        $this->assertSame(4, ModelCallLog::withoutGlobalScopes()->where('skill_execution_id', $cappedExecution->id)->count());
        $this->assertSame(
            'call_budget_exhausted',
            $cappedResult->intermediateData['chunk_meta']['knowledge_method']['recovery_skipped'] ?? null,
        );
        $this->assertSame('knowledge_method', $cappedResult->intermediateData['early_stopped_at']);
        $this->assertSame(['brand_publish'], $cappedResult->intermediateData['skipped_chunks']);
        $this->assertSame(0, Article::withoutGlobalScopes()->count());
    }

    public function test_e2e_unknown_model_response_makes_zero_additional_calls_and_blocks_article(): void
    {
        $validChunks = ExplainerContractFixtures::validChunks();

        // 场景 1：网关显式返回 status=unknown
        [$unknownExec, $unknownCalls] = $this->driveRelayThroughRealPython([
            $this->jsonCallResult($validChunks['research_evidence'], 100),
            static fn (array $options): AiProviderCallResult => new AiProviderCallResult(
                success: false,
                provider: 'gateway',
                model: 'text',
                errorMessage: 'Upstream outcome unknown',
                gateway: [
                    'status' => 'unknown',
                    'request_sent' => true,
                    'attribution' => [
                        'client_request_id' => $options['client_request_id'] ?? 'req-unknown-r7-1',
                        'task_id' => $options['task_id'] ?? 'skill:unknown',
                        'feature_id' => self::SKILL,
                        'step_id' => $options['step_id'] ?? 'model:article_core:attempt:1',
                    ],
                ],
            ),
        ], recoveryBudget: 6);

        $this->assertCount(2, $unknownCalls, '模型返回结果未知时必须 0 次追加调用（无升级重试、无补写、无后续分段）');
        $this->assertSame(ExecutionStatus::BillingPending->value, $unknownExec->status);
        $this->assertSame('model_attempt_unknown', $unknownExec->billing_pending_result['kind'] ?? null);
        $this->assertNull($unknownExec->article_id);
        $this->assertSame(0, Article::withoutGlobalScopes()->count());

        // 场景 2：模型请求发出后抛出网络超时异常（结果未知）
        [$timeoutExec, $timeoutCalls] = $this->driveRelayThroughRealPython([
            $this->jsonCallResult($validChunks['research_evidence'], 100),
            static function (): AiProviderCallResult {
                throw new \RuntimeException('cURL error 28: Operation timed out after 280000 milliseconds');
            },
        ], recoveryBudget: 6);

        $this->assertCount(2, $timeoutCalls, '请求已预备但网络超时结果未知时必须 0 次追加调用');
        $this->assertSame(ExecutionStatus::BillingPending->value, $timeoutExec->status);
        $this->assertSame('model_attempt_unknown', $timeoutExec->billing_pending_result['kind'] ?? null);
        $this->assertNull($timeoutExec->article_id);
        $this->assertSame(0, Article::withoutGlobalScopes()->count());
    }

    private function renderThroughRealPython(array $rawInput, int $executionId): RenderResult
    {
        $this->configureAvailablePython();
        $script = app(SkillAssetLoader::class)->getRenderScript(self::SKILL);
        $this->assertNotNull($script);
        $this->assertFileExists($script);

        $brief = new SkillBrief(self::SKILL, 1, 1, ['brand_name' => '示例品牌']);
        $prepared = app(SkillDeliveryAssembler::class)->prepareStructuredInput($rawInput, $brief);
        $assets = new SkillAssets(self::SKILL, '# 解释型文章指令', [], $script, null, true);

        return (new RenderBridgeService)->render($prepared, $assets, $executionId);
    }

    /**
     * @param  list<AiProviderCallResult|\Closure(array<string, mixed>): AiProviderCallResult>  $scriptedResponses
     * @return array{0: SkillExecution, 1: list<array{prompt: string, system: ?string, options: array<string, mixed>}>, 2: list<int>}
     */
    private function driveRelayThroughRealPython(array $scriptedResponses, int $recoveryBudget = 6): array
    {
        Queue::fake();
        $this->configureAvailablePython();
        config([
            'geo.analysis_chunked' => true,
            'geo.chunk_strict' => true,
            'geo.chunk_recovery_max_calls' => $recoveryBudget,
        ]);

        $callsRef = [];
        [$tenant, $user, $project, $execution] = $this->createExecutionFixture('pending', 'async');
        $runner = $this->buildRealPipelineRunner($scriptedResponses, $callsRef);
        $this->app->instance(\App\Services\Contracts\SkillAgentRunner::class, $runner);

        $brief = new SkillBrief(
            self::SKILL,
            $project->id,
            $user->id,
            ['brand_name' => '示例品牌', 'model' => 'text'],
            executionId: $execution->id,
        );

        $callsPerStep = [];
        for ($step = 0; $step <= 15; $step++) {
            $before = count($callsRef);
            $job = new ExecuteSkillJob($execution->id, $brief->toArray(), $tenant->id, $step);
            $this->app->call([$job, 'handle']);
            $callsPerStep[] = count($callsRef) - $before;

            $next = $step + 1;
            $dispatched = Queue::pushed(
                ExecuteSkillJob::class,
                static fn (ExecuteSkillJob $pushed): bool => $pushed->executionId === $execution->id && $pushed->step === $next,
            )->isNotEmpty();

            if (! $dispatched) {
                return [$execution->fresh(), $callsRef, $callsPerStep];
            }
        }

        $this->fail('接力步数超过上限仍未收敛');
    }

    /**
     * @param  list<AiProviderCallResult|\Closure(array<string, mixed>): AiProviderCallResult>  $scriptedResponses
     * @return array{0: \App\Services\DTOs\SkillExecutionResult, 1: SkillExecution, 2: list<array{prompt: string, system: ?string, options: array<string, mixed>}>}
     */
    private function runSyncChunkedThroughRealPython(array $scriptedResponses, int $recoveryBudget = 6): array
    {
        $this->configureAvailablePython();
        config([
            'geo.analysis_chunked' => true,
            'geo.chunk_strict' => true,
            'geo.chunk_recovery_max_calls' => $recoveryBudget,
        ]);

        $callsRef = [];
        [$tenant, $user, $project, $execution] = $this->createExecutionFixture('running', 'sync');
        $runner = $this->buildRealPipelineRunner($scriptedResponses, $callsRef);
        $brief = new SkillBrief(
            self::SKILL,
            $project->id,
            $user->id,
            ['brand_name' => '示例品牌', 'model' => 'text'],
            executionId: $execution->id,
        );

        TenantContext::set($tenant);
        try {
            $result = $runner->execute($brief);
        } finally {
            TenantContext::forget();
        }

        return [$result, $execution->fresh(), $callsRef];
    }

    /**
     * @param  list<AiProviderCallResult|\Closure(array<string, mixed>): AiProviderCallResult>  $scriptedResponses
     * @param  list<array{prompt: string, system: ?string, options: array<string, mixed>}>  $calls
     */
    private function buildRealPipelineRunner(array $scriptedResponses, array &$calls): SkillAgentRunnerService
    {
        $calls = [];
        $ai = $this->createStub(AiProvider::class);
        $ai->method('generate')->willReturnCallback(
            function (string $prompt, ?string $system = null, array $options = []) use (&$calls, $scriptedResponses): AiProviderCallResult {
                $index = count($calls);
                $calls[] = compact('prompt', 'system', 'options');
                $this->assertArrayHasKey($index, $scriptedResponses, '发生了未预期的额外模型调用 #'.($index + 1));
                $entry = $scriptedResponses[$index];

                return $entry instanceof \Closure ? $entry($options) : $entry;
            },
        );

        $script = app(SkillAssetLoader::class)->getRenderScript(self::SKILL);
        $this->assertNotNull($script);
        $this->assertFileExists($script);

        $assets = new SkillAssets(self::SKILL, '# 解释型长文执行指令', [], $script, null, true);
        $skill = new SkillDefinition(
            self::SKILL,
            '解释型文章',
            SkillCategory::GeoContentProduction,
            'stable',
            false,
            2,
            '围绕单一搜索问题产出 2000–4000 字解释型长文',
        );

        $registry = $this->createStub(SkillRegistry::class);
        $registry->method('find')->willReturn($skill);

        $loader = $this->createStub(SkillAssetLoader::class);
        $loader->method('loadAll')->willReturn($assets);

        $prompts = $this->createStub(PromptTemplateService::class);
        $prompts->method('applyOverride')->willReturn($assets);

        $knowledge = $this->createStub(KnowledgeRetrieval::class);
        $knowledge->method('retrieve')->willReturn([]);
        $knowledge->method('buildContextString')->willReturn('');

        return new SkillAgentRunnerService(
            $registry,
            $ai,
            $knowledge,
            $loader,
            new RenderBridgeService,
            $prompts,
            app(ModelUsageRecorder::class),
        );
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Project, 3: SkillExecution}
     */
    private function createExecutionFixture(string $status, string $mode): array
    {
        $suffix = Str::lower(Str::random(8));
        $tenant = Tenant::query()->create([
            'subdomain' => 'r7-'.$suffix,
            'name' => 'R7 Contract '.$suffix,
            'plan' => 'basic',
            'status' => 'active',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin']);

        TenantContext::set($tenant);
        try {
            $project = Project::query()->create([
                'owner_id' => $user->id,
                'name' => 'R7 Project '.$suffix,
                'brand_name' => '示例品牌',
                'settings' => [],
            ]);
            $execution = SkillExecution::query()->create([
                'project_id' => $project->id,
                'user_id' => $user->id,
                'skill_id' => self::SKILL,
                'skill_name' => '解释型文章',
                'category' => SkillCategory::GeoContentProduction->value,
                'stage_index' => 2,
                'status' => $status,
                'execution_mode' => $mode,
                'input_data' => ['brand_name' => '示例品牌'],
            ]);
        } finally {
            TenantContext::forget();
        }

        return [$tenant, $user, $project, $execution];
    }

    private function jsonCallResult(array $payload, int $totalTokens): AiProviderCallResult
    {
        return new AiProviderCallResult(
            success: true,
            provider: 'local-test',
            model: 'text',
            content: json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            promptTokens: (int) floor($totalTokens / 2),
            completionTokens: $totalTokens - (int) floor($totalTokens / 2),
            totalTokens: $totalTokens,
            finishReason: 'stop',
        );
    }

    private function configureAvailablePython(): void
    {
        $titlePython = getenv('GEO_TEST_TITLE_PYTHON');
        if (is_string($titlePython) && $titlePython !== '') {
            config(['geo.python_bin' => $titlePython]);
        }
    }
}
