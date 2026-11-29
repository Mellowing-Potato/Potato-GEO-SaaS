<?php

use App\Services\AI\EmbeddingModelPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->unsignedBigInteger('active_embedding_generation')->default(1);
            $table->unsignedBigInteger('next_embedding_generation')->default(2);
        });

        Schema::table('knowledge_documents', function (Blueprint $table) {
            $table->unsignedBigInteger('embedding_generation')->default(1);
            $table->index(['tenant_id', 'embedding_generation'], 'knowledge_documents_tenant_generation_idx');
        });

        Schema::table('knowledge_chunks', function (Blueprint $table) {
            $table->unsignedBigInteger('embedding_generation')->default(1);
            $table->index(['tenant_id', 'embedding_generation'], 'knowledge_chunks_tenant_generation_idx');
        });

        Schema::create('knowledge_chunk_embeddings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('document_id')->constrained('knowledge_documents')->cascadeOnDelete();
            $table->foreignId('chunk_id')->constrained('knowledge_chunks')->cascadeOnDelete();
            $table->unsignedBigInteger('generation');
            $table->string('provider', 50)->default('');
            $table->string('model', 100)->default('');
            $table->timestamps();

            $table->unique(['chunk_id', 'generation'], 'knowledge_chunk_embeddings_chunk_gen_unique');
            $table->index(['tenant_id', 'generation', 'document_id'], 'knowledge_chunk_embeddings_tenant_gen_doc_idx');
        });

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'pgsql') {
            DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
            DB::statement('ALTER TABLE knowledge_chunk_embeddings ADD COLUMN embedding vector(1024) NOT NULL');
            DB::statement('CREATE INDEX knowledge_chunk_embeddings_embedding_idx ON knowledge_chunk_embeddings USING hnsw (embedding vector_cosine_ops) WITH (m = 16, ef_construction = 64)');

            DB::statement("
                INSERT INTO knowledge_chunk_embeddings (tenant_id, document_id, chunk_id, generation, provider, model, embedding, created_at, updated_at)
                SELECT kc.tenant_id,
                       kc.document_id,
                       kc.id,
                       kc.embedding_generation,
                       COALESCE(kd.metadata->'embedding_identity'->>'provider', ''),
                       COALESCE(kd.metadata->'embedding_identity'->>'model', ''),
                       kc.embedding,
                       COALESCE(kc.created_at, NOW()),
                       COALESCE(kc.updated_at, NOW())
                FROM knowledge_chunks AS kc
                JOIN knowledge_documents AS kd ON kd.id = kc.document_id
                WHERE kc.embedding IS NOT NULL
                ON CONFLICT (chunk_id, generation) DO NOTHING
            ");
        } else {
            Schema::table('knowledge_chunk_embeddings', function (Blueprint $table) {
                $table->text('embedding');
            });

            foreach (DB::table('knowledge_chunks')->whereNotNull('embedding')->lazyById(100) as $chunk) {
                $decoded = is_string($chunk->embedding) ? json_decode($chunk->embedding, true) : null;
                if (! EmbeddingModelPolicy::validVector($decoded)) {
                    continue;
                }
                $docMetaRaw = DB::table('knowledge_documents')->where('id', $chunk->document_id)->value('metadata');
                $docMeta = is_string($docMetaRaw) ? json_decode($docMetaRaw, true) : [];
                $identity = is_array($docMeta['embedding_identity'] ?? null) ? $docMeta['embedding_identity'] : [];
                $now = now();
                DB::table('knowledge_chunk_embeddings')->insertOrIgnore([
                    'tenant_id' => (int) $chunk->tenant_id,
                    'document_id' => (int) $chunk->document_id,
                    'chunk_id' => (int) $chunk->id,
                    'generation' => (int) ($chunk->embedding_generation ?? 1),
                    'provider' => (string) ($identity['provider'] ?? ''),
                    'model' => (string) ($identity['model'] ?? ''),
                    'embedding' => json_encode($decoded, JSON_THROW_ON_ERROR),
                    'created_at' => $chunk->created_at ?? $now,
                    'updated_at' => $chunk->updated_at ?? $now,
                ]);
            }
        }

        Schema::create('knowledge_embedding_reindex_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 32);
            $table->unsignedBigInteger('from_generation');
            $table->unsignedBigInteger('target_generation');
            $table->unsignedBigInteger('purge_epoch')->default(0);
            $table->string('from_provider', 50)->nullable();
            $table->string('from_model', 100)->nullable();
            $table->string('target_provider', 50);
            $table->string('target_model', 100);
            $table->string('target_base_url', 2048);
            $table->string('target_label', 100)->nullable();
            $table->boolean('target_json_mode')->default(false);
            $table->text('encrypted_api_key')->nullable();
            $table->string('credential_fingerprint', 64);
            $table->string('embedding_verification', 64);
            $table->unsignedSmallInteger('batch_size')->default(10);
            $table->unsignedInteger('total_documents')->default(0);
            $table->unsignedInteger('completed_documents')->default(0);
            $table->unsignedInteger('total_chunks')->default(0);
            $table->unsignedInteger('completed_chunks')->default(0);
            $table->unsignedInteger('total_batches')->default(0);
            $table->unsignedInteger('completed_batches')->default(0);
            $table->jsonb('document_ids')->nullable();
            $table->jsonb('batch_states')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status'], 'knowledge_embedding_reindex_runs_tenant_status_idx');
            $table->unique(['tenant_id', 'target_generation'], 'knowledge_embedding_reindex_runs_tenant_gen_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_embedding_reindex_runs');
        Schema::dropIfExists('knowledge_chunk_embeddings');

        Schema::table('knowledge_chunks', function (Blueprint $table) {
            $table->dropIndex('knowledge_chunks_tenant_generation_idx');
            $table->dropColumn('embedding_generation');
        });

        Schema::table('knowledge_documents', function (Blueprint $table) {
            $table->dropIndex('knowledge_documents_tenant_generation_idx');
            $table->dropColumn('embedding_generation');
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['active_embedding_generation', 'next_embedding_generation']);
        });
    }
};
