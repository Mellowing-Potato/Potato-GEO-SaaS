<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectSiteAudit extends Model
{
    use BelongsToTenant, HasFactory;

    public const VERDICT_READY = 'ready';

    public const VERDICT_ATTENTION = 'attention';

    public const VERDICT_BLOCKED = 'blocked';

    protected $fillable = [
        'tenant_id',
        'project_id',
        'created_by',
        'requested_url',
        'final_url',
        'http_status',
        'verdict',
        'crawl_facts',
        'robots_diagnosis',
        'json_ld_diagnosis',
        'llms_txt_draft',
        'audited_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'project_id' => 'integer',
            'created_by' => 'integer',
            'http_status' => 'integer',
            'crawl_facts' => 'array',
            'robots_diagnosis' => 'array',
            'json_ld_diagnosis' => 'array',
            'llms_txt_draft' => 'array',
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
}
