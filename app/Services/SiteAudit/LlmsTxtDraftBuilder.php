<?php

namespace App\Services\SiteAudit;

use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\SafeOutboundHttpClient;
use InvalidArgumentException;

/**
 * GEO-04 模块 ④：可选实验交付 llms.txt 草案导出器。
 *
 * P0 安全与产品红线：
 * 1. 仅根据用户显式提交并确认已公开的 URL 列表生成标准 Markdown；
 * 2. 绝不读取、查询或自动混入当前工作区的任何私有知识库（KnowledgeBase / KnowledgeDocument /
 *    KnowledgeChunk / EnterpriseKnowledgeProject）或未公开文章草稿；
 * 3. 每条公开 URL 均经过 SafeOutboundHttpClient::resolveTarget 安全校验，拒绝非 http(s) 协议与内网地址；
 * 4. 明确标注为「可选信息整理实验交付，不作为硬性评分项，不宣称可提升排名或收录」。
 */
final class LlmsTxtDraftBuilder
{
    public const EXPERIMENTAL_NOTICE = '可选信息整理实验交付：llms.txt 仅用于协助团队梳理站点公开导航，不作为 GEO 技术体检硬性评分项，主流搜索引擎（如 Google Search AI 功能）已明确说明无需新增专门 AI 文本文件，部署该文件不保证提升收录、排名或引用。请仅纳入已公开可访问的页面，严禁放入私有知识库或内部资料。';

    public function __construct(
        private readonly SafeOutboundHttpClient $safeHttp,
    ) {}

    /**
     * @param  list<array{url:string,title?:?string,description?:?string,section?:?string}>  $entries
     * @param  array{site_title?:?string,site_summary?:?string}  $meta
     * @return array{
     *     is_experimental: true,
     *     experimental_notice: string,
     *     site_title: string,
     *     site_summary: ?string,
     *     entries: list<array{url:string,title:string,description:?string,section:string}>,
     *     markdown: string,
     *     generated_at: string
     * }
     */
    public function build(array $entries, bool $confirmedPublic, array $meta = []): array
    {
        if (! $confirmedPublic) {
            throw new InvalidArgumentException('必须显式确认所选链接均为已公开页面后，才能生成 llms.txt 实验草案。');
        }

        if ($entries === []) {
            throw new InvalidArgumentException('请至少提供 1 条已确认公开的关键页面 URL。');
        }

        $enforcedOutbound = $this->safeHttp->withEnforcement();
        $normalizedEntries = [];
        $seenUrls = [];

        foreach ($entries as $index => $entry) {
            $rawUrl = trim((string) ($entry['url'] ?? ''));
            if ($rawUrl === '') {
                throw new InvalidArgumentException(sprintf('第 %d 条链接为空，请填写完整的公开 http(s) 地址。', $index + 1));
            }

            // 去锚点后交由 SafeOutboundHttpClient::resolveTarget 执行协议、内网 CIDR、回环与 DNS 安全校验（零真实发包）。
            $cleanUrl = preg_replace('/#.*$/', '', $rawUrl) ?? $rawUrl;
            try {
                $resolved = $enforcedOutbound->resolveTarget($cleanUrl, null, 'GET');
            } catch (OutboundRequestBlockedException $exception) {
                throw new InvalidArgumentException(sprintf(
                    '第 %d 条链接（%s）未通过公开地址安全校验（%s），llms.txt 仅允许包含公网可访问的 http(s) 页面。',
                    $index + 1,
                    mb_substr($rawUrl, 0, 120),
                    $exception->reasonCode,
                ));
            } catch (\Throwable) {
                throw new InvalidArgumentException(sprintf(
                    '第 %d 条链接（%s）域名无法解析或不是有效的公开 http(s) 地址。',
                    $index + 1,
                    mb_substr($rawUrl, 0, 120),
                ));
            }

            if (isset($seenUrls[$resolved->url])) {
                continue;
            }
            $seenUrls[$resolved->url] = true;

            $title = $this->cleanInline((string) ($entry['title'] ?? ''), 160);
            if ($title === '') {
                $title = $this->fallbackTitleFromUrl($resolved->url);
            }

            $description = $this->cleanInline((string) ($entry['description'] ?? ''), 300);
            $section = $this->cleanInline((string) ($entry['section'] ?? ''), 80);
            if ($section === '') {
                $section = '核心公开页面';
            }

            $normalizedEntries[] = [
                'url' => $resolved->url,
                'title' => $title,
                'description' => $description !== '' ? $description : null,
                'section' => $section,
            ];
        }

        if ($normalizedEntries === []) {
            throw new InvalidArgumentException('没有可用于生成 llms.txt 的有效公开 URL。');
        }

        $siteTitle = $this->cleanInline((string) ($meta['site_title'] ?? ''), 120);
        if ($siteTitle === '') {
            $siteTitle = (string) (parse_url($normalizedEntries[0]['url'], PHP_URL_HOST) ?: '官方网站');
        }
        $siteSummary = $this->cleanInline((string) ($meta['site_summary'] ?? ''), 300);

        $grouped = [];
        foreach ($normalizedEntries as $item) {
            $grouped[$item['section']][] = $item;
        }

        $lines = ['# '.$siteTitle, ''];
        if ($siteSummary !== '') {
            $lines[] = '> '.$siteSummary;
            $lines[] = '';
        }

        foreach ($grouped as $sectionName => $sectionItems) {
            $lines[] = '## '.$sectionName;
            $lines[] = '';
            foreach ($sectionItems as $item) {
                $bullet = sprintf('- [%s](%s)', $this->escapeMarkdownBracket($item['title']), $item['url']);
                if ($item['description'] !== null) {
                    $bullet .= ': '.$item['description'];
                }
                $lines[] = $bullet;
            }
            $lines[] = '';
        }

        return [
            'is_experimental' => true,
            'experimental_notice' => self::EXPERIMENTAL_NOTICE,
            'site_title' => $siteTitle,
            'site_summary' => $siteSummary !== '' ? $siteSummary : null,
            'entries' => $normalizedEntries,
            'markdown' => rtrim(implode("\n", $lines))."\n",
            'generated_at' => now()->toIso8601String(),
        ];
    }

    private function cleanInline(string $value, int $maxChars): string
    {
        $singleLine = preg_replace('/\s+/u', ' ', trim($value)) ?? '';

        return mb_substr($singleLine, 0, $maxChars);
    }

    private function escapeMarkdownBracket(string $title): string
    {
        return str_replace(['[', ']'], ['\\[', '\\]'], $title);
    }

    private function fallbackTitleFromUrl(string $url): string
    {
        $path = trim((string) (parse_url($url, PHP_URL_PATH) ?: ''), '/');
        if ($path === '') {
            return '官网首页';
        }

        return rawurldecode($path);
    }
}
