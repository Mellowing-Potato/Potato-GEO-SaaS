<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * GEO-05：幻觉冲突与核查明细卡（最终由人工复核确认）。
 */
class ProjectFactConflict extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'project_fact_conflicts';

    public const VERDICT_SUSPECTED_ERROR = 'suspected_error';

    public const VERDICT_NEEDS_VERIFICATION = 'needs_verification';

    public const VERDICT_NOT_MENTIONED = 'not_mentioned';

    public const VERDICT_CONSISTENT = 'consistent';

    public const VERDICTS = [
        self::VERDICT_SUSPECTED_ERROR,
        self::VERDICT_NEEDS_VERIFICATION,
        self::VERDICT_NOT_MENTIONED,
        self::VERDICT_CONSISTENT,
    ];

    public const HUMAN_PENDING = 'pending_review';

    public const HUMAN_CONFIRMED = 'confirmed_hallucination';

    public const HUMAN_FALSE_POSITIVE = 'false_positive';

    public const HUMAN_FACT_OUTDATED = 'fact_outdated';

    public const HUMAN_RESOLVED = 'resolved';

    public const HUMAN_STATUSES = [
        self::HUMAN_PENDING,
        self::HUMAN_CONFIRMED,
        self::HUMAN_FALSE_POSITIVE,
        self::HUMAN_FACT_OUTDATED,
        self::HUMAN_RESOLVED,
    ];

    protected $fillable = [
        'tenant_id',
        'project_id',
        'audit_run_id',
        'fact_card_id',
        'fact_version_number',
        'visibility_run_id',
        'verdict',
        'rule_code',
        'confidence_level',
        'answer_excerpt',
        'observed_claim',
        'expected_fact_snapshot',
        'remediation_target_url',
        'remediation_suggestion',
        'human_status',
        'human_note',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'project_id' => 'integer',
            'audit_run_id' => 'integer',
            'fact_card_id' => 'integer',
            'fact_version_number' => 'integer',
            'visibility_run_id' => 'integer',
            'expected_fact_snapshot' => 'array',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function auditRun(): BelongsTo
    {
        return $this->belongsTo(ProjectFactAuditRun::class, 'audit_run_id');
    }

    public function factCard(): BelongsTo
    {
        return $this->belongsTo(ProjectBrandFactCard::class, 'fact_card_id');
    }

    public function visibilityRun(): BelongsTo
    {
        return $this->belongsTo(AiVisibilityRun::class, 'visibility_run_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
