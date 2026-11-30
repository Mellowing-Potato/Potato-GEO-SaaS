<?php

namespace App\Services\SiteAudit;

/**
 * GEO-04 模块 ③：JSON-LD 结构化数据校验、可见事实一致性比对与修复片段生成器。
 *
 * 严格区分三类问题：
 * 1. syntax_errors：JSON-LD 语法解析错误；
 * 2. missing_fields：缺失关键推荐属性（如 Organization.name、Article.headline 等）；
 * 3. fact_conflicts：JSON-LD 字段值与页面可见标题 / H1 / 正文 / 规范 URL 或项目已确认品牌事实直接冲突。
 *
 * 修复片段红线：sameAs 仅使用用户/项目已提供的官方公开链接，绝不编造不存在的社交主页或外链。
 */
final class JsonLdConsistencyAnalyzer
{
    private const ARTICLE_TYPES = ['Article', 'NewsArticle', 'BlogPosting', 'TechArticle', 'Report'];

    private const ORGANIZATION_TYPES = ['Organization', 'Corporation', 'LocalBusiness', 'OnlineBusiness'];

    private const PRODUCT_TYPES = ['Product', 'SoftwareApplication', 'WebApplication'];

    public const DEPLOYMENT_NOTICE = '以下修复片段仅根据当前项目已确认的品牌事实与本次页面可见内容生成，未编造任何未确认链接。请人工核对字段（如发布时间、作者等）后交由网站管理员部署，言及不会自动修改客户站点。';

