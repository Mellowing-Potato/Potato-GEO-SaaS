<?php

namespace App\Services\Geo\AiVisibility;

use App\Services\AI\ModelEndpointClient;
use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;

/** Direct Ark Responses API. Unknown outcomes are queried by ID, never reposted. */
final class DoubaoArkResponsesClient
{
    public function __construct(
        private readonly SafeOutboundHttpClient $outbound,
        private readonly SecureHttpFactory $http,
        private readonly AiVisibilityConfigurationResolver $config,
        private readonly AiProviderEndpointPolicy $endpointPolicy,
        private readonly AiVisibilityResultNormalizer $normalizer,
    ) {}

    public function endpointPolicy(): AiProviderEndpointPolicy
    {
        return $this->endpointPolicy;
    }

    public function ask(
        string $question,
        ?string $taskId = null,
        ?string $clientRequestId = null,
        ?callable $checkpoint = null,
        ?array $connectionSnapshot = null,
    ): AiVisibilityResult {
        if ($connectionSnapshot === null) {
            if (! $this->config->connection()) {
                return AiVisibilityResult::failure($question, $this->config->providerName(), '', '未配置豆包监测', 'missing_configuration', 'ark_responses_v1');
            }
            $connectionSnapshot = $this->config->snapshot();
        }
        $target = $this->config->resolvePinnedTarget($connectionSnapshot);

        return $this->askTarget(
            target: $target,
            question: $question,
            taskId: $taskId,
            clientRequestId: $clientRequestId,
            checkpoint: $checkpoint,
            reverifyConnection: fn (): VisibilityConnectionTarget => $this->config->resolvePinnedTarget($connectionSnapshot),
        );
    }

    public function askTarget(
        VisibilityConnectionTarget $target,
        string $question,
        ?string $taskId = null,
        ?string $clientRequestId = null,
        ?callable $checkpoint = null,
        ?callable $reverifyConnection = null,
        ?int $maxOutputTokens = null,
    ): AiVisibilityResult {
        $provider = $target->provider;
        $model = $target->model;
        $protocolVersion = $target->protocolVersion ?: 'ark_responses_v1';

        if ($taskId === null || ! preg_match('/^[A-Za-z0-9_.:-]{1,140}$/D', $taskId)
            || $clientRequestId === null || ! preg_match('/^[A-Za-z0-9_.:-]{1,160}$/D', $clientRequestId)) {
            return AiVisibilityResult::failure($question, $provider, $model, '监测任务缺少持久编号，未发送请求。', 'invalid_task_identity', $protocolVersion);
        }

        $endpoint = $target->responsesEndpoint();
        try {
            $this->endpointPolicy->assertAllowed($endpoint);
            $this->outbound->withEnforcement()->resolveTarget($endpoint);
        } catch (\InvalidArgumentException|OutboundRequestBlockedException|OutboundRequestFailedException) {
            return AiVisibilityResult::failure($question, $provider, $model, '监测地址未通过出站安全检查。', 'endpoint_blocked', $protocolVersion);
        }

        $receipt = [
            'request_id' => 'visibility:'.hash('sha256', $clientRequestId),
            'endpoint' => $endpoint,
            'credential_fingerprint' => $target->credentialFingerprint,
            'provider' => $provider,
            'model' => $model,
            'protocol_version' => $protocolVersion,
            'attribution' => [
                'task_id' => $taskId,
                'client_request_id' => $clientRequestId,
                'feature_id' => 'ai-visibility',
            ],
        ];
        if ($checkpoint) {
            $checkpoint($receipt);
        }

        // Check again after durable preparation: configuration may have changed
        // while the receipt was being saved. Only this matching connection can send.
        $verifiedTarget = $reverifyConnection ? $reverifyConnection() : $target;
        $stream = new ArkResponseStream($this->config->maxBytes(), function (string $id) use (&$receipt, $checkpoint): void {
            $receipt['provider_request_id'] = $id;
            if ($checkpoint) {
                $checkpoint($receipt);
            }
        });

        $startedAt = microtime(true);
        $status = null;
        try {
            // https://docs.volcengine.com/docs/ark/create-model-responses-api?lang=zh
            // store=true enables GET recovery. The bounded sink parses SSE as it arrives.
            $response = $this->outbound->withEnforcement()->post(
                $this->http->withToken($verifiedTarget->apiKey())->accept('text/event-stream')->asJson()
                    ->connectTimeout(10)->timeout($this->config->httpTimeoutSeconds())
                    ->withOptions(['sink' => $stream, 'on_headers' => function ($response) use (&$status): void {
                        $status = $response->getStatusCode();
                    }]),
                $endpoint,
                [
                    'model' => $model,
                    'input' => $question,
                    'tools' => [['type' => 'web_search']],
                    'reasoning' => ['effort' => 'low'],
                    'stream' => true,
                    'store' => true,
                    'max_output_tokens' => $maxOutputTokens ?? (int) config('geo.visibility.max_output_tokens', 8192),
                ],
                $this->config->maxBytes(),
            );
            $status = $response->status();
            if ($status !== 200) {
                return $status >= 500 || $status === 202
                    ? $this->pending($question, $provider, $model, $receipt, $protocolVersion)
                    : AiVisibilityResult::failure($question, $provider, $model, '监测服务拒绝了请求，请检查方舟 Key、模型及联网搜索权限。', 'provider_rejected', $protocolVersion);
            }
        } catch (OutboundRequestFailedException $e) {
            if ($e->beforeSend) {
                return AiVisibilityResult::failure($question, $provider, $model, '连接未建立，请检查方舟地址或网络。', 'connection_failed', $protocolVersion);
            }
            if ($status !== 200 || $stream->response() === null) {
                return $this->pending($question, $provider, $model, $receipt, $protocolVersion);
            }
        } catch (OutboundRequestBlockedException) {
            return $this->pending($question, $provider, $model, $receipt, $protocolVersion);
        }

        $payload = $stream->response();
        if (! is_array($payload)) {
            return $this->pending($question, $provider, $model, $receipt, $protocolVersion);
        }

        return $this->normalize($question, $provider, $model, $payload, microtime(true) - $startedAt, $receipt, $protocolVersion);
    }

