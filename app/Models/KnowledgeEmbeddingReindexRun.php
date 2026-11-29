<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KnowledgeEmbeddingReindexRun extends Model
{
    use BelongsToTenant, HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_PAUSED_UNKNOWN = 'paused_unknown';
    public const STATUS_FAILED = 'failed';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    public const UNFINISHED_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_RUNNING,
        self::STATUS_PAUSED_UNKNOWN,
        self::STATUS_FAILED,
    ];

    protected $fillable = [
        'tenant_id',
        'triggered_by',
        'status',
        'from_generation',
        'target_generation',
        'purge_epoch',
        'from_provider',
        'from_model',
        'target_provider',
        'target_model',
        'target_base_url',
        'target_label',
        'target_json_mode',
        'encrypted_api_key',
        'credential_fingerprint',
        'embedding_verification',
        'batch_size',
        'total_documents',
        'completed_documents',
        'total_chunks',
        'completed_chunks',
        'total_batches',
        'completed_batches',
        'document_ids',
        'batch_states',
        'error_message',
        'started_at',
        'finished_at',
    ];

    protected $hidden = [
        'encrypted_api_key',
        'credential_fingerprint',
        'embedding_verification',
        'batch_states',
    ];

    protected function casts(): array
    {
        return [
            'encrypted_api_key' => 'encrypted',
            'target_json_mode' => 'boolean',
            'from_generation' => 'integer',
            'target_generation' => 'integer',
            'purge_epoch' => 'integer',
            'batch_size' => 'integer',
            'total_documents' => 'integer',
            'completed_documents' => 'integer',
            'total_chunks' => 'integer',
            'completed_chunks' => 'integer',
            'total_batches' => 'integer',
            'completed_batches' => 'integer',
            'document_ids' => 'array',
            'batch_states' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    public function getDecryptedApiKey(): ?string
    {
        return $this->encrypted_api_key;
    }

    public function keyPreview(): string
    {
        $secret = $this->getDecryptedApiKey();
        if (! is_string($secret) || $secret === '') {
            return '••••';
        }

        return strlen($secret) > 8
            ? substr($secret, 0, 4).'••••'.substr($secret, -4)
            : '••••';
    }
}
