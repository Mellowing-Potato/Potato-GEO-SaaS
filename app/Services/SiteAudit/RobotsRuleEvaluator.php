<?php

namespace App\Services\SiteAudit;

/**
 * GEO-04 模块 ②：符合 RFC 9309 最长路径匹配优先规则的 robots.txt 精确诊断器。
 *
 * 严格区分两类目的独立的机器人：
 * - 搜索检索爬虫（Search Crawlers）：Googlebot、OAI-SearchBot、PerplexityBot、Bytespider；
 * - 模型训练爬虫（Training Crawlers）：GPTBot、Google-Extended、ClaudeBot。
 *
 * 红线：绝不建议用户为提升搜索可见性而无差别放行训练爬虫。
 */
final class RobotsRuleEvaluator
{
    /**
     * @var array<string, string>
     */
    public const SEARCH_BOTS = [
        'Googlebot' => 'Google 搜索与 Search AI 功能索引（沿用常规搜索与摘要规则）',
        'OAI-SearchBot' => 'OpenAI 搜索检索与来源链接展示（与 GPTBot 训练控制独立）',
        'PerplexityBot' => 'Perplexity 搜索结果索引与引用抓取',
        'Bytespider' => '字节跳动 / 豆包生态网页检索抓取',
    ];

    /**
     * @var array<string, string>
     */
    public const TRAINING_BOTS = [
        'GPTBot' => 'OpenAI 生成式模型训练语料采集（屏蔽不影响 OAI-SearchBot 搜索可见性）',
        'Google-Extended' => 'Google Gemini 模型训练与扩展语料控制（屏蔽不影响 Googlebot 搜索收录）',
        'ClaudeBot' => 'Anthropic 模型训练语料采集',
    ];

    public const SEPARATION_NOTICE = '搜索检索爬虫（如 Googlebot、OAI-SearchBot、PerplexityBot、Bytespider）与模型训练爬虫（如 GPTBot、Google-Extended、ClaudeBot）控制目的相互独立：前者决定公开页面能否进入搜索结果与回答引用，后者仅控制页面内容是否用于训练基础模型。切勿为了提升搜索可见性而无差别放行训练爬虫；品牌可根据自身内容版权策略独立保留对训练爬虫的限制。';

    /**
     * @param  array{exists:bool,url:string,status:?int,body?:?string,reason?:?string,fetched_at?:?string}  $robotsFetch
     * @return array<string, mixed>
     */
    public function evaluate(array $robotsFetch, string $targetUrl): array
    {
        $targetPath = self::extractTargetPathAndQuery($targetUrl);
        $exists = (bool) ($robotsFetch['exists'] ?? false);
        $body = $exists ? (string) ($robotsFetch['body'] ?? '') : '';

        $parsed = $exists ? $this->parseDocument($body) : ['groups' => [], 'sitemaps' => []];
        $groups = $parsed['groups'];

        $wildcard = $this->evaluateBot('*', 'wildcard', '通用爬虫（本工具只读抓取遵循此组）', $groups, $targetPath, $exists);

        $searchEvaluations = [];
        foreach (self::SEARCH_BOTS as $bot => $purpose) {
            $searchEvaluations[] = $this->evaluateBot($bot, 'search', $purpose, $groups, $targetPath, $exists);
        }

        $trainingEvaluations = [];
        foreach (self::TRAINING_BOTS as $bot => $purpose) {
            $trainingEvaluations[] = $this->evaluateBot($bot, 'training', $purpose, $groups, $targetPath, $exists);
        }

        $blockedSearchBots = array_values(array_map(
            static fn (array $row): string => $row['bot'],
            array_filter($searchEvaluations, static fn (array $row): bool => $row['allowed'] === false),
        ));
        $restrictedTrainingBots = array_values(array_map(
            static fn (array $row): string => $row['bot'],
            array_filter($trainingEvaluations, static fn (array $row): bool => $row['allowed'] === false),
        ));

        $searchStatus = match (true) {
            $blockedSearchBots === [] => 'all_allowed',
            count($blockedSearchBots) === count($searchEvaluations) => 'all_blocked',
            default => 'partially_blocked',
        };

        $trainingStatus = match (true) {
            $restrictedTrainingBots === [] => 'all_allowed',
            count($restrictedTrainingBots) === count($trainingEvaluations) => 'all_restricted',
            default => 'partially_restricted',
        };

        return [
            'robots_txt' => [
                'exists' => $exists,
                'url' => (string) ($robotsFetch['url'] ?? ''),
                'status' => $robotsFetch['status'] ?? null,
                'reason' => $robotsFetch['reason'] ?? null,
                'fetched_at' => $robotsFetch['fetched_at'] ?? null,
                'declared_sitemaps' => $parsed['sitemaps'],
            ],
            'target_path' => $targetPath,
            'wildcard_agent' => $wildcard,
            'search_bots' => $searchEvaluations,
            'training_bots' => $trainingEvaluations,
            'search_status' => $searchStatus,
            'training_status' => $trainingStatus,
            'blocked_search_bots' => $blockedSearchBots,
            'restricted_training_bots' => $restrictedTrainingBots,
            'separation_notice' => self::SEPARATION_NOTICE,
            'guidance' => $this->buildGuidance($exists, $blockedSearchBots, $restrictedTrainingBots),
        ];
    }

