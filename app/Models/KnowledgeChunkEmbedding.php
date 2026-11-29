<?php

namespace App\Models;

use App\Services\AI\EmbeddingModelPolicy;
use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class KnowledgeChunkEmbedding extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id',
        'document_id',
        'chunk_id',
        'generation',
        'provider',
        'model',
        'embedding',
    ];

    protected $hidden = [
        'embedding',
    ];

    protected $casts = [
        'generation' => 'integer',
        'embedding' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $record): void {
            if ($record->isDirty('embedding') && ! EmbeddingModelPolicy::validVector($record->embedding)) {
                throw new \InvalidArgumentException('Knowledge vectors must contain exactly 1024 finite numbers and at least one nonzero coordinate.');
            }
        });
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(KnowledgeDocument::class, 'document_id');
    }

    public function chunk(): BelongsTo
    {
        return $this->belongsTo(KnowledgeChunk::class, 'chunk_id');
    }

    /**
     * Upsert a single validated 1024-dimensional vector for (chunk_id, generation)
     * across PostgreSQL pgvector and SQLite JSON storage.
     *
     * @param  list<int|float>  $vector
     */
    public static function upsertVector(
        int $tenantId,
        int $documentId,
        int $chunkId,
        int $generation,
        string $provider,
        string $model,
        array $vector,
    ): void {
        if (! EmbeddingModelPolicy::validVector($vector)) {
            throw new \InvalidArgumentException('Knowledge vectors must contain exactly 1024 finite numbers and at least one nonzero coordinate.');
        }

        $now = now()->toDateTimeString();
        if (DB::connection()->getDriverName() === 'pgsql') {
            $encoded = '['.implode(',', array_map(static fn ($v): string => (string) $v, $vector)).']';
            DB::statement(
                'INSERT INTO knowledge_chunk_embeddings (tenant_id, document_id, chunk_id, generation, provider, model, embedding, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?::vector, ?, ?)
                 ON CONFLICT (chunk_id, generation) DO UPDATE SET
                     tenant_id = EXCLUDED.tenant_id,
                     document_id = EXCLUDED.document_id,
                     provider = EXCLUDED.provider,
                     model = EXCLUDED.model,
                     embedding = EXCLUDED.embedding,
                     updated_at = EXCLUDED.updated_at',
                [$tenantId, $documentId, $chunkId, $generation, $provider, $model, $encoded, $now, $now],
            );

            return;
        }

        $encoded = json_encode($vector, JSON_THROW_ON_ERROR);
        DB::statement(
            'INSERT INTO knowledge_chunk_embeddings (tenant_id, document_id, chunk_id, generation, provider, model, embedding, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(chunk_id, generation) DO UPDATE SET
                 tenant_id = excluded.tenant_id,
                 document_id = excluded.document_id,
                 provider = excluded.provider,
                 model = excluded.model,
                 embedding = excluded.embedding,
                 updated_at = excluded.updated_at',
            [$tenantId, $documentId, $chunkId, $generation, $provider, $model, $encoded, $now, $now],
        );
    }
}
