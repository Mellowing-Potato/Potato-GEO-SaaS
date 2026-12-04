<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * GEO-05：品牌幻觉确定性核查批次不可变快照。
 */
class ProjectFactAuditRun extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'project_fact_audit_runs';

    public const AUDIT_MODE_DETERMINISTIC = 'deterministic_rules';

    public const RULE_VERSION = 'geo05_rules_v1';

    protected $fillable = [
        'tenant_id',
        'project_id',
        'created_by',
        'audit_mode',
        'rule_version',
        'question_set_id',
        'question_set_version_id',
        'config_version',
        'batch_id',
        'engine_key',
        'checked_runs_count',
        'skipped_runs_count',
        'active_facts_count',
        'expired_or_unapproved_facts_count',
        'suspected_conflict_count',
        'needs_verification_count',
        'not_mentioned_count',
        'consistent_count',
        'facts_snapshot',
        'summary_payload',
        'audited_at',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('品牌幻觉核查批次快照已冻结，不可原地修改；请重新发起新的核查批次。');
        });
    }

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'project_id' => 'integer',
            'created_by' => 'integer',
            'question_set_id' => 'integer',
            'question_set_version_id' => 'integer',
            'checked_runs_count' => 'integer',
            'skipped_runs_count' => 'integer',
            'active_facts_count' => 'integer',
            'expired_or_unapproved_facts_count' => 'integer',
            'suspected_conflict_count' => 'integer',
            'needs_verification_count' => 'integer',
            'not_mentioned_count' => 'integer',
            'consistent_count' => 'integer',
            'facts_snapshot' => 'array',
            'summary_payload' => 'array',
            'audited_at' => 'datetime',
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

    public function conflicts(): HasMany
    {
        return $this->hasMany(ProjectFactConflict::class, 'audit_run_id');
    }
}