    /**
     * @param  array<string, mixed>  $extractedFacts  PageFactExtractor::extractForTechnicalAudit() 返回值
     * @param  array{
     *     brand_name?: ?string,
     *     brand_url?: ?string,
     *     product_description?: ?string,
     *     official_same_as_urls?: list<string>
     * }  $projectContext
     * @return array<string, mixed>
     */
    public function analyze(
        array $extractedFacts,
        string $finalUrl,
        ?string $resolvedCanonicalUrl,
        array $projectContext = [],
    ): array {
        $blocksDetail = is_array($extractedFacts['json_ld_blocks_detail'] ?? null)
            ? $extractedFacts['json_ld_blocks_detail']
            : [];

        $visibleTitle = trim((string) ($extractedFacts['head']['title'] ?? ''));
        $metaDescription = trim((string) ($extractedFacts['head']['meta_description'] ?? ''));
        $ogTitle = trim((string) ($extractedFacts['head']['og']['og:title'] ?? ''));
        $ogSiteName = trim((string) ($extractedFacts['head']['og']['og:site_name'] ?? ''));
        $h1Texts = array_values(array_filter(array_map(
            'trim',
            is_array($extractedFacts['heading_outline']['h1_texts'] ?? null)
                ? $extractedFacts['heading_outline']['h1_texts']
                : [],
        )));
        $visibleProse = trim((string) ($extractedFacts['visible_prose_text']
            ?? $extractedFacts['prose']['first_paint_sample']
            ?? ''));
        $lang = trim((string) ($extractedFacts['lang'] ?? ''));
        $hasArticleLandmark = (bool) ($extractedFacts['landmarks']['has_article'] ?? false);

        $brandName = trim((string) ($projectContext['brand_name'] ?? ''));
        $brandUrl = trim((string) ($projectContext['brand_url'] ?? ''));
        $productDescription = trim((string) ($projectContext['product_description'] ?? ''));
        $confirmedSameAs = $this->sanitizePublicUrls($projectContext['official_same_as_urls'] ?? []);

        $syntaxErrors = [];
        $entities = [];
        $detectedTypes = [];

        foreach ($blocksDetail as $block) {
            if (! ($block['valid_json'] ?? false)) {
                $syntaxErrors[] = [
                    'issue_kind' => 'syntax_error',
                    'block_index' => (int) ($block['block_index'] ?? 0),
                    'error' => (string) ($block['syntax_error'] ?? 'JSON 语法无效'),
                    'raw_snippet' => (string) ($block['raw_snippet'] ?? ''),
                ];

                continue;
            }

            $decoded = $block['decoded'] ?? null;
            if (is_array($decoded)) {
                $collected = $this->collectEntities($decoded, (int) ($block['block_index'] ?? 1));
                foreach ($collected as $entity) {
                    $entities[] = $entity;
                    foreach ($entity['types'] as $type) {
                        $detectedTypes[] = $type;
                    }
                }
            }
        }

        $detectedTypes = array_values(array_unique($detectedTypes));
        $missingFields = [];
        $factConflicts = [];

        if (count($blocksDetail) === 0) {
            $missingFields[] = [
                'issue_kind' => 'missing_field',
                'entity_type' => 'Document',
                'field' => 'application/ld+json',
                'message' => '页面未包含任何 <script type="application/ld+json"> 结构化数据块。',
            ];
        } elseif ($syntaxErrors === [] && $entities === []) {
            $missingFields[] = [
                'issue_kind' => 'missing_field',
                'entity_type' => 'Unknown',
                'field' => '@type',
                'message' => 'JSON-LD 语法有效，但未声明可识别的 @type 实体类型。',
            ];
        }

        foreach ($entities as $entity) {
            $data = $entity['data'];
            $blockIndex = $entity['block_index'];
            $isTopLevel = $entity['top_level'];

            foreach ($entity['types'] as $type) {
                if (in_array($type, self::ORGANIZATION_TYPES, true)) {
                    $this->checkOrganizationEntity(
                        $type,
                        $data,
                        $blockIndex,
                        $isTopLevel,
                        $finalUrl,
                        $brandName,
                        $brandUrl,
                        $visibleTitle,
                        $h1Texts,
                        $ogTitle,
                        $ogSiteName,
                        $visibleProse,
                        $missingFields,
                        $factConflicts,
                    );
                } elseif (in_array($type, self::PRODUCT_TYPES, true)) {
                    $this->checkProductEntity(
                        $type,
                        $data,
                        $blockIndex,
                        $finalUrl,
                        $resolvedCanonicalUrl,
                        $brandName,
                        $visibleTitle,
                        $h1Texts,
                        $ogTitle,
                        $ogSiteName,
                        $visibleProse,
                        $missingFields,
                        $factConflicts,
                    );
                } elseif (in_array($type, self::ARTICLE_TYPES, true)) {
                    $this->checkArticleEntity(
                        $type,
                        $data,
                        $blockIndex,
                        $finalUrl,
                        $resolvedCanonicalUrl,
                        $brandName,
                        $visibleTitle,
                        $h1Texts,
                        $ogTitle,
                        $ogSiteName,
                        $visibleProse,
                        $missingFields,
                        $factConflicts,
                    );
                } elseif ($type === 'FAQPage') {
                    $this->checkFaqEntity(
                        $data,
                        $blockIndex,
                        $finalUrl,
                        $resolvedCanonicalUrl,
                        $h1Texts,
                        $visibleProse,
                        $missingFields,
                        $factConflicts,
                    );
                } elseif ($type === 'WebPage') {
                    $this->checkWebPageEntity(
                        $data,
                        $blockIndex,
                        $finalUrl,
                        $resolvedCanonicalUrl,
                        $visibleTitle,
                        $h1Texts,
                        $ogTitle,
                        $visibleProse,
                        $factConflicts,
                    );
                }
            }
        }

        $repair = $this->buildRepairSnippet(
            finalUrl: $finalUrl,
            resolvedCanonicalUrl: $resolvedCanonicalUrl,
            detectedTypes: $detectedTypes,
            entities: $entities,
            hasArticleLandmark: $hasArticleLandmark,
            visibleTitle: $visibleTitle,
            h1Texts: $h1Texts,
            metaDescription: $metaDescription,
            ogSiteName: $ogSiteName,
            visibleProse: $visibleProse,
            lang: $lang,
            brandName: $brandName,
            brandUrl: $brandUrl,
            productDescription: $productDescription,
            confirmedSameAs: $confirmedSameAs,
        );

        $status = match (true) {
            $syntaxErrors !== [] || $factConflicts !== [] => 'conflict_or_invalid',
            $missingFields !== [] => 'incomplete',
            default => 'consistent',
        };

        return [
            'status' => $status,
            'block_count' => count($blocksDetail),
            'invalid_block_count' => count($syntaxErrors),
            'detected_types' => $detectedTypes,
            'syntax_errors' => $syntaxErrors,
            'missing_fields' => $missingFields,
            'fact_conflicts' => $factConflicts,
            'recommended_types' => $repair['recommended_types'],
            'recommended_json_ld' => $repair['json_ld'],
            'recommended_script_html' => $repair['script_html'],
            'same_as_links_used' => $confirmedSameAs,
            'manual_review_notes' => $repair['manual_review_notes'],
            'deployment_notice' => self::DEPLOYMENT_NOTICE,
        ];
    }

