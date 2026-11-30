<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * GEO-06：客户周期战报不可变快照模型。
 *
 * 一旦落库冻结，严禁原地更新任何字段，保证历史交付物数字与明细永不漂移。
 */
class ProjectPeriodicReport extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'project_periodic_reports';

    public const RULE_VERSION = 'geo06_v1';

    protected $fillable = [
        'tenant_id',
        'project_id',
        'created_by',
        'title',
        'period_start',
        'period_end',
        'question_set_id',
        'question_set_version_id',
        'config_version',
        'baseline_report_id',
        'rule_version',
        'snapshot_payload',
        'notes_summary',
        'notes_limitations',
        'notes_next_actions',
        'generated_at',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('客户周期战报快照已冻结，不可原地修改；请重新冻结生成新快照。');
        });
    }

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'project_id' => 'integer',
            'created_by' => 'integer',
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'question_set_id' => 'integer',
            'question_set_version_id' => 'integer',
            'baseline_report_id' => 'integer',
            'snapshot_payload' => 'array',
            'generated_at' => 'datetime',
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

    public function baselineReport(): BelongsTo
    {
        return $this->belongsTo(self::class, 'baseline_report_id');
    }

    public function questionSet(): BelongsTo
    {
        return $this->belongsTo(AiVisibilityQuestionSet::class, 'question_set_id');
    }

    public function questionSetVersion(): BelongsTo
    {
        return $this->belongsTo(AiVisibilityQuestionSetVersion::class, 'question_set_version_id');
    }
}
