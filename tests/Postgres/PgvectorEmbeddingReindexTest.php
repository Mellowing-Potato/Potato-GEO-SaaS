<?php

namespace Tests\Postgres;

use App\Contracts\Outbound\HostResolver;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeChunkEmbedding;
use App\Models\KnowledgeEmbeddingReindexRun;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AI\ModelConfiguration;
use App\Services\Contracts\AiProvider;
use App\Services\Knowledge\KnowledgeEmbeddingReindexService;
use App\Services\Knowledge\KnowledgeRetrievalServiceImpl;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PgvectorEmbeddingReindexTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        config(['geo.rag.sqlite_fallback_enabled' => false]);
        $this->app->bind(HostResolver::class, fn () => new class implements HostResolver {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        parent::tearDown();
    }

    /** @return list<float> */
    private function unitAxis(int $axis, float $sign = 1.0): array
    {
        $vec = array_fill(0, 1024, 0.0);
        $vec[$axis] = $sign;

        return $vec;
    }

    public function test_pgvector_shadow_generation_table_has_vector_1024_hnsw_index_and_switches_without_cross_generation_mixing(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());

        $column = DB::selectOne("
            SELECT format_type(atttypid, atttypmod) AS type
            FROM pg_attribute
            WHERE attrelid = 'knowledge_chunk_embeddings'::regclass AND attname = 'embedding'
        ");
        $this->assertNotNull($column);
        $this->assertSame('vector(1024)', $column->type);

        $index = DB::selectOne("
            SELECT indexdef
            FROM pg_indexes
            WHERE tablename = 'knowledge_chunk_embeddings' AND indexdef ILIKE '%USING hnsw%'
        ");
        $this->assertNotNull($index, 'PostgreSQL HNSW index must exist on knowledge_chunk_embeddings.');
        $this->assertStringContainsString('vector_cosine_ops', $index->indexdef);

        $tenant = Tenant::create([
            'name' => 'PG 向量代际工作区',
            'subdomain' => 'pg-reindex-owned',
            'plan' => 'basic',
            'status' => 'active',
        ]);
        $foreign = Tenant::create([
            'name' => 'PG 外部工作区',
            'subdomain' => 'pg-reindex-foreign',
            'plan' => 'basic',
            'status' => 'active',
        ]);

        // Seed foreign workspace chunk with identical vector to verify strict tenant isolation on pgvector SQL.
        TenantContext::set($foreign);
        app(ModelConfiguration::class)->save($foreign->id, [
            'slot' => 'embedding',
            'provider' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'text-embedding-3-large',
            'api_key' => 'sk-test-pg-foreign',
        ]);
        $foreignAdmin = User::factory()->create(['tenant_id' => $foreign->id, 'role' => 'admin']);
        $foreignProject = Project::create(['tenant_id' => $foreign->id, 'owner_id' => $foreignAdmin->id, 'name' => 'Foreign']);
        $foreignBase = KnowledgeBase::create(['tenant_id' => $foreign->id, 'project_id' => $foreignProject->id, 'name' => 'Foreign KB', 'status' => 'active']);
        $foreignDoc = app(ModelConfiguration::class)->createDocument([
            'tenant_id' => $foreign->id,
            'knowledge_base_id' => $foreignBase->id,
            'project_id' => $foreignProject->id,
            'title' => 'Foreign Doc',
            'source_type' => 'manual',
            'status' => 'ready',
            'review_status' => 'approved',
            'chunk_count' => 1,
        ]);
        KnowledgeChunk::create([
            'tenant_id' => $foreign->id,
            'document_id' => $foreignDoc->id,
            'chunk_index' => 0,
            'content' => 'Foreign identical vector',
            'embedding' => $this->unitAxis(0, +1.0),
        ]);

        // Seed owned workspace on Generation 1 (Model A: openai / text-embedding-3-small).
        TenantContext::set($tenant);
        app(ModelConfiguration::class)->save($tenant->id, [
            'slot' => 'embedding',
            'provider' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'text-embedding-3-small',
            'api_key' => 'sk-test-pg-model-a',
        ]);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin']);
        $project = Project::create(['tenant_id' => $tenant->id, 'owner_id' => $admin->id, 'name' => 'PG Owned Project']);
        $base = KnowledgeBase::create(['tenant_id' => $tenant->id, 'project_id' => $project->id, 'name' => 'PG KB', 'status' => 'active']);

        $docAlpha = app(ModelConfiguration::class)->createDocument([
            'tenant_id' => $tenant->id,
            'knowledge_base_id' => $base->id,
            'project_id' => $project->id,
            'uploaded_by' => $admin->id,
            'title' => 'PG Alpha',
            'source_type' => 'manual',
            'status' => 'ready',
            'review_status' => 'approved',
            'chunk_count' => 1,
        ]);
        $chunkAlpha = KnowledgeChunk::create([
            'tenant_id' => $tenant->id,
            'document_id' => $docAlpha->id,
            'chunk_index' => 0,
            'content' => 'PG Alpha chunk',
            'embedding' => $this->unitAxis(0, +1.0),
        ]);

        $docBeta = app(ModelConfiguration::class)->createDocument([
            'tenant_id' => $tenant->id,
            'knowledge_base_id' => $base->id,
            'project_id' => $project->id,
            'uploaded_by' => $admin->id,
            'title' => 'PG Beta',
            'source_type' => 'manual',
            'status' => 'ready',
            'review_status' => 'approved',
            'chunk_count' => 1,
        ]);
        $chunkBeta = KnowledgeChunk::create([
            'tenant_id' => $tenant->id,
            'document_id' => $docBeta->id,
            'chunk_index' => 0,
            'content' => 'PG Beta chunk',
            'embedding' => $this->unitAxis(0, -1.0),
        ]);

        // Opposite vectors under Model B: Alpha -> -e0, Beta -> +e0; query -> +e0.
        $provider = new class($this->unitAxis(0, +1.0), $this->unitAxis(0, -1.0)) implements AiProvider {
            public function __construct(private array $pos, private array $neg) {}
            public function generate(string $prompt, ?string $system = null, array $options = []): \App\Services\DTOs\AiProviderCallResult
            {
                throw new \LogicException('Not used');
            }
            public function generateStructured(string $prompt, string $schema, ?string $system = null, array $options = []): \App\Services\DTOs\AiProviderCallResult
            {
                throw new \LogicException('Not used');
            }
            public function availableProviders(Tenant $tenant): array { return []; }
            public function pickBestModel(Tenant $tenant, ?string $preferred = null): array { return ['provider' => '', 'model' => '']; }
            public function getTenantApiKey(Tenant $tenant, string $provider): ?string { return null; }
            public function embed(string $text, string $model = 'embedding', array $options = []): array
            {
                $active = app(ModelConfiguration::class)->active('embedding');

                return [
                    'embedding' => $this->pos,
                    'tokens' => 5,
                    'provider' => $active->provider,
                    'model' => $active->metadata['model'],
                ];
            }
            public function embedBatch(array $texts, string $model = 'embedding', array $options = []): array
            {
                $vectors = array_map(
                    fn (string $t) => str_contains($t, 'Alpha') ? $this->neg : $this->pos,
                    $texts,
                );

                return [
                    'embeddings' => $vectors,
                    'tokens' => count($texts) * 8,
                    'provider' => $options['target_provider'] ?? 'openai',
                    'model' => $options['target_model'] ?? 'text-embedding-3-large',
                ];
            }
        };
        $this->app->instance(AiProvider::class, $provider);

        $service = app(KnowledgeEmbeddingReindexService::class);
        $targetInput = [
            'provider' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'text-embedding-3-large',
            'api_key' => 'sk-test-pg-model-b',
        ];
        $preview = $service->preview($tenant, $admin, $targetInput);
        $run = $service->start($tenant, $admin, $targetInput + [
            'confirmation_token' => $preview['confirmation_token'],
            'confirmed' => true,
        ]);

        // Partial completion (1 of 2 batches written into pgvector knowledge_chunk_embeddings):
        $partial = $service->processRun($run, maxBatches: 1);
        $this->assertSame(KnowledgeEmbeddingReindexRun::STATUS_RUNNING, $partial->status);

        $shadowDim = DB::selectOne(
            'SELECT vector_dims(embedding) AS dims FROM knowledge_chunk_embeddings WHERE tenant_id = ? AND generation = ?',
            [$tenant->id, $run->target_generation],
        );
        $this->assertSame(1024, $shadowDim->dims);

        // Online pgvector retrieval MUST still return Alpha (+1.0 in Gen 1) and never mix Gen 2!
        $duringHits = app(KnowledgeRetrievalServiceImpl::class)->retrieve('pg query', topK: 5, threshold: 0.99, filters: ['project_id' => $project->id]);
        $this->assertCount(1, $duringHits);
        $this->assertSame($chunkAlpha->id, $duringHits[0]->chunkId);

        // Finish remaining batch and verify atomic pgvector cutover to Gen 2!
        $done = $service->processRun($partial);
        $this->assertSame(KnowledgeEmbeddingReindexRun::STATUS_COMPLETED, $done->status);

        $afterHits = app(KnowledgeRetrievalServiceImpl::class)->retrieve('pg query', topK: 5, threshold: 0.99, filters: ['project_id' => $project->id]);
        $this->assertCount(1, $afterHits);
        $this->assertSame($chunkBeta->id, $afterHits[0]->chunkId);
        $this->assertSame($docBeta->id, $afterHits[0]->documentId);
        $this->assertGreaterThan(0.99, $afterHits[0]->vectorScore);

        $this->assertSame(
            0,
            KnowledgeChunkEmbedding::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('generation', '<', $done->target_generation)
                ->count(),
        );
    }
}
