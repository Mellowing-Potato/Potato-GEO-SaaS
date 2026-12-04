<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Geo\FactCards\BrandFactCardService;
use App\Support\TenantContext;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class WorkspaceKnowledgePurge
{
    private const CONFIRMATION_TTL_SECONDS = 900;

    public function __construct(private readonly KnowledgeDeletion $deletion) {}

    public static function expectedConfirmText(Tenant $tenant): string
    {
        return '清空 '.$tenant->subdomain.' 知识材料';
    }

    public function preview(Tenant $tenant, User $actor): array
    {
        $this->assertScope($tenant, $actor);
        $tenantId = (int) $tenant->id;

        $bases = KnowledgeBase::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->get(['id', 'project_id', 'status']);
        $baseProjects = $bases->pluck('project_id', 'id');

        $documents = KnowledgeDocument::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->get(['id', 'knowledge_base_id', 'project_id', 'status']);

        $affectedProjectsCount = $documents
            ->map(fn (KnowledgeDocument $doc) => $doc->project_id ?: ($baseProjects[$doc->knowledge_base_id] ?? null))
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->count();

        $affectedBasesCount = $documents
            ->pluck('knowledge_base_id')
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->count();

        $chunksCount = KnowledgeChunk::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->count();

        $confirmText = self::expectedConfirmText($tenant);
        $expiresAt = now()->getTimestamp() + self::CONFIRMATION_TTL_SECONDS;

        return [
            'workspace' => [
                'id' => $tenantId,
                'subdomain' => (string) $tenant->subdomain,
                'name' => (string) $tenant->name,
            ],
            'actor' => [
                'id' => (int) $actor->id,
                'name' => (string) ($actor->name ?: $actor->email),
                'email' => (string) ($actor->email ?? ''),
            ],
            'counts' => [
                'projects_count' => $affectedProjectsCount,
                'knowledge_bases_count' => $bases->count(),
                'affected_knowledge_bases_count' => $affectedBasesCount,
                'documents_count' => $documents->count(),
                'ready_documents_count' => $documents->where('status', 'ready')->count(),
                'processing_documents_count' => $documents->whereIn('status', ['pending', 'processing'])->count(),
                'deleting_documents_count' => $documents->where('status', 'deleting')->count(),
                'chunks_count' => $chunksCount,
                'affected_fact_cards_count' => BrandFactCardService::countKnowledgeBackedCardsForTenant($tenantId),
            ],
            'confirm_text' => $confirmText,
            'confirmation_token' => $this->issueConfirmationToken($tenantId, (int) $actor->id, $confirmText, $expiresAt),
        ];
    }

    public function execute(Tenant $tenant, User $actor, string $confirmText, string $confirmationToken): array
    {
        $this->assertScope($tenant, $actor);
        $expectedConfirm = self::expectedConfirmText($tenant);
        $normalizedConfirm = trim($confirmText);

        if ($normalizedConfirm === '' || ! hash_equals($expectedConfirm, $normalizedConfirm)) {
            throw ValidationException::withMessages([
                'confirm_text' => sprintf('请准确输入确认文本「%s」。', $expectedConfirm),
            ]);
        }

        $this->verifyConfirmationToken(
            (int) $tenant->id,
            (int) $actor->id,
            $expectedConfirm,
            trim($confirmationToken),
        );

        return $this->deletion->workspace((int) $tenant->id);
    }

    private function assertScope(Tenant $tenant, User $actor): void
    {
        abort_unless((int) $tenant->id > 0 && (int) $tenant->id === TenantContext::id(), 404);
        abort_unless((int) $actor->tenant_id === (int) $tenant->id, 403);
    }

    private function issueConfirmationToken(int $tenantId, int $actorId, string $confirmText, int $expiresAt): string
    {
        return $expiresAt.'.'.$this->signature($tenantId, $actorId, $confirmText, $expiresAt);
    }

    private function verifyConfirmationToken(int $tenantId, int $actorId, string $confirmText, string $token): void
    {
        if (! preg_match('/^([1-9][0-9]{9,12})\.([a-f0-9]{64})$/D', $token, $matches)) {
            throw ValidationException::withMessages([
                'confirmation_token' => '二次确认令牌无效，请重新打开清空确认框。',
            ]);
        }
        $expiresAt = (int) $matches[1];
        $providedMac = $matches[2];
        if ($expiresAt < now()->getTimestamp()) {
            throw ValidationException::withMessages([
                'confirmation_token' => '二次确认已过期，请重新打开清空确认框。',
            ]);
        }
        $expectedMac = $this->signature($tenantId, $actorId, $confirmText, $expiresAt);
        if (! hash_equals($expectedMac, $providedMac)) {
            throw ValidationException::withMessages([
                'confirmation_token' => '二次确认身份与当前工作区或账号不匹配，请重新打开清空确认框。',
            ]);
        }
    }

    private function signature(int $tenantId, int $actorId, string $confirmText, int $expiresAt): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new ServiceUnavailableHttpException(null, '实例密钥未就绪，无法校验二次确认令牌。');
        }

        return hash_hmac(
            'sha256',
            json_encode(['workspace-knowledge-purge-v1', $tenantId, $actorId, $confirmText, $expiresAt], JSON_THROW_ON_ERROR),
            $key,
        );
    }
}
