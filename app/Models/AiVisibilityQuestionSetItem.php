<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AiVisibilityQuestionSetItem extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'ai_visibility_question_set_items';

    public const INTENT_RESEARCH = 'research';

    public const INTENT_COMPARISON = 'comparison';

    public const INTENT_PURCHASE = 'purchase';

    public const INTENT_TIERS = [
        self::INTENT_RESEARCH,
        self::INTENT_COMPARISON,
        self::INTENT_PURCHASE,
    ];

    public const PRIORITIES = ['P0', 'P1', 'P2'];

    public const BRAND_TYPES = ['branded', 'unbranded'];

    protected $fillable = [
        'tenant_id',
        'project_id',
        'question_set_id',
        'question_set_version_id',
        'sort_order',
        'item_key',
        'question',
        'is_branded',
        'intent_tier',
        'priority',
        'source_cluster',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('固定问集版本内的题目不可原地修改；请创建新版本。');
        });
    }

    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'question_set_id' => 'integer',
            'question_set_version_id' => 'integer',
            'sort_order' => 'integer',
            'is_branded' => 'boolean',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(AiVisibilityQuestionSetVersion::class, 'question_set_version_id');
    }

    public function questionSet(): BelongsTo
    {
        return $this->belongsTo(AiVisibilityQuestionSet::class, 'question_set_id');
    }

    public function brandType(): string
    {
        return $this->is_branded ? 'branded' : 'unbranded';
    }
}
