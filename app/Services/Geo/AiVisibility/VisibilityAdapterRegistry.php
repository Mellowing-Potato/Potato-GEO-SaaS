<?php

namespace App\Services\Geo\AiVisibility;

use App\Services\AI\ModelConnectionUnavailable;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;

/**
 * GEO-01：官方联网搜索 Provider Adapter 注册表。
 *
 * 每次解析均按供应商动态构造对应的 SafeOutboundHttpClient + 分供应商隔离 AiProviderEndpointPolicy，
 * 严禁跨供应商复用主机白名单（例如把百炼 Key 发往方舟或 OpenAI 主机）。
 */
final class VisibilityAdapterRegistry
{
    public const SUPPORTED_PROVIDERS = ['volces', 'dashscope', 'openai'];

    public function __construct(
        private readonly AiVisibilityConfigurationResolver $config,
    ) {}

    public function supports(string $provider): bool
    {
        return in_array(strtolower(trim($provider)), self::SUPPORTED_PROVIDERS, true);
    }

    public function forProvider(string $provider): VisibilityProviderAdapter
    {
        return $this->get($provider);
    }

    public function get(string $provider): VisibilityProviderAdapter
    {
        $normalized = strtolower(trim($provider));
        $outbound = app(SafeOutboundHttpClient::class);
        $http = app(SecureHttpFactory::class);
        $policy = $this->config->policyForProvider($normalized);

        return match ($normalized) {
            'volces' => new VolcesArkVisibilityAdapter(
                outbound: $outbound,
                http: $http,
                config: $this->config,
                endpointPolicy: $policy,
                normalizer: app(AiVisibilityResultNormalizer::class),
            ),
            'dashscope' => new DashScopeResponsesVisibilityAdapter(
                outbound: $outbound,
                http: $http,
                config: $this->config,
                endpointPolicy: $policy,
                publishTimeParser: app(ArkPublishTimeParser::class),
            ),
            'openai' => new OpenAiResponsesVisibilityAdapter(
                outbound: $outbound,
                http: $http,
                config: $this->config,
                endpointPolicy: $policy,
                publishTimeParser: app(ArkPublishTimeParser::class),
            ),
            default => throw new ModelConnectionUnavailable('不支持的联网监测供应商：'.$provider),
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function catalog(): array
    {
        return $this->config->providerCatalog();
    }
}
