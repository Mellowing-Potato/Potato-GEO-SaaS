<?php

namespace App\Services\Geo\AiVisibility;

use App\Models\Project;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * GEO-02：项目级品牌与竞品实体、别名及官方确认域名管理服务。
 *
 * 原则：
 *  - 全部别名与官方域名须经人工确认后形成稳定版本号（entity_config_version），绝不自动盲猜；
 *  - 未确认新配置前，兼容读取 Project.brand_name、settings.brand_aliases 与 settings.competitors；
 *  - 对短词（中文 ≤2 字、纯英文数字 ≤3 字符）或纯数字词自动生成歧义待核查提示；
 *  - 严禁本品牌与竞品之间、或不同竞品之间复用同一名称/别名或重叠官方域名，防止 SOV 重复计票。
 */
final class AiVisibilityEntityConfigService
{
    public const MAX_BRAND_ALIASES = 20;

    public const MAX_BRAND_DOMAINS = 20;

    public const MAX_COMPETITORS = 10;

    public const MAX_COMPETITOR_ALIASES = 20;

    public const MAX_COMPETITOR_DOMAINS = 10;

    /**
     * 读取项目当前生效的品牌/竞品实体配置（含旧字段兼容回退）。
     *
     * @return array<string, mixed>
     */
    public function resolve(Project $project): array
    {
        $this->assertTenantOwnership($project);

        $settings = is_array($project->settings) ? $project->settings : [];
        $saved = $settings['visibility_entity_config'] ?? null;

        if (is_array($saved) && ($saved['confirmed'] ?? false) === true) {
            $brandName = trim((string) ($saved['brand_name'] ?? $project->brand_name ?? ''));
            $brandAliases = $this->cleanStringList($saved['brand_aliases'] ?? [], self::MAX_BRAND_ALIASES, [$brandName]);
            $brandDomains = $this->cleanStoredDomainList($saved['brand_domains'] ?? [], self::MAX_BRAND_DOMAINS);
            $competitors = $this->normalizeStoredCompetitors($saved['competitors'] ?? [], $brandName, $brandAliases, $brandDomains);
            $versionNumber = max(1, (int) ($saved['version_number'] ?? 1));
            $hash = $this->computeContentHash($brandName, $brandAliases, $brandDomains, $competitors);
            $entityConfigVersion = is_string($saved['entity_config_version'] ?? null) && trim($saved['entity_config_version']) !== ''
                ? trim($saved['entity_config_version'])
                : 'ecfg_v'.$versionNumber.'_'.substr($hash, 0, 12);

            return $this->formatResolvedPayload(
                project: $project,
                confirmed: true,
                versionNumber: $versionNumber,
                entityConfigVersion: $entityConfigVersion,
                contentHash: $hash,
                brandName: $brandName,
                brandAliases: $brandAliases,
                brandDomains: $brandDomains,
                competitors: $competitors,
                updatedAt: is_string($saved['updated_at'] ?? null) ? $saved['updated_at'] : null,
                updatedBy: isset($saved['updated_by']) ? (int) $saved['updated_by'] : null,
            );
        }

        // 兼容读取既有 Project.brand_name / settings.brand_aliases / settings.brand_domains / settings.competitors。
        $brandName = trim((string) ($project->brand_name ?? ''));
        $brandAliases = $this->cleanStringList($settings['brand_aliases'] ?? [], self::MAX_BRAND_ALIASES, [$brandName]);
        $brandDomains = $this->cleanStoredDomainList($settings['brand_domains'] ?? [], self::MAX_BRAND_DOMAINS);
        $competitors = $this->normalizeLegacyCompetitors($settings['competitors'] ?? [], $brandName, $brandAliases, $brandDomains);
        $hash = $this->computeContentHash($brandName, $brandAliases, $brandDomains, $competitors);

        return $this->formatResolvedPayload(
            project: $project,
            confirmed: false,
            versionNumber: 0,
            entityConfigVersion: 'ecfg_legacy_'.substr($hash, 0, 12),
            contentHash: $hash,
            brandName: $brandName,
            brandAliases: $brandAliases,
            brandDomains: $brandDomains,
            competitors: $competitors,
            updatedAt: null,
            updatedBy: null,
        );
    }

