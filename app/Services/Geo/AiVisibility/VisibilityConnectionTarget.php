<?php

namespace App\Services\Geo\AiVisibility;

/**
 * 已校验并完成身份锁定的单次监测连接运行时目标。
 * 私有持有解密后的 API Key，并在调试导出中强制脱敏，防止异常栈泄漏凭据。
 */
final readonly class VisibilityConnectionTarget
{
    public function __construct(
        public int $tenantId,
        public string $connectionKey,
        public ?int $visibilityConnectionId,
        public string $provider,
        public string $label,
        public string $baseUrl,
        public string $model,
        private string $apiKey,
        public string $credentialFingerprint,
        public string $locale = 'zh-CN',
        public ?string $region = null,
        public string $protocolVersion = 'responses_v1',
        public ?int $revision = null,
    ) {}

    public function apiKey(): string
    {
        return $this->apiKey;
    }

    public function responsesEndpoint(): string
    {
        return rtrim($this->baseUrl, '/').'/responses';
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'tenantId' => $this->tenantId,
            'connectionKey' => $this->connectionKey,
            'visibilityConnectionId' => $this->visibilityConnectionId,
            'provider' => $this->provider,
            'label' => $this->label,
            'baseUrl' => $this->baseUrl,
            'model' => $this->model,
            'apiKey' => '[redacted]',
            'credentialFingerprint' => $this->credentialFingerprint,
            'locale' => $this->locale,
            'region' => $this->region,
            'protocolVersion' => $this->protocolVersion,
            'revision' => $this->revision,
        ];
    }
}
