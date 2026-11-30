<?php

namespace App\Services\Geo\AiVisibility;

/**
 * 官方联网搜索 Provider Adapter 统一接口（严禁用普通无联网聊天接口冒充）。
 */
interface VisibilityProviderAdapter
{
    public function provider(): string;

    public function defaultProtocolVersion(): string;

    public function endpointPolicy(): AiProviderEndpointPolicy;

    public function ask(
        VisibilityConnectionTarget $connection,
        string $question,
        string $taskId,
        string $clientRequestId,
        ?callable $checkpoint = null,
        ?callable $reverifyConnection = null,
    ): AiVisibilityResult;

    public function recover(
        VisibilityConnectionTarget $connection,
        string $question,
        string $taskId,
        string $clientRequestId,
        array $receipt = [],
    ): AiVisibilityResult;

    public function probe(VisibilityConnectionTarget $connection): AiVisibilityResult;
}
