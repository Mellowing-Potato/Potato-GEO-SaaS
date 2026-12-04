<?php

namespace App\Services\Geo\FactCards;

use App\Models\KnowledgeDocument;
use App\Models\Project;
use App\Models\ProjectBrandFactCard;
use App\Services\Geo\AiVisibility\AiVisibilityEntityConfigService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * GEO-05：品牌事实卡管理、证据校验、人工审批、公开脱敏导出与 R5/R6 知识库生命周期协同服务。
 */
final class BrandFactCardService
{
    public const MAX_ALIASES = 20;

    public const MAX_FORBIDDEN_CLAIMS = 20;

    public const MAX_CARDS_PER_PROJECT = 200;

    public function __construct(
        private readonly AiVisibilityEntityConfigService $entityConfigService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listForProject(Project $project): array
    {
        $this->assertTenantOwnership($project);
        $now = CarbonImmutable::now();

        $cards = ProjectBrandFactCard::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->with(['reviewer:id,name,email', 'creator:id,name,email'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        $serialized = $cards->map(fn (ProjectBrandFactCard $card) => $this->serializeCard($card, $now))->values()->all();

        $activeGroundTruth = 0;
        $draftCount = 0;
        $expiredCount = 0;
        $needsRevalidationCount = 0;
        $publicExportableCount = 0;
        $thirdPartyCount = 0;
        $selfReportedCount = 0;

        foreach ($cards as $card) {
            if ($card->isActiveGroundTruth($now)) {
                $activeGroundTruth++;
                if ($card->is_public_exportable) {
                    $publicExportableCount++;
                }
            }
            if ($card->review_status === ProjectBrandFactCard::REVIEW_DRAFT) {
                $draftCount++;
            }
            if ($card->isExpired($now)) {
                $expiredCount++;
            }
            if ($card->review_status === ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION) {
                $needsRevalidationCount++;
            }
            if ($card->evidence_tier === ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY) {
                $thirdPartyCount++;
            } elseif ($card->evidence_tier === ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED) {
                $selfReportedCount++;
            }
        }

        $documents = KnowledgeDocument::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('status', '!=', 'deleting')
            ->where(function ($query) use ($project): void {
                $query->where('project_id', $project->id)
                    ->orWhereHas('knowledgeBase', function ($kbQuery) use ($project): void {
                        $kbQuery->where('tenant_id', $project->tenant_id)
                            ->where('project_id', $project->id);
                    });
            })
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'title', 'status', 'updated_at', 'purge_epoch']);

        $entityConfig = $this->entityConfigService->resolve($project);

        return [
            'project' => [
                'id' => (int) $project->id,
                'name' => (string) $project->name,
                'brand_name' => (string) ($entityConfig['brand']['name'] ?? $project->brand_name ?? ''),
                'brand_url' => (string) ($project->brand_url ?? ''),
                'brand_aliases' => $entityConfig['brand']['aliases'] ?? [],
                'brand_domains' => $entityConfig['brand']['domains'] ?? [],
            ],
            'summary' => [
                'total_count' => $cards->count(),
                'active_ground_truth_count' => $activeGroundTruth,
                'draft_count' => $draftCount,
                'expired_count' => $expiredCount,
                'needs_revalidation_count' => $needsRevalidationCount,
                'public_exportable_count' => $publicExportableCount,
                'third_party_evidence_count' => $thirdPartyCount,
                'self_reported_evidence_count' => $selfReportedCount,
            ],
            'knowledge_documents' => $documents->map(static fn (KnowledgeDocument $doc): array => [
                'id' => (int) $doc->id,
                'title' => (string) $doc->title,
                'status' => (string) $doc->status,
                'version' => self::buildDocumentVersionSnapshot($doc),
                'updated_at' => $doc->updated_at?->toIso8601String(),
            ])->values()->all(),
            'data' => $serialized,
            'disclaimers' => [
                'evidence_boundary' => '自报证据与第三方独立证据严格分层；无证据事实卡仅可保存草稿，不参与自动判错。',
                'expiry_boundary' => '超过有效期的事实卡会自动失效，不再作为真值触发“疑似错误”。',
                'public_export_boundary' => '公开导出仅包含明确勾选「允许公开导出」且已审批未过期的卡片，绝不包含私有知识库文档标识或草稿。',
                'knowledge_lifecycle_boundary' => 'R5 更换向量模型重建保留事实卡来源 ID；单篇删除或 R6 工作区一键清空时，仅依赖被删知识文档的已审批事实卡自动降级为「待重新核验」。',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(Project $project, array $input, ?int $actorId): ProjectBrandFactCard
    {
        $this->assertTenantOwnership($project);

        $existingCount = ProjectBrandFactCard::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->count();
        if ($existingCount >= self::MAX_CARDS_PER_PROJECT) {
            throw ValidationException::withMessages([
                'subject' => sprintf('单个项目最多维护 %d 条品牌事实卡，请先归档或清理不再使用的条目。', self::MAX_CARDS_PER_PROJECT),
            ]);
        }

        $normalized = $this->normalizeCardPayload($project, $input);

        return ProjectBrandFactCard::query()->create(array_merge($normalized, [
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'created_by' => $actorId,
            'review_status' => ProjectBrandFactCard::REVIEW_DRAFT,
            'version_number' => 1,
            'reviewed_by' => null,
            'reviewed_at' => null,
        ]));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(Project $project, ProjectBrandFactCard $card, array $input): ProjectBrandFactCard
    {
        $this->assertCardBelongsToProject($project, $card);

        $merged = [
            'fact_type' => $input['fact_type'] ?? $card->fact_type,
            'subject' => $input['subject'] ?? $card->subject,
            'predicate' => $input['predicate'] ?? $card->predicate,
            'fact_value' => $input['fact_value'] ?? $card->fact_value,
            'numeric_value' => array_key_exists('numeric_value', $input) ? $input['numeric_value'] : $card->numeric_value,
            'unit' => array_key_exists('unit', $input) ? $input['unit'] : $card->unit,
            'locale' => $input['locale'] ?? $card->locale,
            'aliases' => array_key_exists('aliases', $input) ? $input['aliases'] : ($card->aliases ?? []),
            'forbidden_claims' => array_key_exists('forbidden_claims', $input) ? $input['forbidden_claims'] : ($card->forbidden_claims ?? []),
            'evidence_tier' => array_key_exists('evidence_tier', $input) ? $input['evidence_tier'] : $card->evidence_tier,
            'evidence_url' => array_key_exists('evidence_url', $input) ? $input['evidence_url'] : $card->evidence_url,
            'evidence_document_id' => array_key_exists('evidence_document_id', $input) ? $input['evidence_document_id'] : $card->evidence_document_id,
            'evidence_excerpt' => array_key_exists('evidence_excerpt', $input) ? $input['evidence_excerpt'] : $card->evidence_excerpt,
            'effective_from' => array_key_exists('effective_from', $input) ? $input['effective_from'] : $card->effective_from?->format('Y-m-d'),
            'expires_at' => array_key_exists('expires_at', $input) ? $input['expires_at'] : $card->expires_at?->format('Y-m-d'),
            'is_public_exportable' => array_key_exists('is_public_exportable', $input) ? $input['is_public_exportable'] : $card->is_public_exportable,
        ];

        $normalized = $this->normalizeCardPayload($project, $merged, $card);

        $substantiveChanged = $this->hasSubstantiveChange($card, $normalized);
        $nextVersion = $substantiveChanged ? ((int) $card->version_number + 1) : (int) $card->version_number;

        $nextStatus = $card->review_status;
        $hasEvidence = $normalized['evidence_tier'] !== ProjectBrandFactCard::EVIDENCE_TIER_NONE
            && ($normalized['evidence_url'] !== null || $normalized['evidence_document_id'] !== null);
        if (! $hasEvidence && in_array($nextStatus, [
            ProjectBrandFactCard::REVIEW_APPROVED,
            ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION,
        ], true)) {
            $nextStatus = ProjectBrandFactCard::REVIEW_DRAFT;
        }

        $card->fill(array_merge($normalized, [
            'version_number' => $nextVersion,
            'review_status' => $nextStatus,
        ]));
        $card->save();

        return $card->fresh(['reviewer:id,name,email', 'creator:id,name,email']);
    }

    public function review(
        Project $project,
        ProjectBrandFactCard $card,
        string $action,
        int $reviewerId,
    ): ProjectBrandFactCard {
        $this->assertCardBelongsToProject($project, $card);
        $now = CarbonImmutable::now();

        if ($action === 'approve') {
            if ($card->evidence_document_id !== null) {
                $stillAlive = KnowledgeDocument::withoutGlobalScopes()
                    ->where('tenant_id', $project->tenant_id)
                    ->where('id', $card->evidence_document_id)
                    ->where('status', '!=', 'deleting')
                    ->exists();
                if (! $stillAlive) {
                    $card->update([
                        'evidence_document_id' => null,
                        'evidence_source_status' => ProjectBrandFactCard::SOURCE_STATUS_DELETED,
                        'review_status' => ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION,
                    ]);
                    throw ValidationException::withMessages([
                        'evidence_document_id' => '关联的知识库文档已不存在，请重新绑定有效证据后再审批。',
                    ]);
                }
            }

            if (! $card->hasValidEvidence()) {
                throw ValidationException::withMessages([
                    'evidence' => '无有效证据的事实卡仅可保存草稿，请先填写公开证据 URL 或绑定本项目知识库文档并选择证据层级后再审批。',
                ]);
            }

            if ($card->isExpired($now)) {
                throw ValidationException::withMessages([
                    'expires_at' => '该事实卡已过有效期，请先更新有效期后再审批生效。',
                ]);
            }

            $card->update([
                'review_status' => ProjectBrandFactCard::REVIEW_APPROVED,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => $now,
            ]);
        } elseif ($action === 'archive') {
            $card->update([
                'review_status' => ProjectBrandFactCard::REVIEW_ARCHIVED,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => $now,
            ]);
        } elseif ($action === 'reopen_draft') {
            $card->update([
                'review_status' => ProjectBrandFactCard::REVIEW_DRAFT,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => $now,
            ]);
        } else {
            throw ValidationException::withMessages([
                'action' => '不支持的审核动作，仅支持 approve / archive / reopen_draft。',
            ]);
        }

        return $card->fresh(['reviewer:id,name,email', 'creator:id,name,email']);
    }

    public function delete(Project $project, ProjectBrandFactCard $card): void
    {
        $this->assertCardBelongsToProject($project, $card);
        $card->delete();
    }

    /**
     * 公开脱敏导出：严格仅包含 is_public_exportable=true 且已审批未过期卡片的公开字段。
     *
     * @return array{content: string, content_type: string, filename: string, exported_count: int}
     */
    public function exportPublic(Project $project, string $format): array
    {
        $this->assertTenantOwnership($project);
        $now = CarbonImmutable::now();

        $cards = ProjectBrandFactCard::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('is_public_exportable', true)
            ->where('review_status', ProjectBrandFactCard::REVIEW_APPROVED)
            ->orderBy('fact_type')
            ->orderBy('id')
            ->get()
            ->filter(fn (ProjectBrandFactCard $card): bool => $card->isActiveGroundTruth($now))
            ->values();

        $publicItems = $cards->map(static function (ProjectBrandFactCard $card): array {
            return [
                'fact_id' => (int) $card->id,
                'version' => (int) $card->version_number,
                'fact_type' => (string) $card->fact_type,
                'subject' => (string) $card->subject,
                'predicate' => (string) $card->predicate,
                'value' => (string) $card->fact_value,
                'numeric_value' => $card->numeric_value,
                'unit' => $card->unit,
                'locale' => (string) $card->locale,
                'aliases' => array_values($card->aliases ?? []),
                'evidence_tier' => (string) $card->evidence_tier,
                'evidence_url' => $card->evidence_url,
                'effective_from' => $card->effective_from?->format('Y-m-d'),
                'expires_at' => $card->expires_at?->format('Y-m-d'),
            ];
        })->all();

        $payload = [
            'schema_version' => 'geo05_public_facts_v1',
            'exported_at' => $now->toIso8601String(),
            'project_name' => (string) $project->name,
            'brand_name' => (string) ($project->brand_name ?? ''),
            'exported_count' => count($publicItems),
            'disclaimer' => '本文件仅包含维护者明确标记为可公开且经审批未过期的品牌事实卡，不含私有知识库文档、草稿或内部审核记录，不代表任何搜索引擎或大模型官方认可。',
            'facts' => $publicItems,
        ];

        $dateTag = $now->format('Ymd');
        if ($format === 'markdown') {
            $lines = [
                '# 品牌事实卡（可公开字段导出）',
                '',
                '- 项目：'.$payload['project_name'],
                '- 品牌：'.($payload['brand_name'] !== '' ? $payload['brand_name'] : '—'),
                '- 导出时间：'.$payload['exported_at'],
                '- 导出条数：'.count($publicItems),
                '',
                '> '.$payload['disclaimer'],
                '',
            ];
            if ($publicItems === []) {
                $lines[] = '_当前项目暂无同时满足「已审批、未过期、允许公开导出」条件的品牌事实卡。_';
            } else {
                $lines[] = '| 编号 | 版本 | 类型 | 主语 | 谓语 | 事实值 | 单位 | 证据层级 | 公开证据链接 | 有效期截止 |';
                $lines[] = '| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |';
                foreach ($publicItems as $item) {
                    $tierLabel = $item['evidence_tier'] === ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY ? '第三方独立证据' : '品牌自报证据';
                    $cells = [
                        '#'.$item['fact_id'],
                        'v'.$item['version'],
                        self::factTypeLabel($item['fact_type']),
                        $item['subject'],
                        $item['predicate'],
                        $item['value'],
                        $item['unit'] ?? '—',
                        $tierLabel,
                        $item['evidence_url'] ?? '—',
                        $item['expires_at'] ?? '长期有效',
                    ];
                    $escaped = array_map(static fn ($v) => str_replace(['|', "\r", "\n"], ['\|', ' ', ' '], (string) $v), $cells);
                    $lines[] = '| '.implode(' | ', $escaped).' |';
                }
            }

            return [
                'content' => implode("\n", $lines)."\n",
                'content_type' => 'text/markdown; charset=UTF-8',
                'filename' => sprintf('brand-fact-cards-project-%d-%s.md', $project->id, $dateTag),
                'exported_count' => count($publicItems),
            ];
        }

        return [
            'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n",
            'content_type' => 'application/json; charset=UTF-8',
            'filename' => sprintf('brand-fact-cards-project-%d-%s.json', $project->id, $dateTag),
            'exported_count' => count($publicItems),
        ];
    }

    /**
     * 在单篇知识文档删除、知识库删除或 R6 工作区一键清空时同步处置衍生事实卡：
     * - 解除实时 evidence_document_id（保留标题与版本快照供追溯）；
     * - 标记 evidence_source_status；
     * - 若该卡无独立公开 evidence_url 且原为 approved，自动降级为 needs_revalidation。
     *
     * @param  list<int>  $documentIds
     * @return int 受影响的事实卡数量
     */
    public static function detachDeletedKnowledgeDocuments(
        int $tenantId,
        array $documentIds,
        string $sourceStatus = ProjectBrandFactCard::SOURCE_STATUS_DELETED,
    ): int {
        if ($tenantId <= 0 || $documentIds === [] || ! Schema::hasTable('project_brand_fact_cards')) {
            return 0;
        }

        $cards = ProjectBrandFactCard::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('evidence_document_id', $documentIds)
            ->get();

        $affected = 0;
        foreach ($cards as $card) {
            $updates = [
                'evidence_document_id' => null,
                'evidence_source_status' => $sourceStatus,
            ];
            if (! $card->hasEvidenceUrl() && $card->review_status === ProjectBrandFactCard::REVIEW_APPROVED) {
                $updates['review_status'] = ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION;
            }
            $card->update($updates);
            $affected++;
        }

        return $affected;
    }

    public static function countKnowledgeBackedCardsForTenant(int $tenantId): int
    {
        if ($tenantId <= 0 || ! Schema::hasTable('project_brand_fact_cards')) {
            return 0;
        }

        return ProjectBrandFactCard::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNotNull('evidence_document_id')
            ->count();
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeCard(ProjectBrandFactCard $card, ?CarbonImmutable $now = null): array
    {
        $clock = $now ?? CarbonImmutable::now();
        $expired = $card->isExpired($clock);
        $notYetEffective = $card->isNotYetEffective($clock);
        $hasValidEvidence = $card->hasValidEvidence();
        $isActive = $card->isActiveGroundTruth($clock);

        $effectiveState = 'draft';
        if ($card->review_status === ProjectBrandFactCard::REVIEW_ARCHIVED) {
            $effectiveState = 'archived';
        } elseif ($card->review_status === ProjectBrandFactCard::REVIEW_NEEDS_REVALIDATION) {
            $effectiveState = 'needs_revalidation';
        } elseif ($card->review_status === ProjectBrandFactCard::REVIEW_APPROVED) {
            if ($expired) {
                $effectiveState = 'expired';
            } elseif ($notYetEffective) {
                $effectiveState = 'scheduled';
            } elseif (! $hasValidEvidence) {
                $effectiveState = 'needs_revalidation';
            } else {
                $effectiveState = 'active';
            }
        } elseif ($expired) {
            $effectiveState = 'expired_draft';
        }

        return [
            'id' => (int) $card->id,
            'project_id' => (int) $card->project_id,
            'fact_type' => (string) $card->fact_type,
            'fact_type_label' => self::factTypeLabel((string) $card->fact_type),
            'subject' => (string) $card->subject,
            'predicate' => (string) $card->predicate,
            'fact_value' => (string) $card->fact_value,
            'numeric_value' => $card->numeric_value,
            'unit' => $card->unit,
            'locale' => (string) $card->locale,
            'aliases' => array_values($card->aliases ?? []),
            'forbidden_claims' => array_values($card->forbidden_claims ?? []),
            'evidence_tier' => (string) $card->evidence_tier,
            'evidence_tier_label' => self::evidenceTierLabel((string) $card->evidence_tier),
            'evidence_url' => $card->evidence_url,
            'evidence_document_id' => $card->evidence_document_id,
            'evidence_document_title' => $card->evidence_document_title,
            'evidence_document_version' => $card->evidence_document_version,
            'evidence_excerpt' => $card->evidence_excerpt,
            'evidence_source_status' => (string) $card->evidence_source_status,
            'has_valid_evidence' => $hasValidEvidence,
            'effective_from' => $card->effective_from?->format('Y-m-d'),
            'expires_at' => $card->expires_at?->format('Y-m-d'),
            'is_expired' => $expired,
            'is_not_yet_effective' => $notYetEffective,
            'is_active_ground_truth' => $isActive,
            'effective_state' => $effectiveState,
            'review_status' => (string) $card->review_status,
            'version_number' => (int) $card->version_number,
            'is_public_exportable' => (bool) $card->is_public_exportable,
            'reviewed_by' => $card->reviewed_by,
            'reviewer_name' => $card->reviewer ? (string) ($card->reviewer->name ?: $card->reviewer->email) : null,
            'reviewed_at' => $card->reviewed_at?->toIso8601String(),
            'created_at' => $card->created_at?->toIso8601String(),
            'updated_at' => $card->updated_at?->toIso8601String(),
        ];
    }

    public static function buildDocumentVersionSnapshot(KnowledgeDocument $doc): string
    {
        $ts = $doc->updated_at?->utc()->format('YmdHis') ?? '0';

        return sprintf('doc#%d@%s|e%d', (int) $doc->id, $ts, (int) ($doc->purge_epoch ?? 0));
    }

    public static function factTypeLabel(string $type): string
    {
        return match ($type) {
            'brand_identity' => '品牌身份',
            'official_website' => '官网与域名',
            'product_scope' => '产品范围',
            'pricing' => '价格与收费',
            'qualification' => '资质与认证',
            'target_audience' => '适用对象',
            'metric_claim' => '关键参数',
            default => '自定义事实',
        };
    }

    public static function evidenceTierLabel(string $tier): string
    {
        return match ($tier) {
            ProjectBrandFactCard::EVIDENCE_TIER_THIRD_PARTY => '第三方独立证据',
            ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED => '品牌自报证据',
            default => '无证据（仅草稿）',
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizeCardPayload(
        Project $project,
        array $input,
        ?ProjectBrandFactCard $existing = null,
    ): array {
        $factType = trim((string) ($input['fact_type'] ?? 'custom'));
        if (! in_array($factType, ProjectBrandFactCard::FACT_TYPES, true)) {
            throw ValidationException::withMessages(['fact_type' => '不支持的事实类型。']);
        }

        $subject = trim((string) ($input['subject'] ?? ''));
        $predicate = trim((string) ($input['predicate'] ?? ''));
        $factValue = trim((string) ($input['fact_value'] ?? ''));
        if ($subject === '') {
            throw ValidationException::withMessages(['subject' => '事实主语不能为空。']);
        }
        if ($predicate === '') {
            throw ValidationException::withMessages(['predicate' => '事实谓语/属性不能为空。']);
        }
        if ($factValue === '') {
            throw ValidationException::withMessages(['fact_value' => '事实值不能为空。']);
        }

        $numericValue = null;
        if (isset($input['numeric_value']) && $input['numeric_value'] !== '' && $input['numeric_value'] !== null) {
            if (! is_numeric($input['numeric_value'])) {
                throw ValidationException::withMessages(['numeric_value' => '数值字段必须为有效数字。']);
            }
            $numericValue = round((float) $input['numeric_value'], 4);
        }

        $unit = isset($input['unit']) ? trim((string) $input['unit']) : null;
        if ($unit === '') {
            $unit = null;
        }

        $locale = trim((string) ($input['locale'] ?? 'zh-CN'));
        if ($locale === '') {
            $locale = 'zh-CN';
        }

        $aliases = $this->normalizeStringList($input['aliases'] ?? [], self::MAX_ALIASES, 120);
        $forbiddenClaims = $this->normalizeStringList($input['forbidden_claims'] ?? [], self::MAX_FORBIDDEN_CLAIMS, 200);

        $evidenceUrl = $this->normalizeHttpUrl(
            isset($input['evidence_url']) ? (string) $input['evidence_url'] : null,
            'evidence_url',
        );

        $rawDocId = $input['evidence_document_id'] ?? null;
        $docId = ($rawDocId !== null && $rawDocId !== '') ? (int) $rawDocId : null;
        $docTitle = null;
        $docVersion = null;
        $sourceStatus = ProjectBrandFactCard::SOURCE_STATUS_INTACT;

        if ($docId !== null && $docId > 0) {
            $doc = $this->resolveProjectKnowledgeDocument($project, $docId);
            $docId = (int) $doc->id;
            $docTitle = (string) $doc->title;
            $docVersion = self::buildDocumentVersionSnapshot($doc);
            $sourceStatus = ProjectBrandFactCard::SOURCE_STATUS_INTACT;
        } else {
            $docId = null;
            if ($existing !== null && $existing->evidence_document_id === null && $existing->evidence_source_status !== ProjectBrandFactCard::SOURCE_STATUS_INTACT) {
                $docTitle = $existing->evidence_document_title;
                $docVersion = $existing->evidence_document_version;
                $sourceStatus = $existing->evidence_source_status;
            }
        }

        $hasAnyEvidence = $evidenceUrl !== null || $docId !== null;
        $rawTier = isset($input['evidence_tier']) ? trim((string) $input['evidence_tier']) : '';
        if ($rawTier === '') {
            $evidenceTier = $hasAnyEvidence
                ? ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED
                : ProjectBrandFactCard::EVIDENCE_TIER_NONE;
        } elseif (! in_array($rawTier, ProjectBrandFactCard::EVIDENCE_TIERS, true)) {
            throw ValidationException::withMessages(['evidence_tier' => '证据层级仅支持 self_reported / third_party / none。']);
        } elseif ($rawTier !== ProjectBrandFactCard::EVIDENCE_TIER_NONE && ! $hasAnyEvidence) {
            throw ValidationException::withMessages([
                'evidence_tier' => '选择自报或第三方证据时，请至少提供公开证据 URL 或绑定本项目知识库文档；暂无证据请以无证据草稿保存。',
            ]);
        } else {
            $evidenceTier = $rawTier === ProjectBrandFactCard::EVIDENCE_TIER_NONE && $hasAnyEvidence
                ? ProjectBrandFactCard::EVIDENCE_TIER_SELF_REPORTED
                : $rawTier;
        }

        $evidenceExcerpt = isset($input['evidence_excerpt']) ? trim((string) $input['evidence_excerpt']) : null;
        if ($evidenceExcerpt === '') {
            $evidenceExcerpt = null;
        }

        $effectiveFrom = isset($input['effective_from']) && trim((string) $input['effective_from']) !== ''
            ? trim((string) $input['effective_from'])
            : null;
        $expiresAt = isset($input['expires_at']) && trim((string) $input['expires_at']) !== ''
            ? trim((string) $input['expires_at'])
            : null;
        if ($effectiveFrom !== null && $expiresAt !== null && $expiresAt < $effectiveFrom) {
            throw ValidationException::withMessages([
                'expires_at' => '有效期截止日期不能早于生效日期。',
            ]);
        }

        return [
            'fact_type' => $factType,
            'subject' => $subject,
            'predicate' => $predicate,
            'fact_value' => $factValue,
            'numeric_value' => $numericValue,
            'unit' => $unit,
            'locale' => $locale,
            'aliases' => $aliases,
            'forbidden_claims' => $forbiddenClaims,
            'evidence_tier' => $evidenceTier,
            'evidence_url' => $evidenceUrl,
            'evidence_document_id' => $docId,
            'evidence_document_title' => $docTitle,
            'evidence_document_version' => $docVersion,
            'evidence_excerpt' => $evidenceExcerpt,
            'evidence_source_status' => $sourceStatus,
            'effective_from' => $effectiveFrom,
            'expires_at' => $expiresAt,
            'is_public_exportable' => (bool) ($input['is_public_exportable'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function hasSubstantiveChange(ProjectBrandFactCard $card, array $normalized): bool
    {
        return $card->fact_type !== $normalized['fact_type']
            || $card->subject !== $normalized['subject']
            || $card->predicate !== $normalized['predicate']
            || $card->fact_value !== $normalized['fact_value']
            || $card->numeric_value !== $normalized['numeric_value']
            || $card->unit !== $normalized['unit']
            || ($card->aliases ?? []) !== $normalized['aliases']
            || ($card->forbidden_claims ?? []) !== $normalized['forbidden_claims']
            || $card->evidence_tier !== $normalized['evidence_tier']
            || $card->evidence_url !== $normalized['evidence_url']
            || $card->evidence_document_id !== $normalized['evidence_document_id']
            || $card->effective_from?->format('Y-m-d') !== $normalized['effective_from']
            || $card->expires_at?->format('Y-m-d') !== $normalized['expires_at'];
    }

    private function resolveProjectKnowledgeDocument(Project $project, int $documentId): KnowledgeDocument
    {
        $doc = KnowledgeDocument::withoutGlobalScopes()
            ->with('knowledgeBase:id,tenant_id,project_id')
            ->where('tenant_id', $project->tenant_id)
            ->where('id', $documentId)
            ->where('status', '!=', 'deleting')
            ->first();

        if (! $doc) {
            throw ValidationException::withMessages([
                'evidence_document_id' => '所选知识库文档不存在或已删除。',
            ]);
        }

        $docProjectId = $doc->project_id ?: $doc->knowledgeBase?->project_id;
        if ((int) $docProjectId !== (int) $project->id) {
            throw ValidationException::withMessages([
                'evidence_document_id' => '仅允许绑定当前项目归属的知识库文档，不可跨项目引用。',
            ]);
        }

        return $doc;
    }

    private function normalizeHttpUrl(?string $raw, string $field): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F\s]/', $trimmed) === 1) {
            throw ValidationException::withMessages([$field => '证据链接不能包含空格或控制字符。']);
        }
        $parts = parse_url($trimmed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw ValidationException::withMessages([$field => '证据链接必须是有效的公开 http(s) URL，且不能包含内嵌凭据。']);
        }

        return $trimmed;
    }

    /**
     * @param  mixed  $raw
     * @return list<string>
     */
    private function normalizeStringList(mixed $raw, int $maxItems, int $maxLength): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[\r\n,，]+/u', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }

        $seen = [];
        $result = [];
        foreach ($raw as $entry) {
            $text = trim((string) $entry);
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text, 'UTF-8') > $maxLength) {
                $text = mb_substr($text, 0, $maxLength, 'UTF-8');
            }
            $folded = mb_strtolower($text, 'UTF-8');
            if (isset($seen[$folded])) {
                continue;
            }
            $seen[$folded] = true;
            $result[] = $text;
            if (count($result) >= $maxItems) {
                break;
            }
        }

        return $result;
    }

    private function assertTenantOwnership(Project $project): void
    {
        $tenantId = TenantContext::id();
        if ($tenantId !== null && (int) $project->tenant_id !== (int) $tenantId) {
            abort(404);
        }
    }

    private function assertCardBelongsToProject(Project $project, ProjectBrandFactCard $card): void
    {
        $this->assertTenantOwnership($project);
        if ((int) $card->tenant_id !== (int) $project->tenant_id || (int) $card->project_id !== (int) $project->id) {
            abort(404);
        }
    }
}