    public function recover(string $question, string $taskId, string $clientRequestId, array $receipt = []): AiVisibilityResult
    {
        $target = $this->config->targetFromActiveLegacy();
        $provider = (string) ($receipt['provider'] ?? $this->config->providerName());
        $model = (string) ($receipt['model'] ?? $this->config->model());
        if ($target === null) {
            return $this->pending($question, $provider, $model, $receipt, 'ark_responses_v1');
        }

        return $this->recoverTarget($target, $question, $taskId, $clientRequestId, $receipt);
    }

    public function recoverTarget(
        VisibilityConnectionTarget $target,
        string $question,
        string $taskId,
        string $clientRequestId,
        array $receipt = [],
    ): AiVisibilityResult {
        $provider = (string) ($receipt['provider'] ?? $target->provider);
        $model = (string) ($receipt['model'] ?? $target->model);
        $protocolVersion = (string) ($receipt['protocol_version'] ?? ($target->protocolVersion ?: 'ark_responses_v1'));
        $id = $receipt['provider_request_id'] ?? null;

        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{1,160}$/D', $id)
            || ($receipt['attribution']['task_id'] ?? null) !== $taskId
            || ($receipt['attribution']['client_request_id'] ?? null) !== $clientRequestId
            || ($receipt['endpoint'] ?? null) !== $target->responsesEndpoint()
            || ! hash_equals($target->credentialFingerprint, (string) ($receipt['credential_fingerprint'] ?? ''))) {
            return $this->pending($question, $provider, $model, $receipt, $protocolVersion);
        }

        $startedAt = microtime(true);
        try {
            // https://docs.volcengine.com/docs/ark/list-model-responses-api?lang=zh
            $url = $receipt['endpoint'].'/'.rawurlencode($id);
            $this->endpointPolicy->assertAllowed($url);
            $response = $this->outbound->withEnforcement()->get(
                $this->http->withToken($target->apiKey())->acceptJson()->connectTimeout(5)->timeout(15),
                $url,
                $this->config->maxBytes(),
            );
        } catch (\InvalidArgumentException|OutboundRequestBlockedException|OutboundRequestFailedException) {
            return $this->pending($question, $provider, $model, $receipt, $protocolVersion);
        }

        $payload = $response->json();
        if ($response->status() !== 200 || ! is_array($payload) || ($payload['id'] ?? null) !== $id) {
            return $this->pending($question, $provider, $model, $receipt, $protocolVersion);
        }

        return $this->normalize($question, $provider, $model, $payload, microtime(true) - $startedAt, $receipt, $protocolVersion);
    }

    public function probeTarget(VisibilityConnectionTarget $target): AiVisibilityResult
    {
        $probeId = 'visibility-probe:'.bin2hex(random_bytes(8));

        return $this->askTarget(
            target: $target,
            question: '请联网查找 GEO（生成式引擎优化）的定义，用一句话回答并附一个来源链接。',
            taskId: $probeId,
            clientRequestId: $probeId.':1',
            maxOutputTokens: 1024,
        );
    }

    private function normalize(
        string $question,
        string $provider,
        string $model,
        array $payload,
        float $duration,
        array $receipt,
        string $protocolVersion,
    ): AiVisibilityResult {
        if (in_array($payload['status'] ?? null, ['queued', 'in_progress'], true)) {
            return $this->pending($question, $provider, $model, $receipt, $protocolVersion);
        }
        $result = $this->normalizer->normalize($question, $provider, $model, $payload, $duration, $protocolVersion);
        $receipt['status'] = $result->success ? 'completed' : 'failed';
        $receipt['usage_available'] = app(ModelEndpointClient::class)->usage($payload['usage'] ?? null) !== null;
        if ($result->providerRequestId !== null) {
            $receipt['provider_request_id'] = $result->providerRequestId;
        }

        return new AiVisibilityResult(...array_replace(get_object_vars($result), [
            'gateway' => $receipt,
            'providerRequestId' => $result->providerRequestId ?? ($receipt['provider_request_id'] ?? null),
        ]));
    }

    private function pending(
        string $question,
        string $provider,
        string $model,
        array $receipt,
        string $protocolVersion,
    ): AiVisibilityResult {
        return new AiVisibilityResult(
            success: false,
            question: $question,
            provider: $provider,
            model: $model,
            errorMessage: '结果未知，可手动重新执行',
            gateway: $receipt + ['status' => 'unknown', 'usage_available' => false],
            pendingReconciliation: true,
            providerRequestId: is_string($receipt['provider_request_id'] ?? null) ? $receipt['provider_request_id'] : null,
            protocolVersion: $protocolVersion,
            failureCategory: 'unknown_outcome',
        );
    }
}