    /**
     * 人工确认并保存项目实体配置；内容变化时自动递增 entity_config_version。
     *
     * @param  array<string, mixed>  $data
     * @return array{config: array<string, mixed>, version_created: bool}
     */
    public function save(Project $project, int $userId, array $data): array
    {
        $this->assertTenantOwnership($project);

        $brandName = trim((string) ($data['brand_name'] ?? ''));
        if ($brandName === '') {
            throw ValidationException::withMessages([
                'brand_name' => '本品牌名称不能为空。',
            ]);
        }
        if (mb_strlen($brandName) > 120) {
            throw ValidationException::withMessages([
                'brand_name' => '本品牌名称不能超过 120 个字符。',
            ]);
        }

        $brandAliases = $this->validateStringList(
            rawList: $data['brand_aliases'] ?? [],
            fieldPrefix: 'brand_aliases',
            maxItems: self::MAX_BRAND_ALIASES,
            maxLength: 120,
            skipFolded: [mb_strtolower($brandName, 'UTF-8') => true],
        );

        $brandDomains = $this->validateDomainList(
            rawList: $data['brand_domains'] ?? [],
            fieldPrefix: 'brand_domains',
            maxItems: self::MAX_BRAND_DOMAINS,
        );

        $competitors = $this->validateCompetitors(
            rawCompetitors: $data['competitors'] ?? [],
            brandName: $brandName,
            brandAliases: $brandAliases,
            brandDomains: $brandDomains,
        );

        $contentHash = $this->computeContentHash($brandName, $brandAliases, $brandDomains, $competitors);

        return DB::transaction(function () use (
            $project,
            $userId,
            $brandName,
            $brandAliases,
            $brandDomains,
            $competitors,
            $contentHash,
        ): array {
            $locked = Project::query()
                ->whereKey($project->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertTenantOwnership($locked);

            $settings = is_array($locked->settings) ? $locked->settings : [];
            $previous = is_array($settings['visibility_entity_config'] ?? null)
                ? $settings['visibility_entity_config']
                : null;

            $previousConfirmed = ($previous['confirmed'] ?? false) === true;
            $previousHash = is_string($previous['content_hash'] ?? null) ? $previous['content_hash'] : null;
            $previousVersion = max(0, (int) ($previous['version_number'] ?? 0));

            if ($previousConfirmed && $previousHash === $contentHash && $previousVersion >= 1) {
                $versionNumber = $previousVersion;
                $entityConfigVersion = is_string($previous['entity_config_version'] ?? null) && trim($previous['entity_config_version']) !== ''
                    ? trim($previous['entity_config_version'])
                    : 'ecfg_v'.$versionNumber.'_'.substr($contentHash, 0, 12);
                $versionCreated = false;
                $updatedAt = is_string($previous['updated_at'] ?? null) ? $previous['updated_at'] : now()->toIso8601String();
            } else {
                $versionNumber = $previousVersion + 1;
                $entityConfigVersion = 'ecfg_v'.$versionNumber.'_'.substr($contentHash, 0, 12);
                $versionCreated = true;
                $updatedAt = now()->toIso8601String();
            }

            $settings['brand_aliases'] = $brandAliases;
            $settings['brand_domains'] = $brandDomains;
            $settings['competitors'] = array_map(
                static fn (array $comp): string => $comp['name'],
                $competitors,
            );
            $settings['visibility_entity_config'] = [
                'confirmed' => true,
                'version_number' => $versionNumber,
                'entity_config_version' => $entityConfigVersion,
                'content_hash' => $contentHash,
                'brand_name' => $brandName,
                'brand_aliases' => $brandAliases,
                'brand_domains' => $brandDomains,
                'competitors' => $competitors,
                'updated_at' => $updatedAt,
                'updated_by' => $userId,
            ];

            $locked->update([
                'brand_name' => $brandName,
                'settings' => $settings,
            ]);

            return [
                'config' => $this->resolve($locked->fresh()),
                'version_created' => $versionCreated,
            ];
        });
    }

    /**
     * 判断单个实体词是否属于短词或易歧义名称，返回待核查说明；无歧义时返回 null。
     */
    public function ambiguityReason(string $term): ?string
    {
        $trimmed = trim($term);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\d+$/', $trimmed) === 1) {
            return '纯数字极易与编号或年份重名，命中回答需人工核查';
        }

        if (preg_match('/^[\x20-\x7E]+$/', $trimmed) === 1) {
            $compact = preg_replace('/\s+/', '', $trimmed) ?? $trimmed;
            if (strlen($compact) <= 3) {
                return '短英文/缩写（≤3 字符）易与通用行业缩写重名，命中回答需人工核查';
            }

            return null;
        }

        if (mb_strlen($trimmed, 'UTF-8') <= 2) {
            return '短词（≤2 字）可能与日常通用词重名，命中回答需人工核查';
        }

        return null;
    }

