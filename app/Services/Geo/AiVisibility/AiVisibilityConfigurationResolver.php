<?php

namespace App\Services\Geo\AiVisibility;

use App\Models\AiVisibilityConnection;
use App\Services\AI\ModelConfiguration;
use App\Services\AI\ModelConnectionResolver;
use App\Services\AI\ModelConnectionUnavailable;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Schema;

/**
 * AI 可见性配置解析（批次二 · 单 3 + GEO-01 多引擎连接与分供应商主机策略）。
 *
 * 所有 env 读取集中在 config('geo.visibility.*')（config/geo.php 里统一声明），
 * 本类只做「现读 + 缺省」，不在注册期烧死值——观察/回滚靠改 env + 重启生效。
 */
final class AiVisibilityConfigurationResolver
{
    public const LEGACY_SELECTION_ID = 'legacy:visibility';

    private const DEFAULT_DASHSCOPE_HOSTS = [
        'dashscope.aliyuncs.com',
        'dashscope-intl.aliyuncs.com',
        '*.cn-beijing.maas.aliyuncs.com',
        '*.ap-southeast-1.maas.aliyuncs.com',
        '*.cn-hongkong.maas.aliyuncs.com',
        '*.us-east-1.maas.aliyuncs.com',
        '*.eu-central-1.maas.aliyuncs.com',
        '*.ap-northeast-1.maas.aliyuncs.com',
    ];

    private const DEFAULT_OPENAI_HOSTS = [
        'api.openai.com',
    ];

    public function enabled(): bool
    {
        return (bool) config('geo.visibility_panel_enabled', false);
    }

    public function connection(): ?array
    {
        $configuration = app(ModelConfiguration::class);
        $key = $configuration->active('visibility');
        if (! $key || $key->provider !== 'volces') {
            return null;
        }
        $data = [
            'slot' => 'visibility',
            'provider' => $key->provider,
            'model' => $key->metadata['model'],
            'base_url' => $key->metadata['base_url'],
            'api_key' => $key->getDecryptedKey(),
        ];

        return $data + ['credential_fingerprint' => $configuration->fingerprint($key->tenant_id, $data)];
    }

    public function hasAnyActiveConnection(?int $tenantId = null): bool
    {
        if ($this->connection() !== null) {
            return true;
        }

        $tenantId ??= TenantContext::has() ? TenantContext::id() : null;
        if (! $tenantId || ! Schema::hasTable('ai_visibility_connections')) {
            return false;
        }

        return AiVisibilityConnection::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->exists();
    }

    /** A queued batch keeps identities and fingerprints, never a credential. */
    public function snapshot(): array
    {
        return app(ModelConnectionResolver::class)->snapshot('visibility');
    }

    /**
     * 生成新建多引擎连接的无明文快照（含 connection_id、revision、credential_fingerprint）。
     *
     * @return array<string, mixed>
     */
    public function snapshotForConnection(AiVisibilityConnection $connection): array
    {
        $baseUrl = rtrim(trim((string) $connection->base_url), '/');
        $locale = trim((string) $connection->locale) !== '' ? trim((string) $connection->locale) : 'zh-CN';
        $protocolVersion = trim((string) $connection->protocol_version) !== ''
            ? trim((string) $connection->protocol_version)
            : $this->defaultProtocolVersion($connection->provider);

        return [
            'tenant_id' => (int) $connection->tenant_id,
            'slot' => 'visibility',
            'source' => 'visibility_connection',
            'connection_id' => (int) $connection->id,
            'provider' => (string) $connection->provider,
            'model' => (string) $connection->model,
            'locale' => $locale,
            'region' => $connection->region,
            'protocol_version' => $protocolVersion,
            'revision' => (int) $connection->revision,
            'endpoint_fingerprint' => hash('sha256', $baseUrl),
            'credential_fingerprint' => $this->connectionFingerprint($connection),
        ];
    }

    public function connectionFingerprint(AiVisibilityConnection $connection): string
    {
        return hash_hmac(
            'sha256',
            json_encode([
                (int) $connection->tenant_id,
                'visibility_connection',
                (int) $connection->id,
                (int) $connection->revision,
                (string) $connection->provider,
                rtrim(trim((string) $connection->base_url), '/'),
                (string) $connection->model,
                $connection->getDecryptedKey(),
            ], JSON_THROW_ON_ERROR),
            (string) config('app.key'),
        );
    }

    /** Resolve the live secret only while the queued identity still matches. */
    public function pinnedConnection(array $snapshot): array
    {
        $connection = app(ModelConnectionResolver::class)->resolve('visibility', snapshot: $snapshot);
        if ($connection->provider !== 'volces') {
            throw new ModelConnectionUnavailable('未配置豆包监测');
        }

        return $connection->legacyConfiguration() + ['credential_fingerprint' => $connection->fingerprint];
    }