    /**
     * @param  array<mixed>  $node
     * @return list<array{block_index:int,top_level:bool,types:list<string>,data:array<string,mixed>}>
     */
    private function collectEntities(array $node, int $blockIndex, bool $topLevel = true): array
    {
        if (array_is_list($node)) {
            $out = [];
            foreach ($node as $item) {
                if (is_array($item)) {
                    $out = [...$out, ...$this->collectEntities($item, $blockIndex, $topLevel)];
                }
            }

            return $out;
        }

        $out = [];
        if (is_array($node['@graph'] ?? null)) {
            foreach ($node['@graph'] as $graphItem) {
                if (is_array($graphItem)) {
                    $out = [...$out, ...$this->collectEntities($graphItem, $blockIndex, true)];
                }
            }
        }

        $types = $this->normalizeTypes($node['@type'] ?? null);
        if ($types !== []) {
            $out[] = [
                'block_index' => $blockIndex,
                'top_level' => $topLevel,
                'types' => $types,
                'data' => $node,
            ];
        }

        foreach ($node as $key => $value) {
            if ($key === '@graph' || $key === '@type' || $key === 'mainEntity') {
                continue;
            }
            if (is_array($value)) {
                $out = [...$out, ...$this->collectEntities($value, $blockIndex, false)];
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function normalizeTypes(mixed $rawType): array
    {
        $types = [];
        foreach ((array) $rawType as $item) {
            if (! is_string($item) || trim($item) === '') {
                continue;
            }
            $clean = preg_replace('~^https?://schema\.org/~i', '', trim($item)) ?? trim($item);
            if ($clean !== '') {
                $types[] = $clean;
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $h1Texts
     * @param  list<array<string, mixed>>  $missingFields
     * @param  list<array<string, mixed>>  $factConflicts
     */
    private function checkOrganizationEntity(
        string $type,
        array $data,
        int $blockIndex,
        bool $isTopLevel,
        string $finalUrl,
        string $brandName,
        string $brandUrl,
        string $visibleTitle,
        array $h1Texts,
        string $ogTitle,
        string $ogSiteName,
        string $visibleProse,
        array &$missingFields,
        array &$factConflicts,
    ): void {
        $name = trim((string) ($data['name'] ?? ''));
        $url = trim((string) ($data['url'] ?? ''));

        if ($name === '') {
            $missingFields[] = [
                'issue_kind' => 'missing_field',
                'block_index' => $blockIndex,
                'entity_type' => $type,
                'field' => $type.'.name',
                'message' => sprintf('第 %d 块 %s 缺少 name（品牌/机构名称）。', $blockIndex, $type),
            ];
        } elseif ($isTopLevel) {
            $appearsVisible = $this->textAppearsInSignals($name, [$visibleTitle, ...$h1Texts, $ogTitle, $ogSiteName, $visibleProse]);
            $matchesProjectBrand = $brandName !== '' && $this->namesCompatible($name, $brandName);

            if ($brandName !== '' && ! $matchesProjectBrand && ! $appearsVisible) {
                $factConflicts[] = [
                    'issue_kind' => 'fact_conflict',
                    'block_index' => $blockIndex,
                    'entity_type' => $type,
                    'field' => $type.'.name',
                    'json_ld_value' => $name,
                    'expected_evidence' => sprintf('项目确认品牌「%s」；页面标题「%s」', $brandName, $visibleTitle !== '' ? $visibleTitle : '未声明'),
                    'message' => sprintf(
                        '第 %d 块 %s.name（「%s」）与当前项目确认品牌「%s」及页面可见内容不一致。',
                        $blockIndex,
                        $type,
                        $name,
                        $brandName,
                    ),
                ];
            } elseif ($brandName === '' && ! $appearsVisible && ($visibleTitle !== '' || $visibleProse !== '')) {
                $factConflicts[] = [
                    'issue_kind' => 'fact_conflict',
                    'block_index' => $blockIndex,
                    'entity_type' => $type,
                    'field' => $type.'.name',
                    'json_ld_value' => $name,
                    'expected_evidence' => sprintf('页面可见标题「%s」', $visibleTitle !== '' ? $visibleTitle : ($h1Texts[0] ?? '正文可见文本')),
                    'message' => sprintf(
                        '第 %d 块 %s.name（「%s」）未在页面可见标题、H1 或正文中出现。',
                        $blockIndex,
                        $type,
                        $name,
                    ),
                ];
            }
        }

        if ($url === '' && $isTopLevel) {
            $missingFields[] = [
                'issue_kind' => 'missing_field',
                'block_index' => $blockIndex,
                'entity_type' => $type,
                'field' => $type.'.url',
                'message' => sprintf('第 %d 块 %s 缺少 url（官网首页地址）。', $blockIndex, $type),
            ];
        } elseif ($url !== '' && $isTopLevel) {
            $entityHost = $this->registrableHost($url);
            $finalHost = $this->registrableHost($finalUrl);
            $brandHost = $brandUrl !== '' ? $this->registrableHost($brandUrl) : '';

            if ($entityHost !== '' && $entityHost !== $finalHost && ($brandHost === '' || $entityHost !== $brandHost)) {
                $factConflicts[] = [
                    'issue_kind' => 'fact_conflict',
                    'block_index' => $blockIndex,
                    'entity_type' => $type,
                    'field' => $type.'.url',
                    'json_ld_value' => $url,
                    'expected_evidence' => $brandUrl !== '' ? $brandUrl : $finalUrl,
                    'message' => sprintf(
                        '第 %d 块 %s.url（%s）与当前官网域名（%s）不一致。',
                        $blockIndex,
                        $type,
                        $url,
                        $finalUrl,
                    ),
                ];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $h1Texts
     * @param  list<array<string, mixed>>  $missingFields
     * @param  list<array<string, mixed>>  $factConflicts
     */
    private function checkProductEntity(
        string $type,
        array $data,
        int $blockIndex,
        string $finalUrl,
        ?string $resolvedCanonicalUrl,
        string $brandName,
        string $visibleTitle,
        array $h1Texts,
        string $ogTitle,
        string $ogSiteName,
        string $visibleProse,
        array &$missingFields,
        array &$factConflicts,
    ): void {
        $name = trim((string) ($data['name'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));
        $brandField = $data['brand'] ?? null;
        $productBrandName = is_array($brandField)
            ? trim((string) ($brandField['name'] ?? ''))
            : (is_string($brandField) ? trim($brandField) : '');

        if ($name === '') {
            $missingFields[] = [
                'issue_kind' => 'missing_field',
                'block_index' => $blockIndex,
                'entity_type' => $type,
                'field' => $type.'.name',
                'message' => sprintf('第 %d 块 %s 缺少 name（产品名称）。', $blockIndex, $type),
            ];
        } elseif (! $this->headlineMatchesVisiblePage($name, $visibleTitle, $h1Texts, $ogTitle, $visibleProse)) {
            $factConflicts[] = [
                'issue_kind' => 'fact_conflict',
                'block_index' => $blockIndex,
                'entity_type' => $type,
                'field' => $type.'.name',
                'json_ld_value' => $name,
                'expected_evidence' => $this->visibleTitleEvidence($visibleTitle, $h1Texts),
                'message' => sprintf(
                    '第 %d 块 %s.name（「%s」）与页面可见标题/H1（%s）不一致。',
                    $blockIndex,
                    $type,
                    $name,
                    $this->visibleTitleEvidence($visibleTitle, $h1Texts),
                ),
            ];
        }

        if ($description === '') {
            $missingFields[] = [
                'issue_kind' => 'missing_field',
                'block_index' => $blockIndex,
                'entity_type' => $type,
                'field' => $type.'.description',
                'message' => sprintf('第 %d 块 %s 缺少 description（产品说明）。', $blockIndex, $type),
            ];
        }

        if ($productBrandName === '') {
            $missingFields[] = [
                'issue_kind' => 'missing_field',
                'block_index' => $blockIndex,
                'entity_type' => $type,
                'field' => $type.'.brand',
                'message' => sprintf('第 %d 块 %s 缺少 brand.name（归属品牌）。', $blockIndex, $type),
            ];
        } elseif ($brandName !== '' && ! $this->namesCompatible($productBrandName, $brandName)
            && ! $this->textAppearsInSignals($productBrandName, [$visibleTitle, ...$h1Texts, $ogSiteName, $visibleProse])) {
            $factConflicts[] = [
                'issue_kind' => 'fact_conflict',
                'block_index' => $blockIndex,
                'entity_type' => $type,
                'field' => $type.'.brand.name',
                'json_ld_value' => $productBrandName,
                'expected_evidence' => $brandName,
                'message' => sprintf(
                    '第 %d 块 %s.brand.name（「%s」）与项目确认品牌「%s」冲突。',
                    $blockIndex,
                    $type,
                    $productBrandName,
                    $brandName,
                ),
            ];
        }

        $this->checkPageEntityUrl($type, $data, $blockIndex, $finalUrl, $resolvedCanonicalUrl, $factConflicts);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $h1Texts
     * @param  list<array<string, mixed>>  $missingFields
     * @param  list<array<string, mixed>>  $factConflicts
     */
    private function checkArticleEntity(
        string $type,
        array $data,
        int $blockIndex,
        string $finalUrl,
        ?string $resolvedCanonicalUrl,
        string $brandName,
        string $visibleTitle,
        array $h1Texts,
        string $ogTitle,
        string $ogSiteName,
        string $visibleProse,
        array &$missingFields,
        array &$factConflicts,
    ): void {
        $headline = trim((string) ($data['headline'] ?? ''));

        if ($headline === '') {
            $missingFields[] = [
                'issue_kind' => 'missing_field',
                'block_index' => $blockIndex,
                'entity_type' => $type,
                'field' => $type.'.headline',
                'message' => sprintf('第 %d 块 %s 缺少 headline（文章标题）。', $blockIndex, $type),
            ];
        } elseif (! $this->headlineMatchesVisiblePage($headline, $visibleTitle, $h1Texts, $ogTitle, $visibleProse)) {
            $factConflicts[] = [
                'issue_kind' => 'fact_conflict',
                'block_index' => $blockIndex,
                'entity_type' => $type,
                'field' => $type.'.headline',
                'json_ld_value' => $headline,
                'expected_evidence' => $this->visibleTitleEvidence($visibleTitle, $h1Texts),
                'message' => sprintf(
                    '第 %d 块 %s.headline（「%s」）与页面可见标题/H1（%s）事实冲突。',
                    $blockIndex,
                    $type,
                    $headline,
                    $this->visibleTitleEvidence($visibleTitle, $h1Texts),
                ),
            ];
        }

        if (trim((string) ($data['datePublished'] ?? '')) === '') {
            $missingFields[] = [
                'issue_kind' => 'missing_field',
                'block_index' => $blockIndex,
                'entity_type' => $type,
                'field' => $type.'.datePublished',
                'message' => sprintf('第 %d 块 %s 缺少 datePublished（首次发布日期）。', $blockIndex, $type),
            ];
        }

        if (! $this->hasNamedAgent($data['author'] ?? null)) {
            $missingFields[] = [
                'issue_kind' => 'missing_field',
                'block_index' => $blockIndex,
                'entity_type' => $type,
                'field' => $type.'.author',
                'message' => sprintf('第 %d 块 %s 缺少 author（作者或机构署名）。', $blockIndex, $type),
            ];
        }

        if (! $this->hasNamedAgent($data['publisher'] ?? null)) {
            $missingFields[] = [
                'issue_kind' => 'missing_field',
                'block_index' => $blockIndex,
                'entity_type' => $type,
                'field' => $type.'.publisher',
                'message' => sprintf('第 %d 块 %s 缺少 publisher（发布主体）。', $blockIndex, $type),
            ];
        } else {
            $publisherName = $this->extractAgentName($data['publisher']);
            if ($publisherName !== '' && $brandName !== '' && ! $this->namesCompatible($publisherName, $brandName)
                && ! $this->textAppearsInSignals($publisherName, [$visibleTitle, ...$h1Texts, $ogSiteName, $visibleProse])) {
                $factConflicts[] = [
                    'issue_kind' => 'fact_conflict',
                    'block_index' => $blockIndex,
                    'entity_type' => $type,
                    'field' => $type.'.publisher.name',
                    'json_ld_value' => $publisherName,
                    'expected_evidence' => $brandName,
                    'message' => sprintf(
                        '第 %d 块 %s.publisher.name（「%s」）与项目确认品牌「%s」及页面可见内容冲突。',
                        $blockIndex,
                        $type,
                        $publisherName,
                        $brandName,
                    ),
                ];
            }
        }

        $this->checkPageEntityUrl($type, $data, $blockIndex, $finalUrl, $resolvedCanonicalUrl, $factConflicts);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $h1Texts
     * @param  list<array<string, mixed>>  $missingFields
     * @param  list<array<string, mixed>>  $factConflicts
     */
    private function checkFaqEntity(
        array $data,
        int $blockIndex,
        string $finalUrl,
        ?string $resolvedCanonicalUrl,
        array $h1Texts,
        string $visibleProse,
        array &$missingFields,
        array &$factConflicts,
    ): void {
        $mainEntity = $data['mainEntity'] ?? null;
        $items = is_array($mainEntity)
            ? (array_is_list($mainEntity) ? $mainEntity : [$mainEntity])
            : [];

        if ($items === []) {
            $missingFields[] = [
                'issue_kind' => 'missing_field',
                'block_index' => $blockIndex,
                'entity_type' => 'FAQPage',
                'field' => 'FAQPage.mainEntity',
                'message' => sprintf('第 %d 块 FAQPage 的 mainEntity 为空，缺少 Question 问答条目。', $blockIndex),
            ];
        }

        foreach ($items as $idx => $questionItem) {
            if (! is_array($questionItem)) {
                continue;
            }
            $qIndex = $idx + 1;
            $qName = trim((string) ($questionItem['name'] ?? ''));
            $answer = $questionItem['acceptedAnswer'] ?? null;
            $aText = is_array($answer)
                ? trim((string) ($answer['text'] ?? ''))
                : (is_string($answer) ? trim($answer) : '');

            if ($qName === '') {
                $missingFields[] = [
                    'issue_kind' => 'missing_field',
                    'block_index' => $blockIndex,
                    'entity_type' => 'FAQPage',
                    'field' => sprintf('FAQPage.mainEntity[%d].name', $idx),
                    'message' => sprintf('第 %d 块 FAQPage 第 %d 条问题缺少 Question.name。', $blockIndex, $qIndex),
                ];
            } elseif ($visibleProse !== '' && ! $this->textAppearsInSignals($qName, [...$h1Texts, $visibleProse])) {
                $factConflicts[] = [
                    'issue_kind' => 'fact_conflict',
                    'block_index' => $blockIndex,
                    'entity_type' => 'FAQPage',
                    'field' => sprintf('FAQPage.mainEntity[%d].name', $idx),
                    'json_ld_value' => $qName,
                    'expected_evidence' => '页面可见正文与标题',
                    'message' => sprintf(
                        '第 %d 块 FAQPage 第 %d 条问题（「%s」）未在页面可见正文中出现，不可见问答不符合结构化数据真实性规范。',
                        $blockIndex,
                        $qIndex,
                        $qName,
                    ),
                ];
            }

            if ($aText === '') {
                $missingFields[] = [
                    'issue_kind' => 'missing_field',
                    'block_index' => $blockIndex,
                    'entity_type' => 'FAQPage',
                    'field' => sprintf('FAQPage.mainEntity[%d].acceptedAnswer.text', $idx),
                    'message' => sprintf('第 %d 块 FAQPage 第 %d 条问题缺少 acceptedAnswer.text。', $blockIndex, $qIndex),
                ];
            }
        }

        $this->checkPageEntityUrl('FAQPage', $data, $blockIndex, $finalUrl, $resolvedCanonicalUrl, $factConflicts);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $h1Texts
     * @param  list<array<string, mixed>>  $factConflicts
     */
    private function checkWebPageEntity(
        array $data,
        int $blockIndex,
        string $finalUrl,
        ?string $resolvedCanonicalUrl,
        string $visibleTitle,
        array $h1Texts,
        string $ogTitle,
        string $visibleProse,
        array &$factConflicts,
    ): void {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name !== '' && ! $this->headlineMatchesVisiblePage($name, $visibleTitle, $h1Texts, $ogTitle, $visibleProse)) {
            $factConflicts[] = [
                'issue_kind' => 'fact_conflict',
                'block_index' => $blockIndex,
                'entity_type' => 'WebPage',
                'field' => 'WebPage.name',
                'json_ld_value' => $name,
                'expected_evidence' => $this->visibleTitleEvidence($visibleTitle, $h1Texts),
                'message' => sprintf(
                    '第 %d 块 WebPage.name（「%s」）与页面可见标题/H1（%s）不一致。',
                    $blockIndex,
                    $name,
                    $this->visibleTitleEvidence($visibleTitle, $h1Texts),
                ),
            ];
        }

        $this->checkPageEntityUrl('WebPage', $data, $blockIndex, $finalUrl, $resolvedCanonicalUrl, $factConflicts);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $factConflicts
     */
    private function checkPageEntityUrl(
        string $type,
        array $data,
        int $blockIndex,
        string $finalUrl,
        ?string $resolvedCanonicalUrl,
        array &$factConflicts,
    ): void {
        $declared = trim((string) ($data['url'] ?? ''));
        if ($declared === '' && isset($data['mainEntityOfPage'])) {
            $meop = $data['mainEntityOfPage'];
            if (is_string($meop)) {
                $declared = trim($meop);
            } elseif (is_array($meop)) {
                $declared = trim((string) ($meop['@id'] ?? $meop['url'] ?? ''));
            }
        }

        if ($declared === '') {
            return;
        }

        $normalizedDeclared = $this->normalizeComparableUrl($declared);
        $normalizedFinal = $this->normalizeComparableUrl($finalUrl);
        $normalizedCanonical = $resolvedCanonicalUrl ? $this->normalizeComparableUrl($resolvedCanonicalUrl) : null;

        if ($normalizedDeclared !== '' && $normalizedDeclared !== $normalizedFinal
            && ($normalizedCanonical === null || $normalizedDeclared !== $normalizedCanonical)) {
            $factConflicts[] = [
                'issue_kind' => 'fact_conflict',
                'block_index' => $blockIndex,
                'entity_type' => $type,
                'field' => $type.'.url',
                'json_ld_value' => $declared,
                'expected_evidence' => $resolvedCanonicalUrl ?: $finalUrl,
                'message' => sprintf(
                    '第 %d 块 %s 声明的页面 URL（%s）与当前最终规范 URL（%s）不一致。',
                    $blockIndex,
                    $type,
                    $declared,
                    $resolvedCanonicalUrl ?: $finalUrl,
                ),
            ];
        }
    }

    /**
     * @param  list<string>  $detectedTypes
     * @param  list<array{block_index:int,top_level:bool,types:list<string>,data:array<string,mixed>}>  $entities
     * @param  list<string>  $h1Texts
     * @param  list<string>  $confirmedSameAs
     * @return array{recommended_types:list<string>,json_ld:string,script_html:string,manual_review_notes:list<string>}
     */
    private function buildRepairSnippet(
        string $finalUrl,
        ?string $resolvedCanonicalUrl,
        array $detectedTypes,
        array $entities,
        bool $hasArticleLandmark,
        string $visibleTitle,
        array $h1Texts,
        string $metaDescription,
        string $ogSiteName,
        string $visibleProse,
        string $lang,
        string $brandName,
        string $brandUrl,
        string $productDescription,
        array $confirmedSameAs,
    ): array {
        $origin = $this->originOf($finalUrl);
        $canonicalTarget = $this->isSameHostUrl($resolvedCanonicalUrl, $finalUrl)
            ? (string) $resolvedCanonicalUrl
            : $finalUrl;

        $resolvedOrgName = $brandName !== ''
            ? $brandName
            : ($ogSiteName !== '' ? $ogSiteName : $this->inferSiteNameFromTitle($visibleTitle, $finalUrl));

        $orgUrl = ($brandUrl !== '' && $this->isSameHostUrl($brandUrl, $finalUrl))
            ? $brandUrl
            : $origin.'/';

        $orgId = rtrim($origin, '/').'/#organization';
        $orgNode = [
            '@type' => 'Organization',
            '@id' => $orgId,
            'name' => $resolvedOrgName,
            'url' => $orgUrl,
        ];
        if ($productDescription !== '') {
            $orgNode['description'] = $productDescription;
        }
        if ($confirmedSameAs !== []) {
            $orgNode['sameAs'] = $confirmedSameAs;
        }

        $graph = [$orgNode];
        $recommendedTypes = ['Organization'];
        $manualNotes = [];

        if ($confirmedSameAs === []) {
            $manualNotes[] = '未提供已确认的官方外部主页链接，已安全省略 Organization.sameAs，切勿随意填写未核实链接。';
        }

        $primaryHeading = $h1Texts[0] ?? ($visibleTitle !== '' ? $visibleTitle : $resolvedOrgName);
        $pageDescription = $metaDescription !== ''
            ? $metaDescription
            : ($visibleProse !== '' ? mb_substr($visibleProse, 0, 160) : '');

        $hasProduct = count(array_intersect($detectedTypes, self::PRODUCT_TYPES)) > 0;
        $hasFaq = in_array('FAQPage', $detectedTypes, true);
        $hasArticle = count(array_intersect($detectedTypes, self::ARTICLE_TYPES)) > 0 || $hasArticleLandmark;

        if ($hasProduct) {
            $productNode = [
                '@type' => 'Product',
                'name' => $primaryHeading,
                'url' => $canonicalTarget,
                'brand' => [
                    '@type' => 'Brand',
                    'name' => $resolvedOrgName,
                ],
            ];
            if ($pageDescription !== '') {
                $productNode['description'] = $pageDescription;
            }
            $graph[] = $productNode;
            $recommendedTypes[] = 'Product';
            $manualNotes[] = '如页面展示真实公开售价或型号（sku / offers），可由网站管理员按页面可见事实补充。';
        } elseif ($hasArticle) {
            $existingDate = $this->findFirstValidArticleDate($entities);
            $articleNode = [
                '@type' => 'Article',
                'headline' => mb_substr($primaryHeading, 0, 110),
                'url' => $canonicalTarget,
                'mainEntityOfPage' => [
                    '@type' => 'WebPage',
                    '@id' => $canonicalTarget,
                ],
                'author' => ['@id' => $orgId],
                'publisher' => ['@id' => $orgId],
            ];
            if ($pageDescription !== '') {
                $articleNode['description'] = $pageDescription;
            }
            if ($lang !== '') {
                $articleNode['inLanguage'] = $lang;
            }
            if ($existingDate !== null) {
                $articleNode['datePublished'] = $existingDate;
            } else {
                $manualNotes[] = '原页面未检出明确的 ISO 发布时间，部署 Article JSON-LD 前建议由管理员补充真实 datePublished。';
            }
            $graph[] = $articleNode;
            $recommendedTypes[] = 'Article';
        } else {
            $webPageNode = [
                '@type' => 'WebPage',
                '@id' => $canonicalTarget,
                'name' => $primaryHeading,
                'url' => $canonicalTarget,
                'isPartOf' => ['@id' => $orgId],
            ];
            if ($pageDescription !== '') {
                $webPageNode['description'] = $pageDescription;
            }
            if ($lang !== '') {
                $webPageNode['inLanguage'] = $lang;
            }
            $graph[] = $webPageNode;
            $recommendedTypes[] = 'WebPage';
        }

        if ($hasFaq) {
            $verifiedQuestions = $this->extractVisibleFaqQuestions($entities, $h1Texts, $visibleProse);
            if ($verifiedQuestions !== []) {
                $graph[] = [
                    '@type' => 'FAQPage',
                    'url' => $canonicalTarget,
                    'mainEntity' => $verifiedQuestions,
                ];
                $recommendedTypes[] = 'FAQPage';
            } else {
                $manualNotes[] = '原页面声明了 FAQPage，但未检出与可见正文一致的问答条目，已在修复片段中剔除不可见问答。';
            }
        }

        $payload = [
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ];

        $jsonLd = (string) json_encode(
            $payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        return [
            'recommended_types' => array_values(array_unique($recommendedTypes)),
            'json_ld' => $jsonLd,
            'script_html' => "<script type=\"application/ld+json\">\n".$jsonLd."\n</script>",
            'manual_review_notes' => $manualNotes,
        ];
    }

    /**
     * @param  list<array{block_index:int,top_level:bool,types:list<string>,data:array<string,mixed>}>  $entities
     */
    private function findFirstValidArticleDate(array $entities): ?string
    {
        foreach ($entities as $entity) {
            if (array_intersect($entity['types'], self::ARTICLE_TYPES) === []) {
                continue;
            }
            $date = trim((string) ($entity['data']['datePublished'] ?? ''));
            if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}/', $date) === 1) {
                return $date;
            }
        }

        return null;
    }

    /**
     * @param  list<array{block_index:int,top_level:bool,types:list<string>,data:array<string,mixed>}>  $entities
     * @param  list<string>  $h1Texts
     * @return list<array<string, mixed>>
     */
    private function extractVisibleFaqQuestions(array $entities, array $h1Texts, string $visibleProse): array
    {
        $questions = [];
        foreach ($entities as $entity) {
            if (! in_array('FAQPage', $entity['types'], true)) {
                continue;
            }
            $mainEntity = $entity['data']['mainEntity'] ?? null;
            $items = is_array($mainEntity)
                ? (array_is_list($mainEntity) ? $mainEntity : [$mainEntity])
                : [];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $qName = trim((string) ($item['name'] ?? ''));
                $answer = $item['acceptedAnswer'] ?? null;
                $aText = is_array($answer) ? trim((string) ($answer['text'] ?? '')) : '';
                if ($qName === '' || $aText === '') {
                    continue;
                }
                if ($visibleProse === '' || $this->textAppearsInSignals($qName, [...$h1Texts, $visibleProse])) {
                    $questions[] = [
                        '@type' => 'Question',
                        'name' => $qName,
                        'acceptedAnswer' => [
                            '@type' => 'Answer',
                            'text' => $aText,
                        ],
                    ];
                }
            }
        }

        return $questions;
    }

    /**
     * @param  list<string>  $h1Texts
     */
    private function headlineMatchesVisiblePage(
        string $candidate,
        string $visibleTitle,
        array $h1Texts,
        string $ogTitle,
        string $visibleProse,
    ): bool {
        if ($visibleTitle === '' && $h1Texts === [] && $ogTitle === '' && $visibleProse === '') {
            return true;
        }

        $normCandidate = $this->normalizeText($candidate);
        if ($normCandidate === '') {
            return true;
        }

        foreach ([$visibleTitle, ...$h1Texts, $ogTitle] as $signal) {
            $normSignal = $this->normalizeText($signal);
            if ($normSignal === '') {
                continue;
            }
            if (str_contains($normSignal, $normCandidate) || str_contains($normCandidate, $normSignal)) {
                return true;
            }
            foreach (preg_split('/\s*(?:\||—|–|-|·|_|:|：)\s*/u', $signal) ?: [] as $segment) {
                $normSeg = $this->normalizeText($segment);
                if (mb_strlen($normSeg) >= 3 && (str_contains($normCandidate, $normSeg) || str_contains($normSeg, $normCandidate))) {
                    return true;
                }
            }
        }

        if ($visibleProse !== '') {
            $normProse = $this->normalizeText($visibleProse);
            if ($normProse !== '' && str_contains($normProse, $normCandidate)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $signals */
    private function textAppearsInSignals(string $needle, array $signals): bool
    {
        $normNeedle = $this->normalizeText($needle);
        if ($normNeedle === '') {
            return false;
        }

        foreach ($signals as $signal) {
            $normSignal = $this->normalizeText($signal);
            if ($normSignal !== '' && str_contains($normSignal, $normNeedle)) {
                return true;
            }
        }

        return false;
    }

    private function namesCompatible(string $a, string $b): bool
    {
        $na = $this->normalizeText($a);
        $nb = $this->normalizeText($b);
        if ($na === '' || $nb === '') {
            return false;
        }

        return $na === $nb || str_contains($na, $nb) || str_contains($nb, $na);
    }

    private function normalizeText(string $value): string
    {
        $lower = mb_strtolower(trim($value), 'UTF-8');

        return preg_replace('/[\s\p{P}\p{S}]+/u', '', $lower) ?? $lower;
    }

    private function hasNamedAgent(mixed $agent): bool
    {
        return $this->extractAgentName($agent) !== '';
    }

    private function extractAgentName(mixed $agent): string
    {
        if (is_string($agent)) {
            return trim($agent);
        }
        if (! is_array($agent)) {
            return '';
        }
        if (array_is_list($agent)) {
            foreach ($agent as $item) {
                $name = $this->extractAgentName($item);
                if ($name !== '') {
                    return $name;
                }
            }

            return '';
        }

        return trim((string) ($agent['name'] ?? $agent['@id'] ?? ''));
    }

    /** @param list<string> $h1Texts */
    private function visibleTitleEvidence(string $visibleTitle, array $h1Texts): string
    {
        $parts = [];
        if ($visibleTitle !== '') {
            $parts[] = '<title>: '.$visibleTitle;
        }
        if (isset($h1Texts[0]) && $h1Texts[0] !== '') {
            $parts[] = '<h1>: '.$h1Texts[0];
        }

        return $parts !== [] ? implode('；', $parts) : '页面无标题';
    }

    private function inferSiteNameFromTitle(string $visibleTitle, string $finalUrl): string
    {
        if ($visibleTitle !== '') {
            $segments = preg_split('/\s*(?:\||—|–|-|·)\s*/u', $visibleTitle) ?: [];
            $tail = trim((string) end($segments));
            if ($tail !== '' && mb_strlen($tail) <= 40) {
                return $tail;
            }

            return mb_substr($visibleTitle, 0, 60);
        }

        return (string) (parse_url($finalUrl, PHP_URL_HOST) ?: '官方网站');
    }

    private function originOf(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? ':'.(int) $parts['port'] : '';

        return $scheme.'://'.$host.$port;
    }

    private function registrableHost(string $url): string
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));

        return preg_replace('/^www\./', '', $host) ?? $host;
    }

    private function isSameHostUrl(?string $candidate, string $reference): bool
    {
        if ($candidate === null || trim($candidate) === '') {
            return false;
        }
        $scheme = strtolower((string) (parse_url($candidate, PHP_URL_SCHEME) ?: ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        return $this->registrableHost($candidate) !== ''
            && $this->registrableHost($candidate) === $this->registrableHost($reference);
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

    /**
     * @param  array<mixed>  $urls
     * @return list<string>
     */
    private function sanitizePublicUrls(array $urls): array
    {
        $clean = [];
        foreach ($urls as $raw) {
            if (! is_string($raw)) {
                continue;
            }
            $url = trim($raw);
            if ($url === '' || strlen($url) > 1000) {
                continue;
            }
            $parts = parse_url($url);
            if (! is_array($parts)) {
                continue;
            }
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = strtolower((string) ($parts['host'] ?? ''));
            if (! in_array($scheme, ['http', 'https'], true) || $host === '' || ! str_contains($host, '.')) {
                continue;
            }
            if (filter_var($host, FILTER_VALIDATE_IP) !== false
                && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                continue;
            }
            if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
                continue;
            }
            $clean[] = $url;
        }

        return array_values(array_unique($clean));
    }
}