    /**
     * 归一化并校验单个官方域名（支持 example.com 或无路径的 https://example.com/）。
     */
    public function normalizeDomainInput(string $raw, string $errorField): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw ValidationException::withMessages([
                $errorField => '域名不能为空。',
            ]);
        }

        $candidate = $trimmed;
        if (str_contains($trimmed, '://')) {
            $parts = parse_url($trimmed);
            if (! is_array($parts) || ! isset($parts['host'])) {
                throw ValidationException::withMessages([
                    $errorField => '无法解析域名：'.$trimmed,
                ]);
            }
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            if (! in_array($scheme, ['http', 'https'], true)) {
                throw ValidationException::withMessages([
                    $errorField => '官方域名仅支持域名或 http/https 根地址。',
                ]);
            }
            $path = (string) ($parts['path'] ?? '');
            if (($path !== '' && $path !== '/') || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user'])) {
                throw ValidationException::withMessages([
                    $errorField => '官方域名请填写独立域名或子域名（如 example.com 或 docs.example.com），不支持带路径或参数的页面链接。',
                ]);
            }
            $candidate = (string) $parts['host'];
        } else {
            // 剥除末尾单斜杠，但拒绝含路径、端口、查询串或空白的字符串。
            $candidate = rtrim($candidate, '/');
            if (preg_match('/[\/:?#@\s]/u', $candidate) === 1) {
                throw ValidationException::withMessages([
                    $errorField => '官方域名格式无效（请填写如 example.com，勿包含路径、端口或参数）。',
                ]);
            }
        }

        $host = strtolower(trim($candidate, '.'));
        if ($host === '' || strlen($host) > 253) {
            throw ValidationException::withMessages([
                $errorField => '官方域名长度无效。',
            ]);
        }

        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7E]/', $host) === 1) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                $host = strtolower($ascii);
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false || $host === 'localhost') {
            throw ValidationException::withMessages([
                $errorField => '官方域名必须为公开注册域名，不支持 IP 地址或 localhost。',
            ]);
        }

        if (preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/', $host) !== 1) {
            throw ValidationException::withMessages([
                $errorField => '官方域名格式无效（示例：example.com 或 docs.example.com）。',
            ]);
        }

        return $host;
    }

    /**
     * 判断来源 URL 的精确 host 是否归属某组已确认官方域名（精确相等或子域名匹配）。
     *
     * @param  list<string>  $confirmedDomains
     */
    public function hostMatchesDomains(string $host, array $confirmedDomains): bool
    {
        $cleanHost = strtolower(trim($host, '.'));
        if ($cleanHost === '') {
            return false;
        }

        foreach ($confirmedDomains as $domain) {
            $cleanDomain = strtolower(trim($domain, '.'));
            if ($cleanDomain === '') {
                continue;
            }
            if ($cleanHost === $cleanDomain || str_ends_with($cleanHost, '.'.$cleanDomain)) {
                return true;
            }
        }

        return false;
    }

    // ── 私有辅助 ─────────────────────────────────────────────────────────

    private function assertTenantOwnership(Project $project): void
    {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }
    }

    /**
     * @param  list<string>  $brandAliases
     * @param  list<string>  $brandDomains
     * @param  list<array{key: string, name: string, aliases: list<string>, domains: list<string>}>  $competitors
     * @return array<string, mixed>
     */
    private function formatResolvedPayload(
        Project $project,
        bool $confirmed,
        int $versionNumber,
        string $entityConfigVersion,
        string $contentHash,
        string $brandName,
        array $brandAliases,
        array $brandDomains,
        array $competitors,
        ?string $updatedAt,
        ?int $updatedBy,
    ): array {
        $brandTerms = array_values(array_filter([$brandName, ...$brandAliases], static fn (string $t): bool => $t !== ''));
        $brandAmbiguities = $this->collectTermAmbiguities($brandTerms);

        $enrichedCompetitors = array_map(function (array $comp): array {
            $terms = array_values(array_filter([$comp['name'], ...$comp['aliases']], static fn (string $t): bool => $t !== ''));
            $warnings = $this->collectTermAmbiguities($terms);

            return [
                'key' => $comp['key'],
                'name' => $comp['name'],
                'aliases' => $comp['aliases'],
                'domains' => $comp['domains'],
                'terms' => $terms,
                'ambiguity_warnings' => $warnings,
                'has_ambiguity_warning' => $warnings !== [],
            ];
        }, $competitors);

        $suggestedBrandDomains = [];
        if ($brandDomains === [] && is_string($project->brand_url) && trim($project->brand_url) !== '') {
            $parsedHost = parse_url(trim($project->brand_url), PHP_URL_HOST);
            if (is_string($parsedHost) && $parsedHost !== '') {
                try {
                    $suggestedBrandDomains[] = $this->normalizeDomainInput($parsedHost, 'brand_domains');
                } catch (ValidationException) {
                    // Project.brand_url 格式异常时静默忽略草稿建议，不抛错。
                }
            }
        }

        return [
            'project_id' => $project->id,
            'project_name' => $project->name,
            'confirmed' => $confirmed,
            'version_number' => $versionNumber,
            'entity_config_version' => $entityConfigVersion,
            'content_hash' => $contentHash,
            'brand_name' => $brandName,
            'brand_aliases' => $brandAliases,
            'brand_domains' => $brandDomains,
            'suggested_brand_domains' => $suggestedBrandDomains,
            'brand_terms' => $brandTerms,
            'brand_ambiguity_warnings' => $brandAmbiguities,
            'brand_has_ambiguity_warning' => $brandAmbiguities !== [],
            'competitors' => $enrichedCompetitors,
            'updated_at' => $updatedAt,
            'updated_by' => $updatedBy,
        ];
    }

    /**
     * @param  list<string>  $terms
     * @return list<array{term: string, reason: string}>
     */
    private function collectTermAmbiguities(array $terms): array
    {
        $warnings = [];
        foreach ($terms as $term) {
            $reason = $this->ambiguityReason($term);
            if ($reason !== null) {
                $warnings[] = [
                    'term' => $term,
                    'reason' => $reason,
                ];
            }
        }

        return $warnings;
    }

    /**
     * @param  array<string, bool>  $skipFolded
     * @return list<string>
     */
    private function validateStringList(
        mixed $rawList,
        string $fieldPrefix,
        int $maxItems,
        int $maxLength,
        array $skipFolded = [],
    ): array {
        if ($rawList === null || $rawList === '') {
            return [];
        }
        if (! is_array($rawList)) {
            throw ValidationException::withMessages([
                $fieldPrefix => '列表字段格式无效。',
            ]);
        }
        if (count($rawList) > $maxItems) {
            throw ValidationException::withMessages([
                $fieldPrefix => '最多允许填写 '.$maxItems.' 项。',
            ]);
        }

        $result = [];
        $seen = $skipFolded;
        foreach (array_values($rawList) as $idx => $item) {
            if (! is_string($item) && ! is_numeric($item)) {
                throw ValidationException::withMessages([
                    "$fieldPrefix.$idx" => '条目必须为文本。',
                ]);
            }
            $val = trim((string) $item);
            if ($val === '') {
                continue;
            }
            if (mb_strlen($val) > $maxLength) {
                throw ValidationException::withMessages([
                    "$fieldPrefix.$idx" => '单条文本不能超过 '.$maxLength.' 个字符。',
                ]);
            }
            $folded = mb_strtolower($val, 'UTF-8');
            if (isset($seen[$folded])) {
                continue;
            }
            $seen[$folded] = true;
            $result[] = $val;
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function validateDomainList(mixed $rawList, string $fieldPrefix, int $maxItems): array
    {
        if ($rawList === null || $rawList === '') {
            return [];
        }
        if (! is_array($rawList)) {
            throw ValidationException::withMessages([
                $fieldPrefix => '官方域名列表格式无效。',
            ]);
        }
        if (count($rawList) > $maxItems) {
            throw ValidationException::withMessages([
                $fieldPrefix => '官方域名最多允许配置 '.$maxItems.' 个。',
            ]);
        }

        $result = [];
        $seen = [];
        foreach (array_values($rawList) as $idx => $item) {
            if (! is_string($item)) {
                throw ValidationException::withMessages([
                    "$fieldPrefix.$idx" => '域名必须为字符串。',
                ]);
            }
            if (trim($item) === '') {
                continue;
            }
            $domain = $this->normalizeDomainInput($item, "$fieldPrefix.$idx");
            if (isset($seen[$domain])) {
                continue;
            }
            $seen[$domain] = true;
            $result[] = $domain;
        }

        return $result;
    }

    /**
     * @param  list<string>  $brandAliases
     * @param  list<string>  $brandDomains
     * @return list<array{key: string, name: string, aliases: list<string>, domains: list<string>}>
     */
    private function validateCompetitors(
        mixed $rawCompetitors,
        string $brandName,
        array $brandAliases,
        array $brandDomains,
    ): array {
        if ($rawCompetitors === null || $rawCompetitors === '') {
            return [];
        }
        if (! is_array($rawCompetitors)) {
            throw ValidationException::withMessages([
                'competitors' => '竞品列表格式无效。',
            ]);
        }
        if (count($rawCompetitors) > self::MAX_COMPETITORS) {
            throw ValidationException::withMessages([
                'competitors' => '最多支持配置 '.self::MAX_COMPETITORS.' 个竞品实体。',
            ]);
        }

        $claimedTerms = [];
        foreach ([$brandName, ...$brandAliases] as $bt) {
            if ($bt !== '') {
                $claimedTerms[mb_strtolower($bt, 'UTF-8')] = '本品牌（'.$brandName.'）';
            }
        }

        $claimedDomains = [];
        foreach ($brandDomains as $bd) {
            $claimedDomains[] = ['domain' => $bd, 'owner' => '本品牌（'.$brandName.'）'];
        }

        $usedKeys = ['brand' => true];
        $normalized = [];

        foreach (array_values($rawCompetitors) as $index => $raw) {
            if (is_string($raw)) {
                $raw = ['name' => $raw];
            }
            if (! is_array($raw)) {
                throw ValidationException::withMessages([
                    "competitors.$index" => '竞品条目格式无效。',
                ]);
            }

            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '') {
                throw ValidationException::withMessages([
                    "competitors.$index.name" => '竞品名称不能为空。',
                ]);
            }
            if (mb_strlen($name) > 120) {
                throw ValidationException::withMessages([
                    "competitors.$index.name" => '竞品名称不能超过 120 个字符。',
                ]);
            }

            $foldedName = mb_strtolower($name, 'UTF-8');
            if (isset($claimedTerms[$foldedName])) {
                throw ValidationException::withMessages([
                    "competitors.$index.name" => '竞品名称「'.$name.'」与'.$claimedTerms[$foldedName].'名称或别名重复，会导致声量统计冲突。',
                ]);
            }
            $claimedTerms[$foldedName] = '竞品「'.$name.'」';

            $aliases = $this->validateStringList(
                rawList: $raw['aliases'] ?? [],
                fieldPrefix: "competitors.$index.aliases",
                maxItems: self::MAX_COMPETITOR_ALIASES,
                maxLength: 120,
                skipFolded: [$foldedName => true],
            );

            foreach ($aliases as $aliasIdx => $alias) {
                $foldedAlias = mb_strtolower($alias, 'UTF-8');
                if (isset($claimedTerms[$foldedAlias])) {
                    throw ValidationException::withMessages([
                        "competitors.$index.aliases.$aliasIdx" => '竞品别名「'.$alias.'」与'.$claimedTerms[$foldedAlias].'名称或别名重复。',
                    ]);
                }
                $claimedTerms[$foldedAlias] = '竞品「'.$name.'」';
            }

            $domains = $this->validateDomainList(
                rawList: $raw['domains'] ?? [],
                fieldPrefix: "competitors.$index.domains",
                maxItems: self::MAX_COMPETITOR_DOMAINS,
            );

            foreach ($domains as $domIdx => $domain) {
                foreach ($claimedDomains as $existing) {
                    if ($this->domainsOverlap($domain, $existing['domain'])) {
                        throw ValidationException::withMessages([
                            "competitors.$index.domains.$domIdx" => '竞品官方域名「'.$domain.'」与'.$existing['owner'].'的官方域名「'.$existing['domain'].'」重叠，会导致信源归属冲突。',
                        ]);
                    }
                }
                $claimedDomains[] = ['domain' => $domain, 'owner' => '竞品「'.$name.'」'];
            }

            $requestedKey = isset($raw['key']) ? trim((string) $raw['key']) : '';
            if ($requestedKey !== '') {
                if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $requestedKey) !== 1 || isset($usedKeys[$requestedKey])) {
                    throw ValidationException::withMessages([
                        "competitors.$index.key" => '竞品标识 key 无效或重复。',
                    ]);
                }
                $key = $requestedKey;
            } else {
                $candidateIndex = $index + 1;
                do {
                    $key = 'comp_'.$candidateIndex;
                    $candidateIndex++;
                } while (isset($usedKeys[$key]));
            }
            $usedKeys[$key] = true;

            $normalized[] = [
                'key' => $key,
                'name' => $name,
                'aliases' => $aliases,
                'domains' => $domains,
            ];
        }

        return $normalized;
    }

    private function domainsOverlap(string $a, string $b): bool
    {
        return $a === $b
            || str_ends_with($a, '.'.$b)
            || str_ends_with($b, '.'.$a);
    }

    /**
     * @param  list<string>  $excludeTerms
     * @return list<string>
     */
    private function cleanStringList(mixed $rawList, int $maxItems, array $excludeTerms = []): array
    {
        if (! is_array($rawList)) {
            return [];
        }
        $seen = [];
        foreach ($excludeTerms as $ex) {
            if ($ex !== '') {
                $seen[mb_strtolower($ex, 'UTF-8')] = true;
            }
        }

        $result = [];
        foreach ($rawList as $item) {
            if (! is_string($item) && ! is_numeric($item)) {
                continue;
            }
            $trimmed = mb_substr(trim((string) $item), 0, 120);
            if ($trimmed === '') {
                continue;
            }
            $folded = mb_strtolower($trimmed, 'UTF-8');
            if (isset($seen[$folded])) {
                continue;
            }
            $seen[$folded] = true;
            $result[] = $trimmed;
            if (count($result) >= $maxItems) {
                break;
            }
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function cleanStoredDomainList(mixed $rawList, int $maxItems): array
    {
        if (! is_array($rawList)) {
            return [];
        }
        $result = [];
        $seen = [];
        foreach ($rawList as $item) {
            if (! is_string($item) || trim($item) === '') {
                continue;
            }
            try {
                $domain = $this->normalizeDomainInput($item, 'domains');
            } catch (ValidationException) {
                continue;
            }
            if (isset($seen[$domain])) {
                continue;
            }
            $seen[$domain] = true;
            $result[] = $domain;
            if (count($result) >= $maxItems) {
                break;
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $brandAliases
     * @param  list<string>  $brandDomains
     * @return list<array{key: string, name: string, aliases: list<string>, domains: list<string>}>
     */
    private function normalizeStoredCompetitors(
        mixed $rawCompetitors,
        string $brandName,
        array $brandAliases,
        array $brandDomains,
    ): array {
        if (! is_array($rawCompetitors)) {
            return [];
        }

        $seenTerms = [];
        foreach ([$brandName, ...$brandAliases] as $bt) {
            if ($bt !== '') {
                $seenTerms[mb_strtolower($bt, 'UTF-8')] = true;
            }
        }
        $seenDomains = $brandDomains;
        $usedKeys = ['brand' => true];
        $result = [];

        foreach (array_values($rawCompetitors) as $idx => $raw) {
            if (count($result) >= self::MAX_COMPETITORS) {
                break;
            }
            if (is_string($raw)) {
                $raw = ['name' => $raw];
            }
            if (! is_array($raw)) {
                continue;
            }
            $name = mb_substr(trim((string) ($raw['name'] ?? '')), 0, 120);
            if ($name === '') {
                continue;
            }
            $folded = mb_strtolower($name, 'UTF-8');
            if (isset($seenTerms[$folded])) {
                continue;
            }
            $seenTerms[$folded] = true;

            $aliases = [];
            foreach ($this->cleanStringList($raw['aliases'] ?? [], self::MAX_COMPETITOR_ALIASES, [$name]) as $al) {
                $fAl = mb_strtolower($al, 'UTF-8');
                if (! isset($seenTerms[$fAl])) {
                    $seenTerms[$fAl] = true;
                    $aliases[] = $al;
                }
            }

            $domains = [];
            foreach ($this->cleanStoredDomainList($raw['domains'] ?? [], self::MAX_COMPETITOR_DOMAINS) as $dom) {
                $conflict = false;
                foreach ($seenDomains as $sd) {
                    if ($this->domainsOverlap($dom, $sd)) {
                        $conflict = true;
                        break;
                    }
                }
                if (! $conflict) {
                    $seenDomains[] = $dom;
                    $domains[] = $dom;
                }
            }

            $rawKey = isset($raw['key']) ? trim((string) $raw['key']) : '';
            if ($rawKey !== '' && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $rawKey) === 1 && ! isset($usedKeys[$rawKey])) {
                $key = $rawKey;
            } else {
                $n = $idx + 1;
                do {
                    $key = 'comp_'.$n;
                    $n++;
                } while (isset($usedKeys[$key]));
            }
            $usedKeys[$key] = true;

            $result[] = [
                'key' => $key,
                'name' => $name,
                'aliases' => $aliases,
                'domains' => $domains,
            ];
        }

        return $result;
    }

    /**
     * @param  list<string>  $brandAliases
     * @param  list<string>  $brandDomains
     * @return list<array{key: string, name: string, aliases: list<string>, domains: list<string>}>
     */
    private function normalizeLegacyCompetitors(
        mixed $rawCompetitors,
        string $brandName,
        array $brandAliases,
        array $brandDomains,
    ): array {
        return $this->normalizeStoredCompetitors($rawCompetitors, $brandName, $brandAliases, $brandDomains);
    }

    /**
     * @param  list<string>  $brandAliases
     * @param  list<string>  $brandDomains
     * @param  list<array{key: string, name: string, aliases: list<string>, domains: list<string>}>  $competitors
     */
    private function computeContentHash(
        string $brandName,
        array $brandAliases,
        array $brandDomains,
        array $competitors,
    ): string {
        $canonical = [
            'brand_name' => $brandName,
            'brand_aliases' => array_values($brandAliases),
            'brand_domains' => array_values($brandDomains),
            'competitors' => array_map(static fn (array $comp): array => [
                'key' => $comp['key'],
                'name' => $comp['name'],
                'aliases' => array_values($comp['aliases']),
                'domains' => array_values($comp['domains']),
            ], $competitors),
        ];

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