    /**
     * 严格核对排队任务冻结的快照身份（兼容 legacy 槽位与新建 ai_visibility_connections）。
     * 一旦连接被删除、停用、改模型、改地址或改 Key，立即抛出 ModelConnectionUnavailable，发送 0 次请求。
     */
    public function resolvePinnedTarget(array $snapshot): VisibilityConnectionTarget
    {
        if (isset($snapshot['error'])) {
            throw new ModelConnectionUnavailable((string) $snapshot['error']);
        }

        $tenantId = TenantContext::has() ? TenantContext::id() : ($snapshot['tenant_id'] ?? null);
        if (! is_int($tenantId) || $tenantId < 1) {
            throw new ModelConnectionUnavailable('当前工作区没有此监测模型连接。');
        }
        if (isset($snapshot['tenant_id']) && (int) $snapshot['tenant_id'] !== $tenantId) {
            throw new ModelConnectionUnavailable('当前工作区没有此监测模型连接。');
        }

        if (($snapshot['source'] ?? 'legacy') === 'visibility_connection') {
            $connectionId = isset($snapshot['connection_id']) ? (int) $snapshot['connection_id'] : 0;
            if ($connectionId < 1 || ! Schema::hasTable('ai_visibility_connections')) {
                throw new ModelConnectionUnavailable('监测连接记录无效，本次任务已停止。');
            }

            $live = AiVisibilityConnection::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->find($connectionId);
            if ($live === null) {
                throw new ModelConnectionUnavailable('模型连接已变更（原连接已删除），本次任务已停止。请确认当前连接后重新提交。');
            }
            if (! $live->is_active) {
                throw new ModelConnectionUnavailable('模型连接已停用，本次任务已停止。请确认当前连接后重新提交。');
            }

            $currentSnapshot = $this->snapshotForConnection($live);
            $expected = $snapshot;
            ksort($currentSnapshot);
            ksort($expected);
            if ($currentSnapshot !== $expected) {
                throw new ModelConnectionUnavailable('模型连接已变更，本次任务已停止。请确认当前模型后重新提交。');
            }

            return $this->targetFromConnection($live);
        }

        $legacy = $this->pinnedConnection($snapshot);

        return new VisibilityConnectionTarget(
            tenantId: $tenantId,
            connectionKey: self::LEGACY_SELECTION_ID,
            visibilityConnectionId: null,
            provider: (string) $legacy['provider'],
            label: $this->providerLabel((string) $legacy['provider']),
            baseUrl: rtrim((string) $legacy['base_url'], '/'),
            model: (string) $legacy['model'],
            apiKey: (string) $legacy['api_key'],
            credentialFingerprint: (string) $legacy['credential_fingerprint'],
            locale: 'zh-CN',
            region: null,
            protocolVersion: $this->defaultProtocolVersion((string) $legacy['provider']),
            revision: null,
        );
    }

    public function targetFromConnection(AiVisibilityConnection $connection): VisibilityConnectionTarget
    {
        $provider = (string) $connection->provider;
        $locale = trim((string) $connection->locale) !== '' ? trim((string) $connection->locale) : 'zh-CN';
        $protocol = trim((string) $connection->protocol_version) !== ''
            ? trim((string) $connection->protocol_version)
            : $this->defaultProtocolVersion($provider);

        return new VisibilityConnectionTarget(
            tenantId: (int) $connection->tenant_id,
            connectionKey: 'conn:'.$connection->id,
            visibilityConnectionId: (int) $connection->id,
            provider: $provider,
            label: trim((string) $connection->label) !== ''
                ? trim((string) $connection->label)
                : ($this->providerLabel($provider).' · '.$connection->model),
            baseUrl: rtrim(trim((string) $connection->base_url), '/'),
            model: (string) $connection->model,
            apiKey: $connection->getDecryptedKey(),
            credentialFingerprint: $this->connectionFingerprint($connection),
            locale: $locale,
            region: $connection->region,
            protocolVersion: $protocol,
            revision: (int) $connection->revision,
        );
    }

    public function targetFromActiveLegacy(?int $tenantId = null): ?VisibilityConnectionTarget
    {
        $tenantId ??= TenantContext::has() ? TenantContext::id() : null;
        if (! $tenantId) {
            return null;
        }
        $configuration = app(ModelConfiguration::class);
        $key = $configuration->active('visibility', $tenantId);
        if (! $key || $key->provider !== 'volces') {
            return null;
        }
        $data = [
            'slot' => 'visibility',
            'provider' => $key->provider,
            'model' => (string) ($key->metadata['model'] ?? ''),
            'base_url' => rtrim((string) ($key->metadata['base_url'] ?? ''), '/'),
            'api_key' => $key->getDecryptedKey(),
        ];

        return new VisibilityConnectionTarget(
            tenantId: (int) $key->tenant_id,
            connectionKey: self::LEGACY_SELECTION_ID,
            visibilityConnectionId: null,
            provider: 'volces',
            label: trim((string) $key->label) !== '' ? trim((string) $key->label) : '火山方舟（豆包）',
            baseUrl: $data['base_url'],
            model: $data['model'],
            apiKey: $data['api_key'],
            credentialFingerprint: $configuration->fingerprint((int) $key->tenant_id, $data),
            locale: 'zh-CN',
            region: null,
            protocolVersion: $this->defaultProtocolVersion('volces'),
            revision: null,
        );
    }

