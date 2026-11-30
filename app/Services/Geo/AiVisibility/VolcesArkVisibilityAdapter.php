<?php

namespace App\Services\Geo\AiVisibility;

use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;

/**
 * Adapter 1 · 火山方舟/豆包（volces）官方 Responses + web_search 适配器。
 */
final class VolcesArkVisibilityAdapter implements VisibilityProviderAdapter
{
    private readonly DoubaoArkResponsesClient $client;

    public function __construct(
        private readonly SafeOutboundHttpClient $outbound,
        SecureHttpFactory $http,
        AiVisibilityConfigurationResolver $config,
        private readonly AiProviderEndpointPolicy $endpointPolicy,
        AiVisibilityResultNormalizer $normalizer,
    ) {
        $this->client = new DoubaoArkResponsesClient(
            $this->outbound,
            $http,
            $config,
            $this->endpointPolicy,
            $normalizer,
        );
    }

    public function provider(): string
    {
        return 'volces';
    }

    public function defaultProtocolVersion(): string
    {
        return 'ark_responses_v1';
    }

    public function endpointPolicy(): AiProviderEndpointPolicy
    {
        return $this->endpointPolicy;
    }

    public function ask(
        VisibilityConnectionTarget $connection,
        string $question,
        string $taskId,
        string $clientRequestId,
        ?callable $checkpoint = null,
        ?callable $reverifyConnection = null,
    ): AiVisibilityResult {
        return $this->client->askTarget(
            target: $connection,
            question: $question,
            taskId: $taskId,
            clientRequestId: $clientRequestId,
            checkpoint: $checkpoint,
            reverifyConnection: $reverifyConnection,
        );
    }

    public function recover(
        VisibilityConnectionTarget $connection,
        string $question,
        string $taskId,
        string $clientRequestId,
        array $receipt = [],
    ): AiVisibilityResult {
        return $this->client->recoverTarget(
            target: $connection,
            question: $question,
            taskId: $taskId,
            clientRequestId: $clientRequestId,
            receipt: $receipt,
        );
    }

    public function probe(VisibilityConnectionTarget $connection): AiVisibilityResult
    {
        return $this->client->probeTarget($connection);
    }
}
