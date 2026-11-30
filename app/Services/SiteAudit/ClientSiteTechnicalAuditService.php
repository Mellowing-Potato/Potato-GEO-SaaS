<?php

namespace App\Services\SiteAudit;

use App\Models\Project;
use App\Models\ProjectSiteAudit;
use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;
use App\Services\SkillAgent\PageFactExtractor;
use App\Support\InstanceConfiguration;
use App\Support\TenantContext;
use DOMDocument;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Log;
use League\Uri\Exceptions\SyntaxError;
use League\Uri\UriString;
use Throwable;

/**
 * GEO-04：轻量客户官网 GEO 技术体检（只读诊断与修复建议，绝不建站）。
 *
 * 安全红线：
 * 1. 目标 URL、每一跳重定向、同源 robots.txt 与同源 sitemap 补充读取全部经
 *    SafeOutboundHttpClient::withEnforcement() + SecureHttpFactory，拒绝内网/回环/元数据地址与非 http(s) 协议；
 * 2. 只读不改站、不执行第三方 JavaScript、不发起任何模型推理计费；
 * 3. 被安全策略拦截或无法连通时抛出 SiteAuditBlockedException，绝不落库伪造合格报告。
 */
class ClientSiteTechnicalAuditService
{
    private const MAX_HTML_BYTES = 2_097_152;

    private const MAX_ROBOTS_BYTES = 262_144;

    private const MAX_SITEMAP_BYTES = 1_048_576;

    private const MAX_REDIRECTS = 3;

    private const TIMEOUT_SECONDS = 15;

    private const SUPPLEMENTAL_TIMEOUT_SECONDS = 10;

    private const CONNECT_TIMEOUT_SECONDS = 8;

    private const INTERNAL_REASON_CODES = [
        'secure_pending_request_required',
        'generic_http_middleware_forbidden',
        'fixed_context_unauthorized',
        'invalid_request_policy',
        'pinning_unavailable',
    ];

    public const CRAWL_DISCLAIMER = '成功抓取不等于已被搜索引擎收录或被 AI 引用；真实搜索/检索爬虫还会受站点 CDN/WAF、IP 策略、抓取配额及内容质量评估影响。本报告为单 URL 静态只读核验，不执行第三方 JavaScript，也不修改客户网站。';

    public function __construct(
        private readonly SafeOutboundHttpClient $safeHttp,
        private readonly SecureHttpFactory $http,
        private readonly PageFactExtractor $extractor,
        private readonly RobotsRuleEvaluator $robotsEvaluator,
        private readonly JsonLdConsistencyAnalyzer $jsonLdAnalyzer,
        private readonly LlmsTxtDraftBuilder $llmsBuilder,
    ) {}