    /**
     * 提取目标路径与查询参数（保留原始 UTF-8 / 百分号编码字节，避免 PHP parse_url 改写汉字续字节）。
     */
    public static function extractTargetPathAndQuery(string $url): string
    {
        if (preg_match('~^[A-Za-z][A-Za-z0-9+.-]*://[^/?#]*(.*)$~', trim($url), $match) === 1) {
            $rest = (string) $match[1];
            $hashPos = strpos($rest, '#');
            if ($hashPos !== false) {
                $rest = substr($rest, 0, $hashPos);
            }
            if ($rest === '') {
                return '/';
            }

            return str_starts_with($rest, '/') ? $rest : '/'.$rest;
        }

        return '/';
    }

    /**
     * @return array{
     *     groups: list<array{
     *         agents: list<string>,
     *         agent_lines: list<array{line_number:int,raw_line:string,agent:string}>,
     *         rules: list<array{directive:string,pattern:string,octet_length:int,line_number:int,raw_line:string}>
     *     }>,
     *     sitemaps: list<string>
     * }
     */
    public function parseDocument(string $body): array
    {
        $groups = [];
        $sitemaps = [];
        $currentGroup = null;
        $groupHasRules = false;

        $lines = preg_split('/\r\n|\r|\n/', $body) ?: [];
        foreach ($lines as $idx => $rawLine) {
            $lineNumber = $idx + 1;
            $rawTrimmed = trim($rawLine);
            $withoutComment = trim(preg_replace('/#.*$/', '', $rawLine) ?? '');
            if ($withoutComment === '' || ! str_contains($withoutComment, ':')) {
                continue;
            }

            [$rawField, $rawValue] = explode(':', $withoutComment, 2);
            $field = strtolower(trim($rawField));
            $value = trim($rawValue);

            if ($field === 'sitemap') {
                if ($value !== '') {
                    $sitemaps[] = $value;
                }

                continue;
            }

            if ($field === 'user-agent') {
                if ($value === '') {
                    continue;
                }
                if ($currentGroup === null || $groupHasRules) {
                    if ($currentGroup !== null) {
                        $groups[] = $currentGroup;
                    }
                    $currentGroup = [
                        'agents' => [],
                        'agent_lines' => [],
                        'rules' => [],
                    ];
                    $groupHasRules = false;
                }

                $normalizedToken = strtolower(trim(explode('/', $value, 2)[0]));
                $currentGroup['agents'][] = $normalizedToken;
                $currentGroup['agent_lines'][] = [
                    'line_number' => $lineNumber,
                    'raw_line' => $rawTrimmed,
                    'agent' => $value,
                ];

                continue;
            }

            if ($currentGroup === null) {
                continue;
            }

            if (in_array($field, ['allow', 'disallow'], true)) {
                $groupHasRules = true;
                $currentGroup['rules'][] = [
                    'directive' => $field,
                    'pattern' => $value,
                    'octet_length' => strlen($value),
                    'line_number' => $lineNumber,
                    'raw_line' => $rawTrimmed,
                ];
            } elseif (in_array($field, ['crawl-delay', 'clean-param'], true)) {
                $groupHasRules = true;
            }
        }

        if ($currentGroup !== null) {
            $groups[] = $currentGroup;
        }

        return [
            'groups' => $groups,
            'sitemaps' => array_values(array_unique($sitemaps)),
        ];
    }

