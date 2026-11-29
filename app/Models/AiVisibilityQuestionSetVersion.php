<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class AiVisibilityQuestionSetVersion extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'ai_visibility_question_set_versions';

    protected $fillable = [
        'tenant_id',
        'project_id',
        'question_set_id',
        'version_number',
        'locale',
        'question_count',
        'branded_count',
        'unbranded_count',
        'content_hash',
        'change_summary',
        'created_by',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('固定问集版本已冻结，不可原地修改；请创建新版本。');
        });
    }

    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'question_set_id' => 'integer',
            'version_number' => 'integer',
            'question_count' => 'integer',
            'branded_count' => 'integer',
            'unbranded_count' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function questionSet(): BelongsTo
    {
        return $this->belongsTo(AiVisibilityQuestionSet::class, 'question_set_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(AiVisibilityQuestionSetItem::class, 'question_set_version_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AiVisibilityRun::class, 'question_set_version_id');
    }
}
