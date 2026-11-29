<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiVisibilityQuestionSet extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'ai_visibility_question_sets';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    public const MAX_QUESTIONS = 20;

    public const DEFAULT_SAMPLE_COUNT = 1;

    public const MAX_SAMPLE_COUNT = 3;

    public const DEFAULT_LOCALE = 'zh-CN';

    protected $fillable = [
        'tenant_id',
        'project_id',
        'created_by',
        'updated_by',
        'name',
        'description',
        'locale',
        'current_version_id',
        'latest_version_number',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'created_by' => 'integer',
            'updated_by' => 'integer',
            'current_version_id' => 'integer',
            'latest_version_number' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(AiVisibilityQuestionSetVersion::class, 'current_version_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(AiVisibilityQuestionSetVersion::class, 'question_set_id')
            ->orderByDesc('version_number');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AiVisibilityRun::class, 'question_set_id');
    }
}