    /**
     * @param  list<array{
     *     agents: list<string>,
     *     agent_lines: list<array{line_number:int,raw_line:string,agent:string}>,
     *     rules: list<array{directive:string,pattern:string,octet_length:int,line_number:int,raw_line:string}>
     * }>  $groups
     * @return array<string, mixed>
     */
    private function evaluateBot(
        string $bot,
        string $category,
        string $purposeLabel,
        array $groups,
        string $targetPath,
        bool $robotsExists,
    ): array {
        if (! $robotsExists) {
            return [
                'bot' => $bot,
                'category' => $category,
                'purpose_label' => $purposeLabel,
                'allowed' => true,
                'group_source' => 'no_robots_txt',
                'matched_agent' => null,
                'matched_directive' => 'none',
                'matched_pattern' => null,
                'matched_pattern_length' => 0,
                'line_number' => null,
                'raw_rule_line' => null,
                'summary' => '站点未提供 robots.txt（默认允许抓取）',
            ];
        }

        $needle = strtolower($bot);
        $specificGroups = [];
        $wildcardGroups = [];

        foreach ($groups as $group) {
            if ($needle !== '*' && in_array($needle, $group['agents'], true)) {
                $specificGroups[] = $group;
            }
            if (in_array('*', $group['agents'], true)) {
                $wildcardGroups[] = $group;
            }
        }

        if ($needle !== '*' && $specificGroups !== []) {
            $applicableGroups = $specificGroups;
            $groupSource = 'specific_agent';
            $matchedAgent = $bot;
        } elseif ($wildcardGroups !== []) {
            $applicableGroups = $wildcardGroups;
            $groupSource = 'wildcard';
            $matchedAgent = '*';
        } else {
            return [
                'bot' => $bot,
                'category' => $category,
                'purpose_label' => $purposeLabel,
                'allowed' => true,
                'group_source' => 'no_matching_group',
                'matched_agent' => null,
                'matched_directive' => 'none',
                'matched_pattern' => null,
                'matched_pattern_length' => 0,
                'line_number' => null,
                'raw_rule_line' => null,
                'summary' => 'robots.txt 未声明该机器人或通配组规则（默认允许抓取）',
            ];
        }

        $bestAllow = null;
        $bestDisallow = null;
        $explicitEmptyDisallow = null;

        foreach ($applicableGroups as $group) {
            foreach ($group['rules'] as $rule) {
                if ($rule['pattern'] === '') {
                    if ($rule['directive'] === 'disallow' && $explicitEmptyDisallow === null) {
                        $explicitEmptyDisallow = $rule;
                    }

                    continue;
                }

                if (! $this->patternMatches($rule['pattern'], $targetPath)) {
                    continue;
                }

                if ($rule['directive'] === 'allow') {
                    if ($bestAllow === null || $rule['octet_length'] > $bestAllow['octet_length']) {
                        $bestAllow = $rule;
                    }
                } elseif ($rule['directive'] === 'disallow') {
                    if ($bestDisallow === null || $rule['octet_length'] > $bestDisallow['octet_length']) {
                        $bestDisallow = $rule;
                    }
                }
            }
        }

        if ($bestAllow === null && $bestDisallow === null) {
            $evidenceRule = $explicitEmptyDisallow;

            return [
                'bot' => $bot,
                'category' => $category,
                'purpose_label' => $purposeLabel,
                'allowed' => true,
                'group_source' => $groupSource,
                'matched_agent' => $matchedAgent,
                'matched_directive' => 'none',
                'matched_pattern' => $evidenceRule ? '' : null,
                'matched_pattern_length' => 0,
                'line_number' => $evidenceRule['line_number'] ?? null,
                'raw_rule_line' => $evidenceRule['raw_line'] ?? null,
                'summary' => $evidenceRule !== null
                    ? sprintf('命中 User-agent: %s 的空 Disallow 规则（第 %d 行），允许访问目标路径', $matchedAgent, $evidenceRule['line_number'])
                    : sprintf('命中 User-agent: %s 规则组，但无规则拦截 %s（允许访问）', $matchedAgent, $targetPath),
            ];
        }

        // RFC 9309 §2.2.2：最长路径（字节长度）优先；长度相等时 Allow 优先于 Disallow。
        $allowLength = $bestAllow['octet_length'] ?? -1;
        $disallowLength = $bestDisallow['octet_length'] ?? -1;
        $allowed = $allowLength >= $disallowLength;
        $winning = $allowed ? $bestAllow : $bestDisallow;

        return [
            'bot' => $bot,
            'category' => $category,
            'purpose_label' => $purposeLabel,
            'allowed' => $allowed,
            'group_source' => $groupSource,
            'matched_agent' => $matchedAgent,
            'matched_directive' => $winning['directive'],
            'matched_pattern' => $winning['pattern'],
            'matched_pattern_length' => $winning['octet_length'],
            'line_number' => $winning['line_number'],
            'raw_rule_line' => $winning['raw_line'],
            'summary' => sprintf(
                '%s（User-agent: %s，第 %d 行 `%s`，匹配长度 %d 字节）',
                $allowed ? '允许抓取' : '禁止抓取',
                $matchedAgent,
                $winning['line_number'],
                $winning['raw_line'],
                $winning['octet_length'],
            ),
        ];
    }

