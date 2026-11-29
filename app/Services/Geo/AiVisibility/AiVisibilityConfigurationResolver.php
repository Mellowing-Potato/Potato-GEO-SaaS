<?php

namespace App\Services\Geo\AiVisibility;

use App\Services\AI\ModelConnectionResolver;
use App\Services\AI\ModelConnectionUnavailable;

/**
 * AI 可见性配置解析（批次二 · 单 3）。
 *
 * 所有 env 读取集中在 config('geo.visibility.*')（config/geo.php 里统一声明），
 * 本类只做「现读 + 缺省」，不在注册期烧死值——与 OutboundServiceProvider 的
 * enforce 处理同理：观察/回滚要能靠改 env + 重启生效。
 */
final class AiVisibilityConfigurationResolver
{
    public function enabled(): bool
    {
        return (bool) config('geo.visibility_panel_enabled', false);
    }

    public function connection(): ?array
    {
        $configuration = app(\App\Services\AI\ModelConfiguration::class);
        $key = $configuration->active('visibility');
        if (! $key || $key->provider !== 'volces') {
            return null;
        }
        $data = ['slot' => 'visibility', 'provider' => $key->provider, 'model' => $key->metadata['model'],
            'base_url' => $key->metadata['base_url'], 'api_key' => $key->getDecryptedKey()];
        return $data + ['credential_fingerprint' => $configuration->fingerprint($key->tenant_id, $data)];
    }

    /** A queued batch keeps identities and fingerprints, never a credential. */
    public function snapshot(): array
    {
        return app(ModelConnectionResolver::class)->snapshot('visibility');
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

    /**
     * 基于冻结的非敏感连接标识与语言生成稳定配置版本号。
     * 不包含明文密钥或凭据指纹，模型/接入端点/供应商/语言任一变更均会切分新口径。
     */
    public function configVersion(array $snapshot, string $locale = 'zh-CN'): string
    {
        $normalizedLocale = trim($locale) !== '' ? trim($locale) : 'zh-CN';
        $canonical = [
            'provider' => (string) ($snapshot['provider'] ?? ''),
            'model' => (string) ($snapshot['model'] ?? ''),
            'endpoint_fingerprint' => (string) ($snapshot['endpoint_fingerprint'] ?? ''),
            'deployment_revision' => $snapshot['deployment_revision'] ?? null,
            'locale' => $normalizedLocale,
        ];

        return 'cfg_'.substr(hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);
    }

    /**
     * 返回前端预算确认所需的当前配置摘要（不含密钥与原始接入地址）。
     *
     * @return array{configured: bool, provider: ?string, model: ?string, locale: string, config_version: ?string}
     */
    public function currentConfigPreview(string $locale = 'zh-CN'): array
    {
        $normalizedLocale = trim($locale) !== '' ? trim($locale) : 'zh-CN';
        if (! $this->connection()) {
            return [
                'configured' => false,
                'provider' => null,
                'model' => null,
                'locale' => $normalizedLocale,
                'config_version' => null,
            ];
        }

        $snapshot = $this->snapshot();
        if (isset($snapshot['error'])) {
            return [
                'configured' => false,
                'provider' => null,
                'model' => null,
                'locale' => $normalizedLocale,
                'config_version' => null,
            ];
        }

        return [
            'configured' => true,
            'provider' => (string) ($snapshot['provider'] ?? $this->providerName()),
            'model' => (string) ($snapshot['model'] ?? ''),
            'locale' => $normalizedLocale,
            'config_version' => $this->configVersion($snapshot, $normalizedLocale),
        ];
    }

    /** @return list<string> */
    public function allowedHosts(): array
    {
        $configured = config('geo.visibility.allowed_hosts', ['ark.cn-beijing.volces.com']);
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }

        return array_values(array_filter(array_map(
            static fn (mixed $item): string => trim((string) $item),
            is_array($configured) ? $configured : [],
        ), static fn (string $item): bool => $item !== ''));
    }

    public function providerName(): string
    {
        return 'volces';
    }
}
