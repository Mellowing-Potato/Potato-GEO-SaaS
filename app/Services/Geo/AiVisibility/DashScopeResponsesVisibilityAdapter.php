<?php

namespace App\Services\Geo\AiVisibility;

use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Services\Outbound\SecureHttpFactory;

/**
 * Adapter 2 · 阿里云百炼/通义（dashscope）官方 OpenAI 兼容 Responses API 联网搜索适配器。
 *
 * 契约边界：
 *  - POST {base_url}/responses，强制挂载 tools=[{"type": "web_search"}]，stream=true，store=true；
 *  - 未知状态通过 GET {base_url}/responses/{id} 恢复，绝不重复 POST；
 *  - 独立解析 web_search_call.action.sources 为检索参考（retrieval_sources），
 *    message.content[output_text].annotations 为正文引用（若存在），绝不把检索参考冒充正文引用；
 *  - 同时记录 usage.x_tools.web_search.count 与实际观察到的 web_search_call 次数。
 */
final class DashScopeResponsesVisibilityAdapter implements VisibilityProviderAdapter
{
    public function __construct(
        private readonly SafeOutboundHttpClient $outbound,
        private readonly SecureHttpFactory $http,
        private readonly AiVisibilityConfigurationResolver $config,
        private readonly AiProviderEndpointPolicy $endpointPolicy,
        private readonly ArkPublishTimeParser $publishTimeParser,
    ) {}

    public function provider(): string
    {
        return 'dashscope';
    }