    public function apiKey(): ?string
    {
        return $this->connection()['api_key'] ?? null;
    }

    public function endpoint(): string
    {
        return rtrim($this->connection()['base_url'] ?? (string) config('ai-providers.volces.base_url'), '/').'/responses';
    }

    public function model(): string
    {
        return $this->connection()['model'] ?? '';
    }

    /**
     * HTTP 超时(秒)。网关搜索预算240秒，客户端留10秒回传余量。
     * 必须小于 Job $timeout(280) < worker --timeout(300) < retry_after(600)。
     */
    public function httpTimeoutSeconds(): int
    {
        return max(250, min(260, (int) config('geo.visibility.http_timeout', 250)));
    }

    /** 响应体上限：AI 类端点统一走 geo.outbound_ai_max_bytes（默认 8MB）。 */
    public function maxBytes(): int
    {
        return (int) config('geo.outbound_ai_max_bytes', 8 * 1024 * 1024);
    }

    public function maxQuestions(): int
    {
        return max(1, (int) config('geo.visibility.max_questions', 10));
    }

    public function maxCohortQuestions(): int
    {
        return max(1, min(20, (int) config('geo.visibility.max_cohort_questions', 20)));
    }

    public function maxSampleCount(): int
    {
        return max(1, min(5, (int) config('geo.visibility.max_sample_count', 3)));
    }

    public function maxEnginesPerBatch(): int
    {
        return max(1, min(8, (int) config('geo.visibility.max_engines_per_batch', 4)));
    }

    public function dailyMaxCalls(): int
    {
        return max(1, (int) config('geo.visibility.daily_max_calls', 200));
    }

    /**
     * 基于冻结的非敏感连接标识与语言生成稳定配置版本号。
     * 不包含明文密钥或凭据指纹；每个引擎各自生成独立的 config_version，严禁跨引擎混算。
     */
    public function configVersion(array $snapshot, string $locale = 'zh-CN'): string
    {
        $normalizedLocale = trim($locale) !== '' ? trim($locale) : 'zh-CN';
        if (($snapshot['source'] ?? 'legacy') === 'visibility_connection') {
            $canonical = [
                'provider' => (string) ($snapshot['provider'] ?? ''),
                'model' => (string) ($snapshot['model'] ?? ''),
                'endpoint_fingerprint' => (string) ($snapshot['endpoint_fingerprint'] ?? ''),
                'connection_revision' => (int) ($snapshot['revision'] ?? 1),
                'locale' => $normalizedLocale,
            ];
        } else {
            $canonical = [
                'provider' => (string) ($snapshot['provider'] ?? ''),
                'model' => (string) ($snapshot['model'] ?? ''),
                'endpoint_fingerprint' => (string) ($snapshot['endpoint_fingerprint'] ?? ''),
                'deployment_revision' => $snapshot['deployment_revision'] ?? null,
                'locale' => $normalizedLocale,
            ];
        }

        return 'cfg_'.substr(hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);
    }

    /**
     * 返回前端预算确认所需的当前默认配置摘要（不含密钥与原始接入地址）。
     *
     * @return array{configured: bool, provider: ?string, model: ?string, locale: string, config_version: ?string}
     */
    public function currentConfigPreview(string $locale = 'zh-CN'): array
    {
        $normalizedLocale = trim($locale) !== '' ? trim($locale) : 'zh-CN';
        if ($this->connection()) {
            $snapshot = $this->snapshot();
            if (! isset($snapshot['error'])) {
                return [
                    'configured' => true,
                    'provider' => (string) ($snapshot['provider'] ?? $this->providerName()),
                    'model' => (string) ($snapshot['model'] ?? ''),
                    'locale' => $normalizedLocale,
                    'config_version' => $this->configVersion($snapshot, $normalizedLocale),
                ];
            }
        }

        $tenantId = TenantContext::has() ? TenantContext::id() : null;
        if ($tenantId && Schema::hasTable('ai_visibility_connections')) {
            $firstActive = AiVisibilityConnection::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->orderBy('id')
                ->first();
            if ($firstActive !== null) {
                $snapshot = $this->snapshotForConnection($firstActive);
                $connLocale = trim((string) $firstActive->locale) ?: $normalizedLocale;

                return [
                    'configured' => true,
                    'provider' => (string) $firstActive->provider,
                    'model' => (string) $firstActive->model,
                    'locale' => $connLocale,
                    'config_version' => $this->configVersion($snapshot, $connLocale),
                ];
            }
        }

        return [
            'configured' => false,
            'provider' => null,
            'model' => null,
            'locale' => $normalizedLocale,
            'config_version' => null,
        ];
    }

