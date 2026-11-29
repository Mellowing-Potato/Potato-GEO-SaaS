<?php

namespace Tests\Feature;

use App\Services\DTOs\SkillBrief;
use App\Services\SkillAgent\RenderBridgeService;
use App\Services\SkillAgent\RenderResult;
use App\Services\SkillAgent\SkillAssetLoader;
use App\Services\SkillAgent\SkillAssets;
use App\Services\SkillAgent\SkillDeliveryAssembler;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ExplainerContractFixtures;
use Tests\TestCase;

/**
 * R7 长文报告质量契约回归：贯通真实 Python renderer 质量闸门与四段编排。
 *
 * 第一步固定真实渲染脚本对短正文、缺研究依据主题类别、缺必填字段数量的精确失败检查名，
 * 确保后续统一编排契约时绝不削弱任何 Python 渲染闸门或 2000–4000 字交付检查。
 */
class ExplainerQualityContractTest extends TestCase
{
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

    private function renderThroughRealPython(array $rawInput, int $executionId): RenderResult
    {
        $script = app(SkillAssetLoader::class)->getRenderScript(self::SKILL);
        $this->assertNotNull($script);
        $this->assertFileExists($script);

        $brief = new SkillBrief(self::SKILL, 1, 1, ['brand_name' => '示例品牌']);
        $prepared = app(SkillDeliveryAssembler::class)->prepareStructuredInput($rawInput, $brief);
        $assets = new SkillAssets(self::SKILL, '# 解释型文章指令', [], $script, null, true);

        return (new RenderBridgeService)->render($prepared, $assets, $executionId);
    }
}
