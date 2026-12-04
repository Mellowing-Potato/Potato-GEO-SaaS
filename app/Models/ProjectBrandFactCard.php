<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * GEO-05：项目级品牌事实卡模型。
 *
 * 边界：
 * - 自报证据（self_reported）与第三方独立证据（third_party）严格分层；
 * - 无证据项（evidence_tier=none）仅可保存草稿，绝不参与自动判错；
 * - 已过期事实（expires_at < today）自动失去真值效力，不继续作为判错基准；
 * - 公开导出仅允许 is_public_exportable=true 且已审批未过期卡片，绝不泄出私有知识文档信息。
 */
class ProjectBrandFactCard extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'project_brand_fact_cards';

    public const FACT_TYPES = [
        'brand_identity',
        'official_website',
        'product_scope',
        'pricing',
        'qualification',
        'target_audience',
        'metric_claim',
        'custom',
    ];

    public const EVIDENCE_TIER_NONE = 'none';

    public const EVIDENCE_TIER_SELF_REPORTED = 'self_reported';

    public const EVIDENCE_TIER_THIRD_PARTY = 'third_party';

    public const EVIDENCE_TIERS = [
        self::EVIDENCE_TIER_NONE,
        self::EVIDENCE_TIER_SELF_REPORTED,
        self::EVIDENCE_TIER_THIRD_PARTY,
    ];

    public const SOURCE_STATUS_INTACT = 'intact';

    public const SOURCE_STATUS_DELETED = 'source_deleted';

    public const SOURCE_STATUS_WORKSPACE_PURGED = 'workspace_purged';

    public const REVIEW_DRAFT = 'draft';

    public const REVIEW_APPROVED = 'approved';

    public const REVIEW_NEEDS_REVALIDATION = 'needs_revalidation';

    public const REVIEW_ARCHIVED = 'archived';

    public const REVIEW_STATUSES = [
        self::REVIEW_DRAFT,
        self::REVIEW_APPROVED,
        self::REVIEW_NEEDS_REVALIDATION,
        self::REVIEW_ARCHIVED,
    ];

    protected $fillable = [
        'tenant_id',
        'project_id',
        'created_by',
        'fact_type',
        'subject',
        'predicate',
        'fact_value',
        'numeric_value',
        'unit',
        'locale',
        'aliases',
        'forbidden_claims',
        'evidence_tier',
        'evidence_url',
        'evidence_document_id',
        'evidence_document_title',
        'evidence_document_version',
        'evidence_excerpt',
        'evidence_source_status',
        'effective_from',
        'expires_at',
        'review_status',
        'version_number',
        'reviewed_by',
        'reviewed_at',
        'is_public_exportable',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'project_id' => 'integer',
            'created_by' => 'integer',
            'numeric_value' => 'float',
            'aliases' => 'array',
            'forbidden_claims' => 'array',
            'evidence_document_id' => 'integer',
            'effective_from' => 'date:Y-m-d',
            'expires_at' => 'date:Y-m-d',
            'version_number' => 'integer',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
            'is_public_exportable' => 'boolean',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function evidenceDocument(): BelongsTo
    {
        return $this->belongsTo(KnowledgeDocument::class, 'evidence_document_id');
    }

    public function conflicts(): HasMany
    {
        return $this->hasMany(ProjectFactConflict::class, 'fact_card_id');
    }

    public function hasEvidenceUrl(): bool
    {
        return is_string($this->evidence_url) && trim($this->evidence_url) !== '';
    }

    public function hasLiveKnowledgeDocument(): bool
    {
        return $this->evidence_document_id !== null
            && (int) $this->evidence_document_id > 0
            && $this->evidence_source_status === self::SOURCE_STATUS_INTACT;
    }

    public function hasValidEvidence(): bool
    {
        if ($this->evidence_tier === self::EVIDENCE_TIER_NONE) {
            return false;
        }

        return $this->hasEvidenceUrl() || $this->hasLiveKnowledgeDocument();
    }

    public function isExpired(?CarbonInterface $at = null): bool
    {
        if ($this->expires_at === null) {
            return false;
        }
        $today = ($at ?? now())->startOfDay();

        return $this->expires_at->startOfDay()->lt($today);
    }

    public function isNotYetEffective(?CarbonInterface $at = null): bool
    {
        if ($this->effective_from === null) {
            return false;
        }
        $today = ($at ?? now())->startOfDay();

        return $this->effective_from->startOfDay()->gt($today);
    }

    public function isActiveGroundTruth(?CarbonInterface $at = null): bool
    {
        return $this->review_status === self::REVIEW_APPROVED
            && $this->hasValidEvidence()
            && ! $this->isExpired($at)
            && ! $this->isNotYetEffective($at);
    }
}
