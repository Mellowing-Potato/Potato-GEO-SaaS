<?php

namespace Tests\Unit;

use App\Services\SiteAudit\RobotsRuleEvaluator;
use Tests\TestCase;

class RobotsRuleEvaluatorTest extends TestCase
{
    public function test_longest_path_match_and_equal_length_allow_tie_breaker_follow_rfc_9309(): void
    {
        $robots = <<<'TXT'
User-agent: *
Disallow: /docs/
Allow: /docs/public/
Disallow: /equal-tie
Allow: /equal-tie

User-agent: Googlebot
Disallow: /docs/*.pdf$
Allow: /docs/
TXT;

        $evaluator = new RobotsRuleEvaluator;

        // 1. Wildcard fallback for OAI-SearchBot on /docs/public/guide -> longer Allow (/docs/public/ = 13) beats Disallow (/docs/ = 6)
        $publicDoc = $evaluator->evaluate([
            'exists' => true,
            'url' => 'https://example.com/robots.txt',
            'status' => 200,
            'body' => $robots,
            'fetched_at' => '2026-11-30T08:00:00+08:00',
        ], 'https://example.com/docs/public/guide');

        $oaiPublic = collect($publicDoc['search_bots'])->firstWhere('bot', 'OAI-SearchBot');
        $this->assertNotNull($oaiPublic);
        $this->assertTrue($oaiPublic['allowed']);
        $this->assertSame('wildcard', $oaiPublic['group_source']);
        $this->assertSame('allow', $oaiPublic['matched_directive']);
        $this->assertSame('/docs/public/', $oaiPublic['matched_pattern']);
        $this->assertSame(3, $oaiPublic['line_number']);

        // 2. Wildcard equal-length tie (/equal-tie = 10 vs 10) -> RFC 9309 says Allow wins
        $tieEval = $evaluator->evaluate([
            'exists' => true,
            'url' => 'https://example.com/robots.txt',
            'status' => 200,
            'body' => $robots,
        ], 'https://example.com/equal-tie');
        $perplexityTie = collect($tieEval['search_bots'])->firstWhere('bot', 'PerplexityBot');
        $this->assertTrue($perplexityTie['allowed']);
        $this->assertSame('allow', $perplexityTie['matched_directive']);

        // 3. Googlebot specific group: end-anchor *.pdf$ (12 bytes) beats /docs/ (6 bytes) on .pdf, but not on .pdf?download=1
        $pdfEval = $evaluator->evaluate([
            'exists' => true,
            'url' => 'https://example.com/robots.txt',
            'status' => 200,
            'body' => $robots,
        ], 'https://example.com/docs/whitepaper.pdf');
        $googlePdf = collect($pdfEval['search_bots'])->firstWhere('bot', 'Googlebot');
        $this->assertFalse($googlePdf['allowed']);
        $this->assertSame('specific_agent', $googlePdf['group_source']);
        $this->assertSame('/docs/*.pdf$', $googlePdf['matched_pattern']);

        $pdfQueryEval = $evaluator->evaluate([
            'exists' => true,
            'url' => 'https://example.com/robots.txt',
            'status' => 200,
            'body' => $robots,
        ], 'https://example.com/docs/whitepaper.pdf?view=1');
        $googlePdfQuery = collect($pdfQueryEval['search_bots'])->firstWhere('bot', 'Googlebot');
        $this->assertTrue($googlePdfQuery['allowed']);
        $this->assertSame('/docs/', $googlePdfQuery['matched_pattern']);
    }

    public function test_search_bot_allowed_while_training_bot_disallowed_keeps_purposes_strictly_separate(): void
    {
        $robots = <<<'TXT'
User-agent: *
Allow: /

User-agent: OAI-SearchBot
Allow: /products/

User-agent: GPTBot
Disallow: /

User-agent: Google-Extended
Disallow: /

User-agent: ClaudeBot
Disallow: /
TXT;

        $result = (new RobotsRuleEvaluator)->evaluate([
            'exists' => true,
            'url' => 'https://example.com/robots.txt',
            'status' => 200,
            'body' => $robots,
        ], 'https://example.com/products/geo-suite');

        $this->assertSame('all_allowed', $result['search_status']);
        $this->assertSame('all_restricted', $result['training_status']);
        $this->assertSame([], $result['blocked_search_bots']);
        $this->assertEqualsCanonicalizing(['GPTBot', 'Google-Extended', 'ClaudeBot'], $result['restricted_training_bots']);

        $oai = collect($result['search_bots'])->firstWhere('bot', 'OAI-SearchBot');
        $gpt = collect($result['training_bots'])->firstWhere('bot', 'GPTBot');
        $this->assertTrue($oai['allowed']);
        $this->assertSame('search', $oai['category']);
        $this->assertFalse($gpt['allowed']);
        $this->assertSame('training', $gpt['category']);
        $this->assertSame('Disallow: /', $gpt['raw_rule_line']);

        $this->assertStringContainsString('无需为提升搜索可见性而放行训练爬虫', $result['guidance']);
        $this->assertStringContainsString('相互独立', $result['separation_notice']);
    }
}