    /** @return list<string> */
    public function allowedHosts(): array
    {
        return $this->normalizeHostList(config('geo.visibility.allowed_hosts', ['ark.cn-beijing.volces.com']));
    }

    /**
     * 按供应商严格隔离的 HTTPS 主机白名单：volces 的 Key 绝不能发往百炼或 OpenAI 主机，反之亦然。
     *
     * @return list<string>
     */
    public function allowedHostsForProvider(string $provider): array
    {
        $provider = strtolower(trim($provider));
        if ($provider === 'volces') {
            $specific = config('geo.visibility.provider_allowed_hosts.volces');
            $normalized = $this->normalizeHostList($specific);

            return $normalized !== [] ? $normalized : $this->allowedHosts();
        }
        if ($provider === 'dashscope') {
            return $this->normalizeHostList(
                config('geo.visibility.provider_allowed_hosts.dashscope', self::DEFAULT_DASHSCOPE_HOSTS),
            );
        }
        if ($provider === 'openai') {
            return $this->normalizeHostList(
                config('geo.visibility.provider_allowed_hosts.openai', self::DEFAULT_OPENAI_HOSTS),
            );
        }

        return [];
    }

    public function policyForProvider(string $provider): AiProviderEndpointPolicy
    {
        return new AiProviderEndpointPolicy($this->allowedHostsForProvider($provider));
    }

    public function defaultProtocolVersion(string $provider): string
    {
        return match (strtolower(trim($provider))) {
            'volces' => 'ark_responses_v1',
            'dashscope' => 'dashscope_responses_v1',
            'openai' => 'openai_responses_v1',
            default => 'responses_v1',
        };
    }

    public function providerLabel(string $provider): string
    {
        return match (strtolower(trim($provider))) {
            'volces' => '火山方舟（豆包）',
            'dashscope' => '阿里云百炼（通义）',
            'openai' => 'OpenAI',
            default => $provider,
        };
    }

    public function defaultBaseUrl(string $provider): string
    {
        return match (strtolower(trim($provider))) {
            'volces' => rtrim((string) config('ai-providers.volces.base_url', 'https://ark.cn-beijing.volces.com/api/v3'), '/'),
            'dashscope' => rtrim((string) config('ai-providers.dashscope.base_url', 'https://dashscope.aliyuncs.com/compatible-mode/v1'), '/'),
            'openai' => rtrim((string) config('ai-providers.openai.base_url', 'https://api.openai.com/v1'), '/'),
            default => '',
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function providerCatalog(): array
    {
        return [
            [
                'provider' => 'volces',
                'name' => $this->providerLabel('volces'),
                'default_base_url' => $this->defaultBaseUrl('volces'),
                'protocol_version' => $this->defaultProtocolVersion('volces'),
                'allowed_hosts' => $this->allowedHostsForProvider('volces'),
                'protocol_note' => '火山方舟 Responses API + web_search 工具（store=true，支持 GET /responses/{id} 恢复）',
            ],
            [
                'provider' => 'dashscope',
                'name' => $this->providerLabel('dashscope'),
                'default_base_url' => $this->defaultBaseUrl('dashscope'),
                'protocol_version' => $this->defaultProtocolVersion('dashscope'),
                'allowed_hosts' => $this->allowedHostsForProvider('dashscope'),
                'protocol_note' => '阿里云百炼 OpenAI 兼容 Responses API + web_search 工具（分离 web_search_call.action.sources 与正文引用）',
            ],
            [
                'provider' => 'openai',
                'name' => $this->providerLabel('openai'),
                'default_base_url' => $this->defaultBaseUrl('openai'),
                'protocol_version' => $this->defaultProtocolVersion('openai'),
                'allowed_hosts' => $this->allowedHostsForProvider('openai'),
                'protocol_note' => 'OpenAI Responses API + web_search + include=[web_search_call.action.sources]（严格分离检索参考与 url_citation）',
            ],
        ];
    }

    public function providerName(): string
    {
        return 'volces';
    }

    /**
     * @return list<string>
     */
    private function normalizeHostList(mixed $configured): array
    {
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }
        if (! is_array($configured)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $item): string => trim((string) $item),
            $configured,
        ), static fn (string $item): bool => $item !== ''));
    }
}
