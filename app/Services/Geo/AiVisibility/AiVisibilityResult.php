<?php

namespace App\Services\Geo\AiVisibility;

/**
 * 一次联网搜索提问的统一归一化结果契约（支持火山方舟、阿里云百炼、OpenAI Responses API）。
 *
 * 严格分离检索参考（sources / retrieval_sources）与正文结构化引文（answerCitations），
 * 并保留 searchPerformed、usage、providerRequestId、protocolVersion、pendingReconciliation 与 failureCategory。
 */
final readonly class AiVisibilityResult
{
    /**
     * @param  list<AiVisibilitySourceData>  $sources  检索参考列表
     * @param  list<string>  $searchQueries  本次实际搜索过的词（web_search_call.action.query）
     * @param  list<array<string, mixed>>  $answerCitations  正文内联引文锚点（与检索参考严格分离）
     * @param  array<string, mixed>  $usage  归一化用量详情（含 x_tools 等扩展工具统计）
     */
    public function __construct(
        public bool $success,
        public string $question,
        public string $provider,
        public string $model,
        public ?string $answerText = null,
        public array $sources = [],
        public array $searchQueries = [],
        public int $promptTokens = 0,
        public int $completionTokens = 0,
        public int $cachedTokens = 0,
        public int $searchCallCount = 0,
        public bool $searchCountEstimated = false,
        public float $durationSeconds = 0.0,
        public ?string $errorMessage = null,
        /** 上游返回 status（如 completed）；仅诊断用 */
        public ?string $finishReason = null,
        public array $gateway = [],
        public bool $pendingReconciliation = false,
        public ?bool $searchPerformed = null,
        public array $answerCitations = [],
        public array $usage = [],
        public ?string $providerRequestId = null,
        public string $protocolVersion = 'responses_v1',
        public ?string $failureCategory = null,
        public bool $structuredCitationsSupported = false,
    ) {}

    public function isSearchPerformed(): bool
    {
        if ($this->searchPerformed !== null) {
            return $this->searchPerformed;
        }

        return $this->searchCallCount > 0 || $this->searchQueries !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toContractArray(): array
    {
        return [
            'success' => $this->success,
            'question' => $this->question,
            'provider' => $this->provider,
            'model' => $this->model,
            'answer_text' => $this->answerText,
            'search_performed' => $this->isSearchPerformed(),
            'sources' => array_map(
                static fn (AiVisibilitySourceData $source): array => $source->toRow(),
                $this->sources,
            ),
            'answer_citations' => $this->answerCitations,
            'search_queries' => $this->searchQueries,
            'usage' => $this->usage !== [] ? $this->usage : [
                'input_tokens' => $this->promptTokens,
                'output_tokens' => $this->completionTokens,
                'cached_tokens' => $this->cachedTokens,
                'total_tokens' => $this->promptTokens + $this->completionTokens,
                'search_call_count' => $this->searchCallCount,
            ],
            'provider_request_id' => $this->providerRequestId ?? ($this->gateway['provider_request_id'] ?? null),
            'protocol_version' => $this->protocolVersion,
            'pendingReconciliation' => $this->pendingReconciliation,
            'failure_category' => $this->failureCategory,
            'structured_citations_supported' => $this->structuredCitationsSupported,
        ];
    }

    public static function failure(
        string $question,
        string $provider,
        string $model,
        string $error,
        ?string $failureCategory = 'provider_rejected',
        string $protocolVersion = 'responses_v1',
    ): self {
        return new self(
            success: false,
            question: $question,
            provider: $provider,
            model: $model,
            errorMessage: $error,
            searchPerformed: false,
            protocolVersion: $protocolVersion,
            failureCategory: $failureCategory,
        );
    }

    public static function pending(
        string $question,
        string $provider,
        string $model,
        string $error,
        string $protocolVersion = 'responses_v1',
        ?string $providerRequestId = null,
    ): self {
        return new self(
            success: false,
            question: $question,
            provider: $provider,
            model: $model,
            errorMessage: $error,
            pendingReconciliation: true,
            providerRequestId: $providerRequestId,
            protocolVersion: $protocolVersion,
            failureCategory: 'unknown_outcome',
        );
    }
}