    /**
     * 执行一次确定性只读技术体检并持久化项目级快照。
     *
     * @param  array{
     *     official_same_as_urls?: list<string>,
     *     created_by?: ?int
     * }  $options
     */
    public function runAudit(Project $project, string $rawUrl, array $options = []): ProjectSiteAudit
    {
        $tenantId = TenantContext::id();
        if (! $tenantId || (int) $project->tenant_id !== (int) $tenantId) {
            throw new SiteAuditBlockedException('project_scope_mismatch', '当前工作区无权访问该项目。');
        }

        $requestedInput = trim($rawUrl);
        if ($requestedInput === '') {
            throw new SiteAuditBlockedException('invalid_url', __('page_audit.fetch.invalid_url'));
        }

        $fetchUrl = $this->prepareOutboundUrl($requestedInput);
        $enforcedOutbound = $this->safeHttp->withEnforcement();

        $redirectChain = [];
        $currentHopFrom = $fetchUrl;
        $finalUrl = $fetchUrl;
        $captureRedirect = static function (string $redirectUrl) use (&$redirectChain, &$currentHopFrom, &$finalUrl): void {
            $redirectChain[] = [
                'hop' => count($redirectChain) + 1,
                'from' => $currentHopFrom,
                'to' => $redirectUrl,
            ];
            $currentHopFrom = $redirectUrl;
            $finalUrl = $redirectUrl;
        };

        try {
            $response = $enforcedOutbound->get(
                $this->request(self::TIMEOUT_SECONDS, 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.5'),
                $fetchUrl,
                self::MAX_HTML_BYTES,
                self::MAX_REDIRECTS,
                redirectValidator: $captureRedirect,
            );
        } catch (OutboundRequestBlockedException $exception) {
            throw $this->translateBlockedException($requestedInput, $exception);
        } catch (OutboundRequestFailedException) {
            throw new SiteAuditBlockedException(
                'timeout',
                __('page_audit.fetch.timeout', ['seconds' => self::TIMEOUT_SECONDS]),
            );
        } catch (Throwable $exception) {
            Log::error('ClientSiteTechnicalAuditService: unexpected fetch error', [
                'project_id' => $project->id,
                'host' => parse_url($fetchUrl, PHP_URL_HOST),
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            throw new SiteAuditBlockedException('unknown', __('page_audit.fetch.unknown'));
        }

        $auditedAt = now();
        $auditedAtIso = $auditedAt->toIso8601String();
        $statusCode = $response->status();
        $contentType = strtolower(trim((string) $response->header('Content-Type')));
        $xRobotsTag = trim((string) $response->header('X-Robots-Tag'));
        $isHtml = $contentType === '' || $this->looksLikeHtml($contentType);
        $rawBody = (string) $response->body();

        $robotsRaw = $this->fetchSameOriginRobots($finalUrl);
        $robotsDiagnosis = $this->robotsEvaluator->evaluate($robotsRaw, $finalUrl);
        $wildcardAllowed = (bool) ($robotsDiagnosis['wildcard_agent']['allowed'] ?? true);

        $extractedFacts = null;
        if ($statusCode < 400 && $isHtml && trim($rawBody) !== '' && $wildcardAllowed) {
            $extractedFacts = $this->extractor->extractForTechnicalAudit($rawBody, $finalUrl, [
                'fetched_at' => $auditedAtIso,
            ]);
        }

        $canonicalInfo = $this->evaluateCanonical(
            $extractedFacts['head']['canonical'] ?? null,
            $finalUrl,
            $extractedFacts !== null,
        );

        $sitemapInfo = $this->fetchSameOriginSitemap(
            $finalUrl,
            $canonicalInfo['resolved_url'] ?? null,
            is_array($robotsDiagnosis['robots_txt']['declared_sitemaps'] ?? null)
                ? $robotsDiagnosis['robots_txt']['declared_sitemaps']
                : [],
        );

        $indexability = $this->evaluateIndexability(
            $extractedFacts['head']['meta_robots'] ?? null,
            $extractedFacts['head']['meta_googlebot'] ?? null,
            $xRobotsTag !== '' ? $xRobotsTag : null,
        );

        $crawlFacts = $this->buildCrawlFacts(
            requestedUrl: $requestedInput,
            normalizedFetchUrl: $fetchUrl,
            finalUrl: $finalUrl,
            statusCode: $statusCode,
            contentType: $contentType !== '' ? $contentType : null,
            htmlBytes: strlen($rawBody),
            isHtml: $isHtml,
            wildcardAllowed: $wildcardAllowed,
            redirectChain: $redirectChain,
            extractedFacts: $extractedFacts,
            indexability: $indexability,
            canonicalInfo: $canonicalInfo,
            sitemapInfo: $sitemapInfo,
            xRobotsTag: $xRobotsTag !== '' ? $xRobotsTag : null,
            auditedAtIso: $auditedAtIso,
        );

        $settings = is_array($project->settings) ? $project->settings : [];
        $sameAsInput = array_values(array_filter(
            is_array($options['official_same_as_urls'] ?? null) ? $options['official_same_as_urls'] : [],
            'is_string',
        ));

        if ($extractedFacts !== null) {
            $jsonLdDiagnosis = $this->jsonLdAnalyzer->analyze(
                extractedFacts: $extractedFacts,
                finalUrl: $finalUrl,
                resolvedCanonicalUrl: $canonicalInfo['resolved_url'] ?? null,
                projectContext: [
                    'brand_name' => $project->brand_name,
                    'brand_url' => $project->brand_url,
                    'product_description' => is_string($settings['product_description'] ?? null)
                        ? $settings['product_description']
                        : null,
                    'official_same_as_urls' => $sameAsInput,
                ],
            );
        } else {
            $skipReason = match (true) {
                ! $wildcardAllowed => '目标路径被站点 robots.txt 的 User-agent: * 规则禁止，本工具遵守协议未解析正文与 JSON-LD。',
                $statusCode >= 400 => sprintf('目标页面返回 HTTP %d，未获取到可解析的正常网页正文。', $statusCode),
                ! $isHtml => sprintf('目标响应类型为 %s（非 HTML 网页），不适用 HTML 结构化数据核验。', $contentType),
                default => '目标页面响应体为空，无法提取 JSON-LD 与可见正文。',
            };
            $jsonLdDiagnosis = [
                'status' => 'skipped_unavailable_html',
                'skip_reason' => $skipReason,
                'block_count' => 0,
                'invalid_block_count' => 0,
                'detected_types' => [],
                'syntax_errors' => [],
                'missing_fields' => [],
                'fact_conflicts' => [],
                'recommended_types' => [],
                'recommended_json_ld' => null,
                'recommended_script_html' => null,
                'same_as_links_used' => [],
                'manual_review_notes' => [$skipReason],
                'deployment_notice' => JsonLdConsistencyAnalyzer::DEPLOYMENT_NOTICE,
            ];
        }

        $verdict = $this->computeVerdict($crawlFacts, $robotsDiagnosis, $jsonLdDiagnosis);

        return ProjectSiteAudit::query()->create([
            'tenant_id' => (int) $tenantId,
            'project_id' => (int) $project->id,
            'created_by' => isset($options['created_by']) ? (int) $options['created_by'] : null,
            'requested_url' => $requestedInput,
            'final_url' => $finalUrl,
            'http_status' => $statusCode,
            'verdict' => $verdict,
            'crawl_facts' => $crawlFacts,
            'robots_diagnosis' => $robotsDiagnosis,
            'json_ld_diagnosis' => $jsonLdDiagnosis,
            'llms_txt_draft' => null,
            'audited_at' => $auditedAt,
        ]);
    }

    /**
     * 基于用户显式确认的公开 URL 列表，为指定体检快照生成并保存可选实验交付 llms.txt 草案。
     *
     * @param  list<array{url:string,title?:?string,description?:?string,section?:?string}>  $entries
     * @param  array{site_title?:?string,site_summary?:?string}  $meta
     * @return array<string, mixed>
     */
    public function saveLlmsTxtDraft(
        ProjectSiteAudit $audit,
        Project $project,
        array $entries,
        bool $confirmedPublic,
        array $meta = [],
    ): array {
        $tenantId = TenantContext::id();
        if (! $tenantId || (int) $audit->tenant_id !== (int) $tenantId || (int) $audit->project_id !== (int) $project->id) {
            throw new SiteAuditBlockedException('project_scope_mismatch', '无权操作其他工作区或项目的体检快照。');
        }

        $defaultTitle = trim((string) ($meta['site_title'] ?? ''));
        if ($defaultTitle === '') {
            $defaultTitle = trim((string) ($project->brand_name ?: ($audit->crawl_facts['title'] ?? '')));
        }

        $defaultSummary = trim((string) ($meta['site_summary'] ?? ''));
        if ($defaultSummary === '') {
            $defaultSummary = trim((string) ($audit->crawl_facts['meta_description'] ?? ''));
        }

        $draft = $this->llmsBuilder->build($entries, $confirmedPublic, [
            'site_title' => $defaultTitle,
            'site_summary' => $defaultSummary,
        ]);

        $audit->forceFill(['llms_txt_draft' => $draft])->save();

        return $draft;
    }

    /**
     * 仅对完全不含协议头的裸域名（如 example.com/about）补齐 https://；
     * 任何非 http(s) 协议（如 ftp://、file://、javascript:、data:）原样交给 SafeOutboundHttpClient 拦截。
     */
    private function prepareOutboundUrl(string $input): string
    {
        $url = trim($input);
        if (preg_match('~^https?://~i', $url) === 1) {
            return preg_replace('/#.*$/', '', $url) ?? $url;
        }

        // 带显式协议头（如 ftp://、file:///、gopher://）或非层级协议（javascript:、data:、mailto:）
        if (preg_match('~^[A-Za-z][A-Za-z0-9+.-]*://~', $url) === 1
            || preg_match('~^[A-Za-z][A-Za-z0-9+-]*:(?!\d+(?:/|$))~', $url) === 1) {
            return $url;
        }

        $withScheme = 'https://'.ltrim($url, '/');

        return preg_replace('/#.*$/', '', $withScheme) ?? $withScheme;
    }

    /**
     * 同源 robots.txt 只读补充抓取（严格经 SafeOutboundHttpClient，且禁止跨源重定向）。
     *
     * @return array{exists:bool,url:string,status:?int,body?:string,reason?:string,fetched_at:string}
     */
    private function fetchSameOriginRobots(string $finalUrl): array
    {
        $origin = $this->originOf($finalUrl);
        $robotsUrl = $origin.'/robots.txt';
        $fetchedAt = now()->toIso8601String();

        try {
            $response = $this->safeHttp->withEnforcement()->get(
                $this->request(self::SUPPLEMENTAL_TIMEOUT_SECONDS, 'text/plain,*/*;q=0.5'),
                $robotsUrl,
                self::MAX_ROBOTS_BYTES,
                self::MAX_REDIRECTS,
                redirectValidator: function (string $redirectUrl) use ($origin): void {
                    if ($this->originOf($redirectUrl) !== $origin) {
                        throw new OutboundRequestBlockedException('cross_origin_robots_redirect');
                    }
                },
            );
        } catch (Throwable $exception) {
            return [
                'exists' => false,
                'url' => $robotsUrl,
                'status' => null,
                'reason' => $exception instanceof OutboundRequestBlockedException ? $exception->reasonCode : 'unreachable',
                'fetched_at' => $fetchedAt,
            ];
        }

        if (! $response->successful()) {
            return [
                'exists' => false,
                'url' => $robotsUrl,
                'status' => $response->status(),
                'reason' => 'http_'.$response->status(),
                'fetched_at' => $fetchedAt,
            ];
        }

        return [
            'exists' => true,
            'url' => $robotsUrl,
            'status' => $response->status(),
            'body' => (string) $response->body(),
            'fetched_at' => $fetchedAt,
        ];
    }

    /**
     * 同源 sitemap.xml 只读补充抓取与基础 XML 结构核验（绝不加载外部实体，禁止跨源跳转）。
     *
     * @param  list<string>  $declaredSitemaps
     * @return array<string, mixed>
     */
    private function fetchSameOriginSitemap(string $finalUrl, ?string $canonicalUrl, array $declaredSitemaps): array
    {
        $origin = $this->originOf($finalUrl);
        $sitemapUrl = $origin.'/sitemap.xml';

        foreach ($declaredSitemaps as $candidate) {
            $trimmed = trim($candidate);
            if ($trimmed !== '' && preg_match('~^https?://~i', $trimmed) === 1 && $this->originOf($trimmed) === $origin) {
                $sitemapUrl = preg_replace('/#.*$/', '', $trimmed) ?? $trimmed;
                break;
            }
        }

        $fetchedAt = now()->toIso8601String();

        try {
            $response = $this->safeHttp->withEnforcement()->get(
                $this->request(self::SUPPLEMENTAL_TIMEOUT_SECONDS, 'application/xml,text/xml,*/*;q=0.5'),
                $sitemapUrl,
                self::MAX_SITEMAP_BYTES,
                self::MAX_REDIRECTS,
                redirectValidator: function (string $redirectUrl) use ($origin): void {
                    if ($this->originOf($redirectUrl) !== $origin) {
                        throw new OutboundRequestBlockedException('cross_origin_sitemap_redirect');
                    }
                },
            );
        } catch (Throwable $exception) {
            return [
                'exists' => false,
                'url' => $sitemapUrl,
                'status' => null,
                'valid_xml' => false,
                'root_element' => null,
                'is_sitemap_index' => false,
                'url_count' => 0,
                'contains_target_url' => false,
                'sample_locs' => [],
                'reason' => $exception instanceof OutboundRequestBlockedException ? $exception->reasonCode : 'unreachable',
                'fetched_at' => $fetchedAt,
            ];
        }

        if (! $response->successful()) {
            return [
                'exists' => false,
                'url' => $sitemapUrl,
                'status' => $response->status(),
                'valid_xml' => false,
                'root_element' => null,
                'is_sitemap_index' => false,
                'url_count' => 0,
                'contains_target_url' => false,
                'sample_locs' => [],
                'reason' => 'http_'.$response->status(),
                'fetched_at' => $fetchedAt,
            ];
        }

        $body = trim((string) $response->body());
        if ($body === '') {
            return [
                'exists' => true,
                'url' => $sitemapUrl,
                'status' => $response->status(),
                'valid_xml' => false,
                'root_element' => null,
                'is_sitemap_index' => false,
                'url_count' => 0,
                'contains_target_url' => false,
                'sample_locs' => [],
                'reason' => 'empty_body',
                'fetched_at' => $fetchedAt,
            ];
        }

        $dom = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (! $loaded || ! $dom->documentElement) {
            return [
                'exists' => true,
                'url' => $sitemapUrl,
                'status' => $response->status(),
                'valid_xml' => false,
                'root_element' => null,
                'is_sitemap_index' => false,
                'url_count' => 0,
                'contains_target_url' => false,
                'sample_locs' => [],
                'reason' => 'invalid_xml',
                'fetched_at' => $fetchedAt,
            ];
        }

        $rootLocalName = strtolower((string) ($dom->documentElement->localName ?: $dom->documentElement->nodeName));
        $locNodes = $dom->getElementsByTagName('loc');
        $urlCount = $locNodes->length;
        $sampleLocs = [];
        $containsTarget = false;

        $comparableFinal = $this->normalizeComparableUrl($finalUrl);
        $comparableCanonical = $canonicalUrl ? $this->normalizeComparableUrl($canonicalUrl) : null;

        for ($i = 0; $i < $urlCount; $i++) {
            $locValue = trim((string) $locNodes->item($i)?->textContent);
            if ($locValue === '') {
                continue;
            }
            if (count($sampleLocs) < 5) {
                $sampleLocs[] = mb_substr($locValue, 0, 300);
            }
            $normLoc = $this->normalizeComparableUrl($locValue);
            if ($normLoc === $comparableFinal || ($comparableCanonical !== null && $normLoc === $comparableCanonical)) {
                $containsTarget = true;
            }
        }

        return [
            'exists' => true,
            'url' => $sitemapUrl,
            'status' => $response->status(),
            'valid_xml' => in_array($rootLocalName, ['urlset', 'sitemapindex'], true),
            'root_element' => $rootLocalName,
            'is_sitemap_index' => $rootLocalName === 'sitemapindex',
            'url_count' => $urlCount,
            'contains_target_url' => $containsTarget,
            'sample_locs' => $sampleLocs,
            'reason' => null,
            'fetched_at' => $fetchedAt,
        ];
    }

    /**
     * @return array{
     *     meta_robots: ?string,
     *     meta_googlebot: ?string,
     *     x_robots_tag: ?string,
     *     has_noindex: bool,
     *     has_nosnippet: bool,
     *     has_nofollow: bool,
     *     sources_blocking_index: list<string>,
     *     sources_blocking_snippet: list<string>
     * }
     */
    private function evaluateIndexability(?string $metaRobots, ?string $metaGooglebot, ?string $xRobotsTag): array
    {
        $sources = [
            'meta[name="robots"]' => $metaRobots,
            'meta[name="googlebot"]' => $metaGooglebot,
            'X-Robots-Tag' => $xRobotsTag,
        ];

        $hasNoindex = false;
        $hasNosnippet = false;
        $hasNofollow = false;
        $blockingIndex = [];
        $blockingSnippet = [];

        foreach ($sources as $sourceName => $rawValue) {
            if ($rawValue === null || trim($rawValue) === '') {
                continue;
            }
            $lower = strtolower($rawValue);
            // X-Robots-Tag 可能形如 "googlebot: noindex, nosnippet" 或 "noindex, nofollow"
            $tokens = preg_split('/[\s,;]+/', $lower) ?: [];
            $cleanTokens = array_map(static fn (string $t): string => trim($t, ':'), $tokens);

            if (in_array('noindex', $cleanTokens, true) || in_array('none', $cleanTokens, true)) {
                $hasNoindex = true;
                $blockingIndex[] = $sourceName.': '.$rawValue;
            }
            if (in_array('nosnippet', $cleanTokens, true) || preg_match('/\bmax-snippet\s*:\s*0\b/', $lower) === 1) {
                $hasNosnippet = true;
                $blockingSnippet[] = $sourceName.': '.$rawValue;
            }
            if (in_array('nofollow', $cleanTokens, true) || in_array('none', $cleanTokens, true)) {
                $hasNofollow = true;
            }
        }

        return [
            'meta_robots' => $metaRobots,
            'meta_googlebot' => $metaGooglebot,
            'x_robots_tag' => $xRobotsTag,
            'has_noindex' => $hasNoindex,
            'has_nosnippet' => $hasNosnippet,
            'has_nofollow' => $hasNofollow,
            'sources_blocking_index' => $blockingIndex,
            'sources_blocking_snippet' => $blockingSnippet,
        ];
    }

    /**
     * @return array{
     *     status: string,
     *     label: string,
     *     raw_href: ?string,
     *     resolved_url: ?string,
     *     same_host: ?bool
     * }
     */
    private function evaluateCanonical(?string $rawCanonical, string $finalUrl, bool $htmlInspected): array
    {
        if (! $htmlInspected) {
            return [
                'status' => 'not_applicable',
                'label' => '未解析 HTML，无法核验 canonical',
                'raw_href' => null,
                'resolved_url' => null,
                'same_host' => null,
            ];
        }

        if ($rawCanonical === null || trim($rawCanonical) === '') {
            return [
                'status' => 'missing',
                'label' => '缺失（未声明 <link rel="canonical">）',
                'raw_href' => null,
                'resolved_url' => null,
                'same_host' => null,
            ];
        }

        $trimmed = trim($rawCanonical);
        try {
            $resolved = UriString::resolve($trimmed, $finalUrl);
        } catch (SyntaxError) {
            return [
                'status' => 'invalid',
                'label' => '格式无效（canonical 地址语法错误）',
                'raw_href' => $trimmed,
                'resolved_url' => null,
                'same_host' => null,
            ];
        }

        $scheme = strtolower((string) (parse_url($resolved, PHP_URL_SCHEME) ?: ''));
        $host = strtolower((string) (parse_url($resolved, PHP_URL_HOST) ?: ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return [
                'status' => 'invalid',
                'label' => '协议无效（canonical 必须使用 http 或 https）',
                'raw_href' => $trimmed,
                'resolved_url' => $resolved,
                'same_host' => false,
            ];
        }

        $sameHost = $host === strtolower((string) (parse_url($finalUrl, PHP_URL_HOST) ?: ''));
        if ($this->normalizeComparableUrl($resolved) === $this->normalizeComparableUrl($finalUrl)) {
            return [
                'status' => 'self',
                'label' => '自指规范（canonical 与当前最终地址一致）',
                'raw_href' => $trimmed,
                'resolved_url' => $resolved,
                'same_host' => true,
            ];
        }

        return [
            'status' => 'cross_page',
            'label' => $sameHost
                ? '跨页指向（canonical 指向同站其他 URL，搜索引擎可能将当前页合并至目标页）'
                : '跨域指向（canonical 指向外部域名，当前页可能让渡索引归属）',
            'raw_href' => $trimmed,
            'resolved_url' => $resolved,
            'same_host' => $sameHost,
        ];
    }

    /**
     * @param  list<array{hop:int,from:string,to:string}>  $redirectChain
     * @param  ?array<string, mixed>  $extractedFacts
     * @param  array<string, mixed>  $indexability
     * @param  array<string, mixed>  $canonicalInfo
     * @param  array<string, mixed>  $sitemapInfo
     * @return array<string, mixed>
     */
    private function buildCrawlFacts(
        string $requestedUrl,
        string $normalizedFetchUrl,
        string $finalUrl,
        int $statusCode,
        ?string $contentType,
        int $htmlBytes,
        bool $isHtml,
        bool $wildcardAllowed,
        array $redirectChain,
        ?array $extractedFacts,
        array $indexability,
        array $canonicalInfo,
        array $sitemapInfo,
        ?string $xRobotsTag,
        string $auditedAtIso,
    ): array {
        $charCount = (int) ($extractedFacts['prose']['first_paint_char_count'] ?? 0);
        $proseSample = (string) ($extractedFacts['prose']['first_paint_sample'] ?? '');

        if ($extractedFacts === null) {
            $readabilityStatus = 'not_applicable';
            $readabilityLabel = ! $wildcardAllowed
                ? '受通用 robots.txt 限制未解析正文'
                : ($statusCode >= 400 ? 'HTTP 错误响应未解析正文' : '非 HTML 或空响应体');
        } elseif ($charCount === 0) {
            $readabilityStatus = 'empty_or_js_only';
            $readabilityLabel = '静态正文为空（0 字，疑似纯客户端 JS 渲染，不支持执行 JS 的检索器无法读取正文）';
        } elseif ($charCount < 200) {
            $readabilityStatus = 'thin_or_js_shell';
            $readabilityLabel = sprintf('静态正文偏少（仅 %d 字，核心内容可能依赖前端脚本渲染或正文信息密度不足）', $charCount);
        } else {
            $readabilityStatus = 'good';
            $readabilityLabel = sprintf('静态 HTML 正文可读（首屏提取 %d 字）', $charCount);
        }

        $headEvidence = is_array($extractedFacts['head_evidence'] ?? null) ? $extractedFacts['head_evidence'] : [];

        return [
            'requested_url' => $requestedUrl,
            'normalized_fetch_url' => $normalizedFetchUrl,
            'final_url' => $finalUrl,
            'http_status' => $statusCode,
            'redirected' => $redirectChain !== [],
            'redirect_count' => count($redirectChain),
            'redirect_chain' => $redirectChain,
            'content_type' => $contentType,
            'html_bytes' => $htmlBytes,
            'is_html' => $isHtml,
            'wildcard_robots_allowed' => $wildcardAllowed,
            'lang' => $extractedFacts['lang'] ?? null,
            'title' => $extractedFacts['head']['title'] ?? null,
            'meta_description' => $extractedFacts['head']['meta_description'] ?? null,
            'h1_count' => (int) ($extractedFacts['heading_outline']['h1_count'] ?? 0),
            'h1_texts' => $extractedFacts['heading_outline']['h1_texts'] ?? [],
            'heading_skips' => $extractedFacts['heading_outline']['level_skips'] ?? [],
            'first_paint_char_count' => $charCount,
            'first_paint_sample' => mb_substr($proseSample, 0, 360),
            'readability_status' => $readabilityStatus,
            'readability_label' => $readabilityLabel,
            'indexability' => $indexability,
            'canonical' => $canonicalInfo,
            'sitemap' => $sitemapInfo,
            'evidence_snippets' => [
                'http_response' => sprintf('HTTP %d · %s', $statusCode, $finalUrl),
                'x_robots_tag_header' => $xRobotsTag,
                'title_tag' => $headEvidence['title_tag'] ?? null,
                'meta_robots_tag' => $headEvidence['meta_robots_tag'] ?? null,
                'meta_googlebot_tag' => $headEvidence['meta_googlebot_tag'] ?? null,
                'canonical_tag' => $headEvidence['canonical_tag'] ?? null,
                'prose_excerpt' => $proseSample !== '' ? mb_substr($proseSample, 0, 220) : null,
            ],
            'fetched_at' => $auditedAtIso,
            'crawl_disclaimer' => self::CRAWL_DISCLAIMER,
        ];
    }

    /**
     * @param  array<string, mixed>  $crawlFacts
     * @param  array<string, mixed>  $robotsDiagnosis
     * @param  array<string, mixed>  $jsonLdDiagnosis
     */
    private function computeVerdict(array $crawlFacts, array $robotsDiagnosis, array $jsonLdDiagnosis): string
    {
        if ((int) ($crawlFacts['http_status'] ?? 500) >= 400
            || ! ($crawlFacts['is_html'] ?? false)
            || ! ($crawlFacts['wildcard_robots_allowed'] ?? true)
            || ($crawlFacts['indexability']['has_noindex'] ?? false)
            || ($robotsDiagnosis['search_status'] ?? '') === 'all_blocked') {
            return ProjectSiteAudit::VERDICT_BLOCKED;
        }

        // 注意：仅限制模型训练爬虫（training_status != all_allowed）绝不降级 verdict！
        if (($robotsDiagnosis['search_status'] ?? '') !== 'all_allowed'
            || ($crawlFacts['indexability']['has_nosnippet'] ?? false)
            || ($crawlFacts['canonical']['status'] ?? '') !== 'self'
            || ($crawlFacts['readability_status'] ?? '') !== 'good'
            || ($jsonLdDiagnosis['syntax_errors'] ?? []) !== []
            || ($jsonLdDiagnosis['fact_conflicts'] ?? []) !== []
            || ($jsonLdDiagnosis['missing_fields'] ?? []) !== []) {
            return ProjectSiteAudit::VERDICT_ATTENTION;
        }

        return ProjectSiteAudit::VERDICT_READY;
    }

    private function request(int $timeout, string $accept): PendingRequest
    {
        return $this->http->timeout($timeout)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->withHeaders([
                'User-Agent' => InstanceConfiguration::userAgent(),
                'Accept' => $accept,
                'Accept-Language' => 'zh-CN,zh;q=0.9,en;q=0.8',
                'Cache-Control' => 'no-cache',
            ]);
    }

    private function originOf(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = isset($parts['port']) && (int) $parts['port'] !== $defaultPort
            ? ':'.(int) $parts['port']
            : '';

        return $scheme.'://'.$host.$port;
    }

    private function normalizeComparableUrl(string $url): string
    {
        $trimmed = trim($url);
        if (preg_match('~^([A-Za-z][A-Za-z0-9+.-]*)://([^/?#]+)(.*)$~', $trimmed, $m) !== 1) {
            return $trimmed;
        }
        $scheme = strtolower($m[1]);
        $authority = strtolower($m[2]);
        $authority = preg_replace('/:80$/', '', $authority) ?? $authority;
        $authority = preg_replace('/:443$/', '', $authority) ?? $authority;
        $rest = $m[3];
        $hashPos = strpos($rest, '#');
        if ($hashPos !== false) {
            $rest = substr($rest, 0, $hashPos);
        }
        if ($rest === '') {
            $rest = '/';
        }

        return $scheme.'://'.$authority.$rest;
    }

    private function looksLikeHtml(string $contentType): bool
    {
        return str_contains($contentType, 'text/html')
            || str_contains($contentType, 'application/xhtml');
    }

    private function translateBlockedException(
        string $requestedUrl,
        OutboundRequestBlockedException $exception,
    ): SiteAuditBlockedException {
        $reason = $exception->reasonCode;

        if (in_array($reason, self::INTERNAL_REASON_CODES, true)) {
            Log::error('ClientSiteTechnicalAuditService: outbound chain misconfigured', [
                'reason_code' => $reason,
                'host' => parse_url($requestedUrl, PHP_URL_HOST),
            ]);

            return new SiteAuditBlockedException(
                'outbound_misconfigured',
                __('page_audit.fetch.outbound_misconfigured'),
                $reason,
            );
        }

        return match ($reason) {
            'unsafe_address', 'ambiguous_ip', 'mapped_address', 'magpie_target_reserved', 'invalid_address' => new SiteAuditBlockedException(
                'private_address',
                __('page_audit.fetch.private_address'),
                $reason,
            ),
            'invalid_scheme' => new SiteAuditBlockedException(
                'invalid_scheme',
                '仅支持对公开的 http:// 或 https:// 网页执行技术体检，已拒绝非 http(s) 协议。',
                $reason,
            ),
            'redirect_limit_exceeded', 'invalid_redirect' => new SiteAuditBlockedException(
                'redirect_loop',
                __('page_audit.fetch.redirect_loop', ['limit' => self::MAX_REDIRECTS]),
                $reason,
            ),
            'response_too_large' => new SiteAuditBlockedException(
                'too_large',
                __('page_audit.fetch.too_large', ['limit' => '2MB']),
                $reason,
            ),
            'dns_resolution_failed' => new SiteAuditBlockedException(
                'dns_failed',
                __('page_audit.fetch.dns_failed'),
                $reason,
            ),
            default => new SiteAuditBlockedException(
                'invalid_url',
                __('page_audit.fetch.invalid_url'),
                $reason,
            ),
        };
    }
}