    public function defaultProtocolVersion(): string
    {
        return 'dashscope_responses_v1';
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
        ?int $maxOutputTokens = null,
    ): AiVisibilityResult {
        $provider = 'dashscope';
        $model = $connection->model;
        $protocolVersion = $connection->protocolVersion ?: $this->defaultProtocolVersion();

        if (! preg_match('/^[A-Za-z0-9_.:-]{1,140}$/D', $taskId)
            || ! preg_match('/^[A-Za-z0-9_.:-]{1,160}$/D', $clientRequestId)) {
            return AiVisibilityResult::failure($question, $provider, $model, '监测任务缺少持久编号，未发送请求。', 'invalid_task_identity', $protocolVersion);
        }

        if ($connection->provider !== 'dashscope') {
            return AiVisibilityResult::failure($question, $provider, $model, '监测连接供应商与百炼适配器不匹配。', 'provider_mismatch', $protocolVersion);
        }

        $endpoint = $connection->responsesEndpoint();
        try {
            $this->endpointPolicy->assertAllowed($endpoint);
            $this->outbound->withEnforcement()->resolveTarget($endpoint);
        } catch (\InvalidArgumentException|OutboundRequestBlockedException|OutboundRequestFailedException) {
            return AiVisibilityResult::failure($question, $provider, $model, '百炼监测地址未通过主机白名单或出站安全检查。', 'endpoint_blocked', $protocolVersion);
        }

        $receipt = [
            'request_id' => 'visibility:'.hash('sha256', $clientRequestId),
            'endpoint' => $endpoint,
            'credential_fingerprint' => $connection->credentialFingerprint,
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

        $verified = $reverifyConnection ? $reverifyConnection() : $connection;
        $stream = new ArkResponseStream($this->config->maxBytes(), function (string $id) use (&$receipt, $checkpoint): void {
            $receipt['provider_request_id'] = $id;
            if ($checkpoint) {
                $checkpoint($receipt);
            }
        });

        $startedAt = microtime(true);
        $status = null;
        try {
            $response = $this->outbound->withEnforcement()->post(
                $this->http->withToken($verified->apiKey())->accept('text/event-stream')->asJson()
                    ->connectTimeout(10)->timeout($this->config->httpTimeoutSeconds())
                    ->withOptions(['sink' => $stream, 'on_headers' => function ($response) use (&$status): void {
                        $status = $response->getStatusCode();
                    }]),
                $endpoint,
                [
                    'model' => $model,
                    'input' => $question,
                    'tools' => [['type' => 'web_search']],
                    'stream' => true,
                    'store' => true,
                    'max_output_tokens' => $maxOutputTokens ?? (int) config('geo.visibility.max_output_tokens', 8192),
                ],
                $this->config->maxBytes(),
            );
            $status = $response->status();
            if ($status !== 200) {
                return $status >= 500 || $status === 202
                    ? $this->pending($question, $model, $receipt, $protocolVersion)
                    : AiVisibilityResult::failure($question, $provider, $model, '阿里云百炼拒绝了请求，请检查百炼 Key、模型名称及 Responses 联网搜索权限。', 'provider_rejected', $protocolVersion);
            }
        } catch (OutboundRequestFailedException $e) {
            if ($e->beforeSend) {
                return AiVisibilityResult::failure($question, $provider, $model, '连接未建立，请检查百炼接入地址或网络。', 'connection_failed', $protocolVersion);
            }
            if ($status !== 200 || $stream->response() === null) {
                return $this->pending($question, $model, $receipt, $protocolVersion);
            }
        } catch (OutboundRequestBlockedException) {
            return $this->pending($question, $model, $receipt, $protocolVersion);
        }

        $payload = $stream->response();
        if (! is_array($payload)) {
            return $this->pending($question, $model, $receipt, $protocolVersion);
        }

        return $this->normalizePayload($question, $model, $payload, microtime(true) - $startedAt, $receipt, $protocolVersion);
    }

    public function recover(
        VisibilityConnectionTarget $connection,
        string $question,
        string $taskId,
        string $clientRequestId,
        array $receipt = [],
    ): AiVisibilityResult {
        $model = (string) ($receipt['model'] ?? $connection->model);
        $protocolVersion = (string) ($receipt['protocol_version'] ?? ($connection->protocolVersion ?: $this->defaultProtocolVersion()));
        $id = $receipt['provider_request_id'] ?? null;

        if ($connection->provider !== 'dashscope'
            || ! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{1,160}$/D', $id)
            || ($receipt['attribution']['task_id'] ?? null) !== $taskId
            || ($receipt['attribution']['client_request_id'] ?? null) !== $clientRequestId
            || ($receipt['endpoint'] ?? null) !== $connection->responsesEndpoint()
            || ! hash_equals($connection->credentialFingerprint, (string) ($receipt['credential_fingerprint'] ?? ''))) {
            return $this->pending($question, $model, $receipt, $protocolVersion);
        }

        $startedAt = microtime(true);
        try {
            $url = $receipt['endpoint'].'/'.rawurlencode($id);
            $this->endpointPolicy->assertAllowed($url);
            $response = $this->outbound->withEnforcement()->get(
                $this->http->withToken($connection->apiKey())->acceptJson()->connectTimeout(5)->timeout(15),
                $url,
                $this->config->maxBytes(),
            );
        } catch (\InvalidArgumentException|OutboundRequestBlockedException|OutboundRequestFailedException) {
            return $this->pending($question, $model, $receipt, $protocolVersion);
        }

        $payload = $response->json();
        if ($response->status() !== 200 || ! is_array($payload) || ($payload['id'] ?? null) !== $id) {
            return $this->pending($question, $model, $receipt, $protocolVersion);
        }

        return $this->normalizePayload($question, $model, $payload, microtime(true) - $startedAt, $receipt, $protocolVersion);
    }

    public function probe(VisibilityConnectionTarget $connection): AiVisibilityResult
    {
        $probeId = 'visibility-probe:'.bin2hex(random_bytes(8));

        return $this->ask(
            connection: $connection,
            question: '请联网查询 GEO（生成式引擎优化）的定义，用一句话回答。',
            taskId: $probeId,
            clientRequestId: $probeId.':1',
            maxOutputTokens: 1024,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $receipt
     */
    public function normalizePayload(
        string $question,
        string $model,
        array $payload,
        float $durationSeconds,
        array $receipt = [],
        string $protocolVersion = 'dashscope_responses_v1',
    ): AiVisibilityResult {
        $provider = 'dashscope';
        $status = (string) ($payload['status'] ?? '');
        if (in_array($status, ['queued', 'in_progress'], true)) {
            return $this->pending($question, $model, $receipt, $protocolVersion);
        }

        $providerRequestId = is_string($payload['id'] ?? null) && $payload['id'] !== ''
            ? $payload['id']
            : (is_string($receipt['provider_request_id'] ?? null) ? $receipt['provider_request_id'] : null);

        $output = $payload['output'] ?? null;
        if (! is_array($output)) {
            $receipt['status'] = 'failed';
            $receipt['usage_available'] = false;

            return new AiVisibilityResult(
                success: false,
                question: $question,
                provider: $provider,
                model: $model,
                durationSeconds: $durationSeconds,
                errorMessage: '百炼返回缺少 output 结构',
                gateway: $receipt,
                searchPerformed: false,
                providerRequestId: $providerRequestId,
                protocolVersion: $protocolVersion,
                failureCategory: 'malformed_output',
            );
        }

        [$observedCalls, $searchQueries, $retrievalSources] = $this->extractWebSearchCalls($output);
        [$answerText, $answerCitations] = $this->extractMessageContentAndCitations($output);
        [$promptTokens, $completionTokens, $cachedTokens, $usageAvailable, $xToolsCount] = $this->extractUsage($payload);

        $searchCallCount = $xToolsCount !== null ? max($observedCalls, $xToolsCount) : $observedCalls;
        $usageDetail = [
            'input_tokens' => $promptTokens,
            'output_tokens' => $completionTokens,
            'cached_tokens' => $cachedTokens,
            'total_tokens' => $promptTokens + $completionTokens,
            'observed_web_search_calls' => $observedCalls,
            'x_tools_web_search_count' => $xToolsCount,
            'search_call_count' => $searchCallCount,
            'usage_available' => $usageAvailable,
        ];

        if ($providerRequestId !== null) {
            $receipt['provider_request_id'] = $providerRequestId;
        }
        $receipt['usage_available'] = $usageAvailable;

        if (($status !== '' && $status !== 'completed') || $answerText === '') {
            $receipt['status'] = 'failed';

            return new AiVisibilityResult(
                success: false,
                question: $question,
                provider: $provider,
                model: $model,
                searchQueries: $searchQueries,
                promptTokens: $promptTokens,
                completionTokens: $completionTokens,
                cachedTokens: $cachedTokens,
                searchCallCount: $searchCallCount,
                searchCountEstimated: false,
                durationSeconds: $durationSeconds,
                errorMessage: $status !== '' && $status !== 'completed'
                    ? (data_get($payload, 'incomplete_details.reason') === 'length'
                        ? '上游回答达到长度上限，未生成完整结果。'
                        : '上游未完成本次请求。')
                    : '上游返回没有可读正文',
                finishReason: $status !== '' ? $status : null,
                gateway: $receipt,
                searchPerformed: $searchCallCount > 0 || $searchQueries !== [] || $retrievalSources !== [],
                usage: $usageDetail,
                providerRequestId: $providerRequestId,
                protocolVersion: $protocolVersion,
                failureCategory: $status !== '' && $status !== 'completed' ? 'incomplete_response' : 'empty_answer',
            );
        }

        $searchPerformed = $searchCallCount > 0 || $searchQueries !== [] || $retrievalSources !== [];
        $receipt['status'] = 'completed';

        return new AiVisibilityResult(
            success: true,
            question: $question,
            provider: $provider,
            model: $model,
            answerText: $answerText,
            sources: $retrievalSources,
            searchQueries: $searchQueries,
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            cachedTokens: $cachedTokens,
            searchCallCount: $searchCallCount,
            searchCountEstimated: false,
            durationSeconds: $durationSeconds,
            finishReason: $status !== '' ? $status : null,
            gateway: $receipt,
            searchPerformed: $searchPerformed,
            answerCitations: $answerCitations,
            usage: $usageDetail,
            providerRequestId: $providerRequestId,
            protocolVersion: $protocolVersion,
            failureCategory: $searchPerformed ? null : 'search_not_performed',
            structuredCitationsSupported: $answerCitations !== [],
        );
    }

    /**
     * @param  list<mixed>  $output
     * @return array{0: int, 1: list<string>, 2: list<AiVisibilitySourceData>}
     */
    private function extractWebSearchCalls(array $output): array
    {
        $observedCalls = 0;
        $queries = [];
        $seenQueries = [];
        $sources = [];
        $seenUrls = [];
        $rank = 0;

        foreach ($output as $item) {
            if (! is_array($item) || ($item['type'] ?? null) !== 'web_search_call') {
                continue;
            }
            $observedCalls++;
            $action = is_array($item['action'] ?? null) ? $item['action'] : [];

            $singleQuery = isset($action['query']) && is_string($action['query']) ? trim($action['query']) : '';
            if ($singleQuery !== '' && ! isset($seenQueries[$singleQuery])) {
                $seenQueries[$singleQuery] = true;
                $queries[] = $singleQuery;
            }
            if (is_array($action['queries'] ?? null)) {
                foreach ($action['queries'] as $qItem) {
                    if (is_string($qItem) && trim($qItem) !== '' && ! isset($seenQueries[trim($qItem)])) {
                        $seenQueries[trim($qItem)] = true;
                        $queries[] = trim($qItem);
                    }
                }
            }

            $rawSources = is_array($action['sources'] ?? null) ? $action['sources'] : [];
            foreach ($rawSources as $src) {
                if (! is_array($src)) {
                    continue;
                }
                $url = trim((string) ($src['url'] ?? ''));
                if ($url === '') {
                    continue;
                }
                $urlKey = $this->sourceUrlKey($url);
                if (isset($seenUrls[$urlKey])) {
                    continue;
                }
                $seenUrls[$urlKey] = true;
                $rank++;

                $summary = isset($src['summary']) && is_string($src['summary'])
                    ? $src['summary']
                    : (isset($src['snippet']) && is_string($src['snippet']) ? $src['snippet'] : null);
                $rawPublishTime = isset($src['publish_time']) && is_string($src['publish_time'])
                    ? $src['publish_time']
                    : null;

                $meta = ['origin' => 'web_search_call.action.sources'];
                if ($rawPublishTime !== null && $rawPublishTime !== '') {
                    $meta['publish_time_raw'] = $rawPublishTime;
                }

                $sources[] = new AiVisibilitySourceData(
                    sourceType: 'retrieval_source',
                    citationKey: '['.$rank.']',
                    title: isset($src['title']) && is_string($src['title']) ? $src['title'] : null,
                    url: $url,
                    domain: $this->domainOf($url),
                    siteName: isset($src['site_name']) && is_string($src['site_name']) ? $src['site_name'] : null,
                    snippet: $summary !== null ? mb_substr($summary, 0, 200) : null,
                    summary: $summary,
                    contentExcerpt: null,
                    publishedAt: $this->publishTimeParser->parse($rawPublishTime),
                    rank: $rank,
                    rankScore: null,
                    authorityLevel: null,
                    metadata: $meta,
                );
            }
        }

        return [$observedCalls, $queries, $sources];
    }

    /**
     * 仅从 message.content[output_text].annotations 提取正文引用，绝不混入 web_search_call.action.sources。
     *
     * @param  list<mixed>  $output
     * @return array{0: string, 1: list<array<string, mixed>>}
     */
    private function extractMessageContentAndCitations(array $output): array
    {
        $texts = [];
        $citations = [];
        $seenUrls = [];

        foreach ($output as $item) {
            if (! is_array($item) || ($item['type'] ?? null) !== 'message') {
                continue;
            }
            $content = $item['content'] ?? null;
            if (! is_array($content)) {
                continue;
            }
            foreach ($content as $block) {
                if (! is_array($block) || ($block['type'] ?? null) !== 'output_text') {
                    continue;
                }
                $text = $block['text'] ?? null;
                if (is_string($text) && trim($text) !== '') {
                    $texts[] = $text;
                }
                $annotations = $block['annotations'] ?? null;
                if (! is_array($annotations)) {
                    continue;
                }
                foreach ($annotations as $ann) {
                    if (! is_array($ann)) {
                        continue;
                    }
                    $url = trim((string) ($ann['url'] ?? ''));
                    if ($url === '') {
                        continue;
                    }
                    $urlKey = $this->sourceUrlKey($url);
                    if (isset($seenUrls[$urlKey])) {
                        continue;
                    }
                    $seenUrls[$urlKey] = true;

                    $startIndex = isset($ann['start_index']) && is_int($ann['start_index']) && $ann['start_index'] >= 0
                        ? $ann['start_index']
                        : null;
                    $endIndex = isset($ann['end_index']) && is_int($ann['end_index'])
                        && ($startIndex === null || $ann['end_index'] >= $startIndex)
                        ? $ann['end_index']
                        : null;

                    $citations[] = [
                        'type' => is_string($ann['type'] ?? null) ? $ann['type'] : 'url_citation',
                        'url' => $url,
                        'title' => isset($ann['title']) && is_string($ann['title']) ? $ann['title'] : null,
                        'start_index' => $startIndex,
                        'end_index' => $endIndex,
                    ];
                }
            }
        }

        return [implode("\n\n", $texts), $citations];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: int, 1: int, 2: int, 3: bool, 4: ?int}
     */
    private function extractUsage(array $payload): array
    {
        $usage = is_array($payload['usage'] ?? null) ? $payload['usage'] : [];
        $rawInput = $usage['input_tokens'] ?? $usage['prompt_tokens'] ?? null;
        $rawOutput = $usage['output_tokens'] ?? $usage['completion_tokens'] ?? null;
        $usageAvailable = is_int($rawInput) && $rawInput >= 0 && is_int($rawOutput) && $rawOutput >= 0;

        $promptTokens = $this->int($usage, ['input_tokens', 'prompt_tokens']);
        $completionTokens = $this->int($usage, ['output_tokens', 'completion_tokens']);
        $cachedTokens = max(
            $this->int($usage, ['cached_tokens']),
            $this->int($usage, ['input_tokens_details.cached_tokens']),
            $this->int($usage, ['prompt_tokens_details.cached_tokens']),
        );

        $rawXTools = data_get($usage, 'x_tools.web_search.count')
            ?? data_get($payload, 'x_tools.web_search.count');
        $xToolsCount = null;
        if (is_int($rawXTools) && $rawXTools >= 0) {
            $xToolsCount = $rawXTools;
        } elseif (is_string($rawXTools) && preg_match('/^\d+$/', $rawXTools) === 1) {
            $xToolsCount = (int) $rawXTools;
        }

        return [$promptTokens, $completionTokens, $cachedTokens, $usageAvailable, $xToolsCount];
    }

    /**
     * @param  array<string, mixed>  $receipt
     */
    private function pending(
        string $question,
        string $model,
        array $receipt,
        string $protocolVersion,
    ): AiVisibilityResult {
        return new AiVisibilityResult(
            success: false,
            question: $question,
            provider: 'dashscope',
            model: $model,
            errorMessage: '结果未知，可手动重新执行',
            gateway: $receipt + ['status' => 'unknown', 'usage_available' => false],
            pendingReconciliation: true,
            providerRequestId: is_string($receipt['provider_request_id'] ?? null) ? $receipt['provider_request_id'] : null,
            protocolVersion: $protocolVersion,
            failureCategory: 'unknown_outcome',
        );
    }

    private function sourceUrlKey(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host'])) {
            return $url;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = (string) ($parts['path'] ?? '');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return $scheme.'://'.$host.$port.$path.$query;
    }

    private function domainOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        return mb_substr(strtolower($host), 0, 255);
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  list<string>  $keys
     */
    private function int(array $source, array $keys): int
    {
        foreach ($keys as $key) {
            $value = $source;
            foreach (explode('.', $key) as $segment) {
                if (! is_array($value) || ! array_key_exists($segment, $value)) {
                    $value = null;

                    break;
                }
                $value = $value[$segment];
            }
            if (is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
                return (int) $value;
            }
        }

        return 0;
    }
}
