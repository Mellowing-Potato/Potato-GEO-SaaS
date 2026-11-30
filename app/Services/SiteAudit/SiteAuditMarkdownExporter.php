<?php

namespace App\Services\SiteAudit;

use App\Models\ProjectSiteAudit;

/**
 * 将确定性站点技术体检快照导出为可交付的 Markdown 报告。
 */
final class SiteAuditMarkdownExporter
{
    public function toMarkdown(ProjectSiteAudit $audit): string
    {
        $crawl = is_array($audit->crawl_facts) ? $audit->crawl_facts : [];
        $robots = is_array($audit->robots_diagnosis) ? $audit->robots_diagnosis : [];
        $jsonLd = is_array($audit->json_ld_diagnosis) ? $audit->json_ld_diagnosis : [];
        $llms = is_array($audit->llms_txt_draft) ? $audit->llms_txt_draft : null;

        $verdictLabel = match ($audit->verdict) {
            ProjectSiteAudit::VERDICT_READY => '基础就绪（未检出硬性抓取/结构化冲突）',
            ProjectSiteAudit::VERDICT_BLOCKED => '存在抓取或索引阻断项',
            default => '存在待优化项',
        };

        $lines = [];
        $lines[] = '# 客户官网 GEO 技术体检报告（只读确定性诊断）';
        $lines[] = '';
        $lines[] = '- 体检快照 ID：#'.$audit->id;
        $lines[] = '- 请求地址：'.$audit->requested_url;
        $lines[] = '- 最终规范地址：'.($audit->final_url ?? '未到达');
        $lines[] = '- HTTP 状态码：'.($audit->http_status ?? '未获取');
        $lines[] = '- 诊断结论：'.$verdictLabel;
        $lines[] = '- 体检时间：'.($audit->audited_at?->toIso8601String() ?? ($crawl['fetched_at'] ?? ''));
        $lines[] = '- 计费说明：零模型调用（纯确定性协议与 DOM 规则核验，只读不改站）';
        $lines[] = '';
        $lines[] = '> 边界说明：'.($crawl['crawl_disclaimer'] ?? ClientSiteTechnicalAuditService::CRAWL_DISCLAIMER);
        $lines[] = '';

        // 1. 可抓取与索引事实
        $lines[] = '## 一、可抓取与索引事实';
        $lines[] = '';
        $redirects = is_array($crawl['redirect_chain'] ?? null) ? $crawl['redirect_chain'] : [];
        $lines[] = '- 重定向跳数：'.count($redirects);
        foreach ($redirects as $hop) {
            $lines[] = sprintf('  - 第 %d 跳：%s → %s', (int) ($hop['hop'] ?? 1), (string) ($hop['from'] ?? ''), (string) ($hop['to'] ?? ''));
        }
        $lines[] = '- Content-Type：'.($crawl['content_type'] ?? '未返回');
        $lines[] = '- 静态首屏可见字数：'.(int) ($crawl['first_paint_char_count'] ?? 0).'（状态：'.($crawl['readability_label'] ?? $crawl['readability_status'] ?? '未知').'）';
        $lines[] = '- noindex 状态：'.(($crawl['indexability']['has_noindex'] ?? false) ? '检出 noindex（阻断收录）' : '未检出 noindex');
        $lines[] = '- nosnippet 状态：'.(($crawl['indexability']['has_nosnippet'] ?? false) ? '检出 nosnippet / max-snippet:0（限制摘要引用）' : '未检出 nosnippet');
        $lines[] = '- Canonical 状态：'.($crawl['canonical']['label'] ?? $crawl['canonical']['status'] ?? '未知')
            .(! empty($crawl['canonical']['resolved_url']) ? '（'.$crawl['canonical']['resolved_url'].'）' : '');
        $sitemap = is_array($crawl['sitemap'] ?? null) ? $crawl['sitemap'] : [];
        $lines[] = '- Sitemap 核验：'.(($sitemap['exists'] ?? false)
            ? sprintf('已检出（%s，共 %d 条 `<loc>`，包含当前页：%s）', (string) ($sitemap['url'] ?? ''), (int) ($sitemap['url_count'] ?? 0), ($sitemap['contains_target_url'] ?? false) ? '是' : '否')
            : '未检出有效同源 Sitemap（'.($sitemap['url'] ?? '').'）');
        $lines[] = '';

        $evidence = is_array($crawl['evidence_snippets'] ?? null) ? $crawl['evidence_snippets'] : [];
        if ($evidence !== []) {
            $lines[] = '### 原始证据片段';
            foreach ($evidence as $label => $snippet) {
                if ($snippet !== null && $snippet !== '') {
                    $lines[] = sprintf('- `%s`：`%s`', $label, str_replace('`', "'", (string) $snippet));
                }
            }
            $lines[] = '';
        }

        // 2. robots.txt 精确规则诊断
        $lines[] = '## 二、robots.txt 机器人路径规则诊断（RFC 9309 最长路径匹配）';
        $lines[] = '';
        $lines[] = '> '.($robots['separation_notice'] ?? RobotsRuleEvaluator::SEPARATION_NOTICE);
        $lines[] = '';
        $lines[] = '- 检测目标路径：`'.($robots['target_path'] ?? '/').'`';
        $lines[] = '- 策略建议：'.($robots['guidance'] ?? '');
        $lines[] = '';

        $lines[] = '### 2.1 搜索检索爬虫（决定搜索收录与联网回答引用）';
        $lines[] = '';
        $lines[] = '| 机器人 UA | 状态 | 命中规则组 | 原始规则行 | 用途说明 |';
        $lines[] = '| --- | --- | --- | --- | --- |';
        foreach ($robots['search_bots'] ?? [] as $bot) {
            $lines[] = sprintf(
                '| `%s` | %s | %s | %s | %s |',
                $bot['bot'] ?? '',
                ($bot['allowed'] ?? true) ? '允许' : '禁止',
                $bot['matched_agent'] ? '`User-agent: '.$bot['matched_agent'].'`' : '未单列',
                ! empty($bot['raw_rule_line']) ? sprintf('第 %d 行 `%s`', (int) ($bot['line_number'] ?? 0), str_replace('|', '\\|', (string) $bot['raw_rule_line'])) : '无拦截规则',
                $bot['purpose_label'] ?? '',
            );
        }
        $lines[] = '';

        $lines[] = '### 2.2 模型训练爬虫（控制训练语料采集，与搜索可见性目的独立）';
        $lines[] = '';
        $lines[] = '| 机器人 UA | 状态 | 命中规则组 | 原始规则行 | 用途说明 |';
        $lines[] = '| --- | --- | --- | --- | --- |';
        foreach ($robots['training_bots'] ?? [] as $bot) {
            $lines[] = sprintf(
                '| `%s` | %s | %s | %s | %s |',
                $bot['bot'] ?? '',
                ($bot['allowed'] ?? true) ? '允许采集' : '已限制训练采集',
                $bot['matched_agent'] ? '`User-agent: '.$bot['matched_agent'].'`' : '未单列',
                ! empty($bot['raw_rule_line']) ? sprintf('第 %d 行 `%s`', (int) ($bot['line_number'] ?? 0), str_replace('|', '\\|', (string) $bot['raw_rule_line'])) : '无拦截规则',
                $bot['purpose_label'] ?? '',
            );
        }
        $lines[] = '';

        // 3. JSON-LD
        $lines[] = '## 三、JSON-LD 结构化数据与页面可见事实一致性';
        $lines[] = '';
        $detectedTypes = is_array($jsonLd['detected_types'] ?? null) ? $jsonLd['detected_types'] : [];
        $lines[] = '- 检出 JSON-LD 块数：'.(int) ($jsonLd['block_count'] ?? 0).'（语法错误块数：'.(int) ($jsonLd['invalid_block_count'] ?? 0).'）';
        $lines[] = '- 检出 `@type`：'.($detectedTypes !== [] ? implode(', ', $detectedTypes) : '无');
        $lines[] = '';

        $lines[] = '### 3.1 语法错误';
        if (($jsonLd['syntax_errors'] ?? []) === []) {
            $lines[] = '- 未检出 JSON-LD 语法错误。';
        } else {
            foreach ($jsonLd['syntax_errors'] as $err) {
                $lines[] = sprintf('- 第 %d 块语法错误：%s（片段：`%s`）', (int) ($err['block_index'] ?? 1), (string) ($err['error'] ?? ''), str_replace('`', "'", (string) ($err['raw_snippet'] ?? '')));
            }
        }
        $lines[] = '';

        $lines[] = '### 3.2 与页面可见事实或项目品牌的冲突';
        if (($jsonLd['fact_conflicts'] ?? []) === []) {
            $lines[] = '- 未检出 JSON-LD 与页面可见标题/品牌/URL 的事实冲突。';
        } else {
            foreach ($jsonLd['fact_conflicts'] as $conflict) {
                $lines[] = sprintf(
                    '- **%s**：%s（JSON-LD 值：`%s`；页面/项目依据：`%s`）',
                    (string) ($conflict['field'] ?? ''),
                    (string) ($conflict['message'] ?? ''),
                    str_replace('`', "'", (string) ($conflict['json_ld_value'] ?? '')),
                    str_replace('`', "'", (string) ($conflict['expected_evidence'] ?? '')),
                );
            }
        }
        $lines[] = '';

        $lines[] = '### 3.3 缺失推荐字段';
        if (($jsonLd['missing_fields'] ?? []) === []) {
            $lines[] = '- 未检出关键推荐字段缺失。';
        } else {
            foreach ($jsonLd['missing_fields'] as $missing) {
                $lines[] = sprintf('- `%s`：%s', (string) ($missing['field'] ?? ''), (string) ($missing['message'] ?? ''));
            }
        }
        $lines[] = '';

        if (! empty($jsonLd['recommended_script_html'])) {
            $lines[] = '### 3.4 建议部署的 JSON-LD 修复代码片段（需人工确认后交网站管理员部署）';
            $lines[] = '';
            $lines[] = '> '.($jsonLd['deployment_notice'] ?? JsonLdConsistencyAnalyzer::DEPLOYMENT_NOTICE);
            $lines[] = '';
            $lines[] = '```html';
            $lines[] = (string) $jsonLd['recommended_script_html'];
            $lines[] = '```';
            $lines[] = '';
        }

        // 4. llms.txt
        $lines[] = '## 四、可选实验交付：llms.txt 草案';
        $lines[] = '';
        $lines[] = '> '.LlmsTxtDraftBuilder::EXPERIMENTAL_NOTICE;
        $lines[] = '';
        if ($llms !== null && ! empty($llms['markdown'])) {
            $lines[] = '```markdown';
            $lines[] = rtrim((string) $llms['markdown']);
            $lines[] = '```';
        } else {
            $lines[] = '- 当前快照尚未生成 `llms.txt` 可选草案（可在工作台中勾选确认公开 URL 后按需导出）。';
        }
        $lines[] = '';

        return implode("\n", $lines);
    }
}