    private function patternMatches(string $pattern, string $targetPath): bool
    {
        $anchoredEnd = str_ends_with($pattern, '$');
        $core = $anchoredEnd ? substr($pattern, 0, -1) : $pattern;
        $quoted = str_replace('\*', '.*', preg_quote($core, '#'));
        $regex = '#^'.$quoted.($anchoredEnd ? '$' : '').'#';

        return preg_match($regex, $targetPath) === 1;
    }

    /**
     * @param  list<string>  $blockedSearchBots
     * @param  list<string>  $restrictedTrainingBots
     */
    private function buildGuidance(bool $exists, array $blockedSearchBots, array $restrictedTrainingBots): string
    {
        if (! $exists) {
            return '当前源站未返回有效的 /robots.txt（默认对搜索检索爬虫与训练爬虫均放行）。若企业希望允许搜索引用但限制模型训练语料采集，可由网站管理员按需单独配置训练爬虫规则，无需屏蔽搜索检索爬虫。';
        }

        if ($blockedSearchBots === [] && $restrictedTrainingBots === []) {
            return '当前目标路径对全部已检测的搜索检索爬虫均允许访问。训练爬虫同样处于放行状态；如品牌有语料版权管理诉求，可独立评估 GPTBot、Google-Extended、ClaudeBot 策略，不影响搜索检索可见性。';
        }

        if ($blockedSearchBots === [] && $restrictedTrainingBots !== []) {
            return sprintf(
                '搜索检索爬虫（Googlebot、OAI-SearchBot、PerplexityBot、Bytespider）对当前路径全部放行；训练爬虫（%s）已受限。两类爬虫目的独立，当前配置不影响 AI 搜索检索与来源引用，无需为提升搜索可见性而放行训练爬虫。',
                implode('、', $restrictedTrainingBots),
            );
        }

        return sprintf(
            '检测到搜索检索爬虫（%s）在当前路径被 robots.txt 拦截，可能导致对应搜索引擎或联网检索工具无法抓取该公开页。请网站管理员核查是否为测试环境遗留的拦截规则；修复时仅需针对期望放行的搜索检索爬虫调整路径规则，无需为此无差别放行 GPTBot、Google-Extended、ClaudeBot 等模型训练爬虫。',
            implode('、', $blockedSearchBots),
        );
    }
}
