<?php

namespace Tests\Feature;

use App\Contracts\Outbound\HostResolver;
use App\Jobs\ReindexKnowledgeEmbeddingsJob;
use App\Models\AdminActivityLog;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeChunkEmbedding;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeEmbeddingReindexRun;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\TenantAiKey;
use App\Models\User;
use App\Services\AI\AiProviderServiceImpl;
use App\Services\AI\ModelConfiguration;
use App\Services\Contracts\AiProvider;
use App\Services\Knowledge\DocumentIngestionService;
use App\Services\Knowledge\KnowledgeEmbeddingReindexService;
use App\Services\Knowledge\KnowledgeRetrievalServiceImpl;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmbeddingModelReindexTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config([
            'app.tenant_domain' => 'geo.example.test',
            'geo.test_mock_ai' => false,
            'geo.rag.sqlite_fallback_enabled' => true,
        ]);
        $this->app->bind(HostResolver::class, fn () => new class implements HostResolver {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::swap($this->app->make(\App\Services\Outbound\SecureHttpFactory::class));
        Http::preventStrayRequests();
        $this->app->bind(AiProvider::class, AiProviderServiceImpl::class);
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

    private function actingInWorkspace(Tenant $tenant, User $user, array $abilities = ['*']): self
    {
        Sanctum::actingAs($user, $abilities);

        return $this
            ->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain);
    }

    /**
     * Create a workspace configured with Model A (openai / text-embedding-3-small)
     * and two ready documents whose Model A vs Model B 1024-d vectors are opposite.
     *
     * @return array{
     *   tenant: Tenant,
     *   admin: User,
     *   editor: User,
     *   member: User,
     *   project1: Project,
     *   project2: Project,
     *   base1: KnowledgeBase,
     *   base2: KnowledgeBase,
     *   docAlpha: KnowledgeDocument,
     *   docBeta: KnowledgeDocument,
     *   docArchived: KnowledgeDocument,
     *   docOtherProject: KnowledgeDocument,
     *   chunkAlpha: KnowledgeChunk,
     *   chunkBeta: KnowledgeChunk,
     *   chunkArchived: KnowledgeChunk,
     *   chunkOtherProject: KnowledgeChunk
     * }
     */
    private function createOppositeVectorWorkspace(string $slug = 'r5-ws-a'): array
    {
        $tenant = Tenant::create([
            'name' => '工作区 '.$slug,
            'subdomain' => $slug,
            'plan' => 'basic',
            'status' => 'active',
        ]);
        TenantContext::set($tenant);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'admin',
            'name' => $slug.' 管理员',
            'email' => $slug.'-admin@example.com',
        ]);
        $editor = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'editor',
            'email' => $slug.'-editor@example.com',
        ]);
        $member = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'member',
            'email' => $slug.'-member@example.com',
        ]);

        app(ModelConfiguration::class)->save($tenant->id, [
            'slot' => 'embedding',
            'provider' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'text-embedding-3-small',
            'api_key' => 'sk-test-model-a-'.$slug,
            'label' => '原模型 A',
        ]);

        $project1 = Project::create([
            'tenant_id' => $tenant->id,
            'owner_id' => $admin->id,
            'name' => $slug.' 主项目',
            'status' => 'active',
        ]);
        $project2 = Project::create([
            'tenant_id' => $tenant->id,
            'owner_id' => $admin->id,
            'name' => $slug.' 第二项目',
            'status' => 'active',
        ]);

        $base1 = KnowledgeBase::create([
            'tenant_id' => $tenant->id,
            'project_id' => $project1->id,
            'name' => '主知识库',
            'status' => 'active',
        ]);
        $base2 = KnowledgeBase::create([
            'tenant_id' => $tenant->id,
            'project_id' => $project2->id,
            'name' => '第二项目知识库',
            'status' => 'active',
        ]);

        // Under Model A: Alpha = +e0 (matches query +e0), Beta = -e0 (opposite to query +e0).
        // Under Model B: Alpha = -e0 (opposite to query +e0), Beta = +e0 (matches query +e0).
        $docAlpha = $this->seedReadyDocument($base1, $admin->id, 'Alpha 核心参数白皮书', 'url', 'https://example.com/alpha', [
            'extraction' => ['method' => 'web_readability', 'chars' => 256, 'pages' => null],
        ]);
        $chunkAlpha = KnowledgeChunk::create([
            'tenant_id' => $tenant->id,
            'document_id' => $docAlpha->id,
            'chunk_index' => 0,
            'section_title' => 'Alpha 规格',
            'content' => 'Alpha 材料：旧模型下正向命中，新模型下反方向。',
            'token_count' => 24,
            'embedding' => $this->unitAxis(0, +1.0),
        ]);
        $docAlpha->update(['chunk_count' => 1]);

        $docBeta = $this->seedReadyDocument($base1, $admin->id, 'Beta 升级技术手册', 'upload', null, [
            'extraction' => ['method' => 'vision', 'chars' => 512, 'pages' => 2, 'chunk_pages' => [0 => 2]],
        ]);
        $chunkBeta = KnowledgeChunk::create([
            'tenant_id' => $tenant->id,
            'document_id' => $docBeta->id,
            'chunk_index' => 0,
            'section_title' => 'Beta 规格',
            'content' => 'Beta 材料：旧模型下反方向，新模型下正向命中。',
            'token_count' => 26,
            'embedding' => $this->unitAxis(0, -1.0),
        ]);
        $docBeta->update(['chunk_count' => 1]);

        $docArchived = $this->seedReadyDocument($base1, $admin->id, '已归档历史材料', 'upload', null, [], 'archived');
        $chunkArchived = KnowledgeChunk::create([
            'tenant_id' => $tenant->id,
            'document_id' => $docArchived->id,
            'chunk_index' => 0,
            'content' => '归档材料：即使在新模型下同向，默认检索也必须排除。',
            'token_count' => 20,
            'embedding' => $this->unitAxis(0, +1.0),
        ]);
        $docArchived->update(['chunk_count' => 1]);

        $docOtherProject = $this->seedReadyDocument($base2, $admin->id, '其他项目隔离材料', 'upload', null);
        $chunkOtherProject = KnowledgeChunk::create([
            'tenant_id' => $tenant->id,
            'document_id' => $docOtherProject->id,
            'chunk_index' => 0,
            'content' => '第二项目材料：跨项目检索必须排除。',
            'token_count' => 18,
            'embedding' => $this->unitAxis(0, +1.0),
        ]);
        $docOtherProject->update(['chunk_count' => 1]);

        TenantContext::forget();

        return [
            'tenant' => $tenant->fresh(),
            'admin' => $admin,
            'editor' => $editor,
            'member' => $member,
            'project1' => $project1,
            'project2' => $project2,
            'base1' => $base1,
            'base2' => $base2,
            'docAlpha' => $docAlpha->fresh(),
            'docBeta' => $docBeta->fresh(),
            'docArchived' => $docArchived->fresh(),
            'docOtherProject' => $docOtherProject->fresh(),
            'chunkAlpha' => $chunkAlpha->fresh(),
            'chunkBeta' => $chunkBeta->fresh(),
            'chunkArchived' => $chunkArchived->fresh(),
            'chunkOtherProject' => $chunkOtherProject->fresh(),
        ];
    }

    private function seedReadyDocument(
        KnowledgeBase $base,
        int $uploadedBy,
        string $title,
        string $sourceType = 'upload',
        ?string $sourceUrl = null,
        array $extraMeta = [],
        string $reviewStatus = 'approved',
    ): KnowledgeDocument {
        $doc = app(ModelConfiguration::class)->createDocument([
            'tenant_id' => $base->tenant_id,
            'knowledge_base_id' => $base->id,
            'project_id' => $base->project_id,
            'uploaded_by' => $uploadedBy,
            'title' => $title,
            'source_type' => $sourceType,
            'source_url' => $sourceUrl,
            'mime_type' => $sourceType === 'url' ? 'text/html' : 'application/pdf',
            'file_size' => 1024,
            'status' => 'ready',
            'review_status' => $reviewStatus,
            'metadata' => $extraMeta,
        ]);
        if ($sourceType !== 'url') {
            $path = $doc->storageDirectory().'/document.pdf';
            Storage::disk('local')->put($path, '%PDF-synthetic-'.$title);
            $doc->update(['file_path' => $path]);
        }

        return $doc->fresh();
    }

    private function targetModelBPayload(string $slug = 'r5-ws-a', array $overrides = []): array
    {
        return array_replace([
            'provider' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'text-embedding-3-large',
            'api_key' => 'sk-test-model-b-'.$slug,
            'label' => '新模型 B',
        ], $overrides);
    }

    /**
     * Build an OpenAI-compatible /embeddings response for Model A vs Model B with opposite 1024-d vectors.
     *
     * @param  list<string>  $inputs
     */
    private function oppositeEmbeddingHttpResponse(string $model, array $inputs): array
    {
        $data = [];
        foreach (array_values($inputs) as $idx => $text) {
            if ($model === 'text-embedding-3-small') {
                // Model A: Alpha/query/archived/other = +e0, Beta = -e0
                $sign = str_contains($text, 'Beta 材料') ? -1.0 : +1.0;
            } else {
                // Model B (text-embedding-3-large): Alpha = -e0, Beta/Gamma/query/archived/other = +e0
                $sign = str_contains($text, 'Alpha 材料') ? -1.0 : +1.0;
            }
            $data[] = [
                'index' => $idx,
                'embedding' => $this->unitAxis(0, $sign),
            ];
        }

        return [
            'id' => 'emb-req-'.bin2hex(random_bytes(4)),
            'object' => 'list',
            'model' => $model,
            'data' => $data,
            'usage' => [
                'prompt_tokens' => count($inputs) * 12,
                'total_tokens' => count($inputs) * 12,
            ],
        ];
    }

    public function test_opposite_1024_vectors_never_mix_during_partial_reindex_and_atomically_switch_preserving_ids_and_filters(): void
    {
        Queue::fake();
        $ws = $this->createOppositeVectorWorkspace('opposite-mix');

        $sentAuthAndModels = [];
        Http::fake(function (HttpClientRequest $request) use (&$sentAuthAndModels) {
            $this->assertStringEndsWith('/embeddings', $request->url(), 'Reindex must never refetch source URLs or vision endpoints.');
            $body = $request->data();
            $model = (string) ($body['model'] ?? '');
            $inputs = is_array($body['input'] ?? null) ? $body['input'] : [];
            $sentAuthAndModels[] = [
                'auth' => $request->header('Authorization')[0] ?? '',
                'model' => $model,
                'count' => count($inputs),
            ];

            return Http::response($this->oppositeEmbeddingHttpResponse($model, $inputs), 200);
        });

        // 0. Direct overwrite without reindex MUST STILL BE REJECTED with 422!
        $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson('/api/v1/ai-keys', ['slot' => 'embedding'] + $this->targetModelBPayload('opposite-mix'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['model']);

        // 1. Preview affected materials, chunks, and estimated batches (0 model calls!).
        $previewResp = $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex/preview', $this->targetModelBPayload('opposite-mix'))
            ->assertOk();
        $preview = $previewResp->json('data');

        $this->assertSame(1, $preview['current_model']['generation']);
        $this->assertSame('text-embedding-3-small', $preview['current_model']['model']);
        $this->assertSame('text-embedding-3-large', $preview['target_model']['model']);
        $this->assertSame(2, $preview['counts']['projects_count']);
        $this->assertSame(2, $preview['counts']['knowledge_bases_count']);
        $this->assertSame(4, $preview['counts']['documents_count']);
        $this->assertSame(1, $preview['counts']['archived_documents_count']);
        $this->assertSame(4, $preview['counts']['chunks_count']);
        $this->assertSame(4, $preview['counts']['estimated_batches']); // 4 documents, 1 chunk each -> 4 batches
        $this->assertStringNotContainsString('sk-test-model-b-opposite-mix', $previewResp->getContent());
        $this->assertCount(0, $sentAuthAndModels, 'Preview must never invoke external embedding endpoints.');

        // 2. Start reindex explicitly with preview confirmation token.
        $targetInput = $this->targetModelBPayload('opposite-mix', [
            'confirmation_token' => $preview['confirmation_token'],
            'confirmed' => true,
        ]);
        $startResp = $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex', $targetInput)
            ->assertStatus(202);
        $this->assertStringNotContainsString('sk-test-model-b-opposite-mix', $startResp->getContent());

        $runId = (int) $startResp->json('data.id');
        $run = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()->findOrFail($runId);
        $this->assertSame('pending', $run->status);
        $this->assertSame(1, $run->from_generation);
        $this->assertSame(2, $run->target_generation);
        $this->assertNotSame(
            'sk-test-model-b-opposite-mix',
            DB::table('knowledge_embedding_reindex_runs')->where('id', $run->id)->value('encrypted_api_key'),
        );
        Queue::assertPushed(ReindexKnowledgeEmbeddingsJob::class, fn (ReindexKnowledgeEmbeddingsJob $j) => $j->runId === $run->id);

        // 3. Process ONLY 2 of 4 batches (Alpha and Beta now have opposite Model B vectors in generation 2,
        //    while generation 2 is NOT yet complete and cutover has NOT occurred!).
        TenantContext::set($ws['tenant']);
        $partialRun = app(KnowledgeEmbeddingReindexService::class)->processRun($run, maxBatches: 2);
        $this->assertSame('running', $partialRun->status);
        $this->assertSame(2, $partialRun->completed_batches);
        $this->assertSame(2, $partialRun->completed_chunks);
        $this->assertSame(1, (int) $ws['tenant']->fresh()->active_embedding_generation);

        // Verify shadow vectors for Alpha (-e0) and Beta (+e0) actually exist in generation 2 right now!
        $this->assertSame(
            2,
            KnowledgeChunkEmbedding::withoutGlobalScopes()
                ->where('tenant_id', $ws['tenant']->id)
                ->where('generation', 2)
                ->count(),
        );

        // 4. Online retrieval during partial B state MUST use Model A key/model and hit ONLY Generation 1!
        $midHits = app(KnowledgeRetrievalServiceImpl::class)->retrieve(
            '核心参数查询',
            topK: 5,
            threshold: 0.5,
            filters: ['project_id' => $ws['project1']->id],
        );
        $this->assertCount(1, $midHits, 'Only Alpha (+1.0 in Gen 1) must match; Beta (+1.0 in Gen 2, -1.0 in Gen 1), Archived, and Project 2 must all be excluded!');
        $this->assertSame($ws['chunkAlpha']->id, $midHits[0]->chunkId);
        $this->assertSame($ws['docAlpha']->id, $midHits[0]->documentId);
        $this->assertGreaterThan(0.99, $midHits[0]->vectorScore);

        // Verify the query call just made used Model A's credential and model, NOT Model B!
        $lastQueryCall = end($sentAuthAndModels);
        $this->assertSame('Bearer sk-test-model-a-opposite-mix', $lastQueryCall['auth']);
        $this->assertSame('text-embedding-3-small', $lastQueryCall['model']);

        // Also verify new material upload is cleanly guarded with 409 while transition is in progress.
        $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->withHeader('X-Project-Id', (string) $ws['project1']->id)
            ->post('/api/v1/knowledge-bases/'.$ws['base1']->id.'/documents', [
                'file' => UploadedFile::fake()->createWithContent('mid-reindex.txt', '过渡期上传拦截验证'),
                'project_id' => $ws['project1']->id,
            ], ['Accept' => 'application/json', 'X-Idempotency-Key' => 'mid-reindex-upload'])
            ->assertConflict();

        // 5. Finish remaining 2 batches -> triggers atomic cutover to Generation 2 / Model B!
        TenantContext::set($ws['tenant']);
        $completedRun = app(KnowledgeEmbeddingReindexService::class)->processRun($partialRun);
        $this->assertSame('completed', $completedRun->status);
        $this->assertSame(4, $completedRun->completed_documents);
        $this->assertSame(4, $completedRun->completed_chunks);
        $this->assertSame(4, $completedRun->completed_batches);
        $this->assertNull(DB::table('knowledge_embedding_reindex_runs')->where('id', $run->id)->value('encrypted_api_key'));

        // Active generation & active TenantAiKey atomically switched to Model B; old Gen 1 shadow rows cleaned!
        $this->assertSame(2, (int) $ws['tenant']->fresh()->active_embedding_generation);
        $this->assertTrue(\App\Services\AI\EmbeddingModelPolicy::sameIdentity(
            ['provider' => 'openai', 'model' => 'text-embedding-3-large'],
            $ws['tenant']->fresh()->settings['knowledge_embedding_identity'] ?? null,
        ));
        $activeKey = app(ModelConfiguration::class)->active('embedding', $ws['tenant']->id);
        $this->assertNotNull($activeKey);
        $this->assertSame('text-embedding-3-large', $activeKey->metadata['model']);
        $this->assertSame('sk-test-model-b-opposite-mix', $activeKey->getDecryptedKey());
        $this->assertSame(
            0,
            KnowledgeChunkEmbedding::withoutGlobalScopes()
                ->where('tenant_id', $ws['tenant']->id)
                ->where('generation', '<', 2)
                ->count(),
            'Redundant old generation vectors must be cleaned up after atomic cutover.',
        );

        // Original document IDs, chunk IDs, content, source_url, and vision chunk_pages metadata are 100% unchanged!
        $freshAlphaDoc = KnowledgeDocument::withoutGlobalScopes()->findOrFail($ws['docAlpha']->id);
        $freshBetaDoc = KnowledgeDocument::withoutGlobalScopes()->findOrFail($ws['docBeta']->id);
        $freshAlphaChunk = KnowledgeChunk::withoutGlobalScopes()->findOrFail($ws['chunkAlpha']->id);
        $freshBetaChunk = KnowledgeChunk::withoutGlobalScopes()->findOrFail($ws['chunkBeta']->id);

        $this->assertSame('Alpha 材料：旧模型下正向命中，新模型下反方向。', $freshAlphaChunk->content);
        $this->assertSame('Beta 材料：旧模型下反方向，新模型下正向命中。', $freshBetaChunk->content);
        $this->assertSame(2, (int) $freshAlphaDoc->embedding_generation);
        $this->assertSame(2, (int) $freshBetaDoc->embedding_generation);
        $this->assertSame([0 => 2], $freshBetaDoc->metadata['extraction']['chunk_pages']);
        $this->assertSame('archived', KnowledgeDocument::withoutGlobalScopes()->findOrFail($ws['docArchived']->id)->review_status);

        // 6. Retrieval after cutover uses Model B and ranks Beta (+1.0 in Gen 2) first, excluding Alpha (-1.0), Archived, and Project 2!
        $afterSearch = $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->withHeader('X-Project-Id', (string) $ws['project1']->id)
            ->postJson('/api/v1/knowledge-bases/'.$ws['base1']->id.'/search-test', [
                'query' => '核心参数查询',
                'top_k' => 5,
            ], ['X-Idempotency-Key' => 'search-after-cutover-1'])
            ->assertOk();

        $hitsAfter = $afterSearch->json('data.hits');
        $this->assertGreaterThanOrEqual(1, count($hitsAfter));
        $this->assertSame($ws['chunkBeta']->id, $hitsAfter[0]['chunk_id']);
        $this->assertSame($ws['docBeta']->id, $hitsAfter[0]['document_id']);
        $this->assertSame(2, $hitsAfter[0]['page'], 'Original vision page mapping must survive reindex intact.');
        $this->assertSame(1.0, (float) $hitsAfter[0]['vector_score']);
        // Archived and Project 2 chunks must never appear in hits.
        $hitChunkIds = array_column($hitsAfter, 'chunk_id');
        $this->assertNotContains($ws['chunkArchived']->id, $hitChunkIds);
        $this->assertNotContains($ws['chunkOtherProject']->id, $hitChunkIds);

        // 7. New material ingested after cutover automatically lands in Generation 2 with Model B!
        TenantContext::set($ws['tenant']);
        $docGamma = app(DocumentIngestionService::class)->ingestText(
            $ws['base1']->id,
            'Gamma 切后新增材料',
            'Gamma 材料：切换至新模型 B 后新写入的企业事实内容。',
        );
        $this->assertSame('ready', $docGamma->status);
        $this->assertSame(2, (int) $docGamma->embedding_generation);
        $this->assertTrue(\App\Services\AI\EmbeddingModelPolicy::sameIdentity(
            ['provider' => 'openai', 'model' => 'text-embedding-3-large'],
            $docGamma->metadata['embedding_identity'] ?? null,
        ));
        $gammaChunk = $docGamma->chunks()->firstOrFail();
        $this->assertSame(2, (int) $gammaChunk->embedding_generation);

        $hitsWithGamma = app(KnowledgeRetrievalServiceImpl::class)->retrieve(
            '查询新增材料',
            topK: 5,
            threshold: 0.5,
            filters: ['project_id' => $ws['project1']->id],
        );
        $retrievedDocIds = array_map(fn ($h) => $h->documentId, $hitsWithGamma);
        $this->assertContains($ws['docBeta']->id, $retrievedDocIds);
        $this->assertContains($docGamma->id, $retrievedDocIds);
        $this->assertNotContains($ws['docAlpha']->id, $retrievedDocIds);

        // 8. Audit log recorded without plaintext secret.
        $audit = AdminActivityLog::query()
            ->where('tenant_id', $ws['tenant']->id)
            ->where('action', 'embedding_reindex.started')
            ->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('sk-test-', (string) $audit->details);
    }

    public function test_deterministic_failure_and_worker_restart_recover_without_reembedding_completed_batches_and_cancel_rolls_back_shadow_state(): void
    {
        Queue::fake();
        $ws = $this->createOppositeVectorWorkspace('retry-cancel');

        $modelBCallsByInput = [];
        $failSecondBatchOnce = true;

        Http::fake(function (HttpClientRequest $request) use (&$modelBCallsByInput, &$failSecondBatchOnce) {
            $body = $request->data();
            $model = (string) ($body['model'] ?? '');
            $inputs = is_array($body['input'] ?? null) ? $body['input'] : [];
            if ($model === 'text-embedding-3-large') {
                $key = $inputs[0] ?? '';
                $modelBCallsByInput[$key] = ($modelBCallsByInput[$key] ?? 0) + 1;
                if ($failSecondBatchOnce && str_contains($key, 'Beta 材料')) {
                    $failSecondBatchOnce = false;

                    return Http::response(['error' => ['message' => 'rate limit exceeded']], 429);
                }
            }

            return Http::response($this->oppositeEmbeddingHttpResponse($model, $inputs), 200);
        });

        $preview = $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex/preview', $this->targetModelBPayload('retry-cancel'))
            ->assertOk()
            ->json('data');

        $runId = (int) $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex', $this->targetModelBPayload('retry-cancel', [
                'confirmation_token' => $preview['confirmation_token'],
                'confirmed' => true,
            ]))
            ->assertStatus(202)
            ->json('data.id');

        $run = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()->findOrFail($runId);
        TenantContext::set($ws['tenant']);
        $failedRun = app(KnowledgeEmbeddingReindexService::class)->processRun($run);

        // Batch 0 (Alpha) succeeded once; Batch 1 (Beta) failed with 429 -> run stops in 'failed', active remains Gen 1!
        $this->assertSame('failed', $failedRun->status);
        $this->assertSame(1, $failedRun->completed_batches);
        $this->assertSame(1, (int) $ws['tenant']->fresh()->active_embedding_generation);
        $this->assertSame(1, $modelBCallsByInput['Alpha 材料：旧模型下正向命中，新模型下反方向。'] ?? 0);
        $this->assertSame(1, $modelBCallsByInput['Beta 材料：旧模型下反方向，新模型下正向命中。'] ?? 0);

        // Online retrieval still works uninterrupted on Model A (Alpha is rank #1)!
        $hitsDuringFailure = app(KnowledgeRetrievalServiceImpl::class)->retrieve(
            '失败期间检索',
            topK: 5,
            threshold: 0.5,
            filters: ['project_id' => $ws['project1']->id],
        );
        $this->assertCount(1, $hitsDuringFailure);
        $this->assertSame($ws['chunkAlpha']->id, $hitsDuringFailure[0]->chunkId);

        // Retry via HTTP -> queues retry job; simulate worker restart after completing 1 more batch (Beta),
        // leaving 2 batches remaining in 'running' state without a live lock, then resume to completion!
        $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson("/api/v1/ai-keys/embedding-reindex/{$runId}/retry")
            ->assertStatus(202);

        TenantContext::set($ws['tenant']);
        $midRestartRun = app(KnowledgeEmbeddingReindexService::class)->processRun($run->fresh(), maxBatches: 1);
        $this->assertSame('running', $midRestartRun->status);
        $this->assertSame(2, $midRestartRun->completed_batches);
        // Alpha batch was NEVER re-sent!
        $this->assertSame(1, $modelBCallsByInput['Alpha 材料：旧模型下正向命中，新模型下反方向。']);
        $this->assertSame(2, $modelBCallsByInput['Beta 材料：旧模型下反方向，新模型下正向命中。']);

        // Worker restart recovery via retry endpoint when lock is free -> finishes remaining 2 batches and cuts over!
        $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson("/api/v1/ai-keys/embedding-reindex/{$runId}/retry")
            ->assertStatus(202);
        (new ReindexKnowledgeEmbeddingsJob($ws['tenant']->id, $runId, 0))
            ->handle(app(KnowledgeEmbeddingReindexService::class));

        $finalRun = $run->fresh();
        $this->assertSame('completed', $finalRun->status);
        $this->assertSame(2, (int) $ws['tenant']->fresh()->active_embedding_generation);
        // Alpha and Beta were STILL never re-sent during restart recovery!
        $this->assertSame(1, $modelBCallsByInput['Alpha 材料：旧模型下正向命中，新模型下反方向。']);
        $this->assertSame(2, $modelBCallsByInput['Beta 材料：旧模型下反方向，新模型下正向命中。']);

        // Now start a second transition (Gen 2 -> Gen 3, dashscope / text-embedding-v3), run 1 batch, then cancel!
        $targetC = [
            'provider' => 'dashscope',
            'base_url' => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
            'model' => 'text-embedding-v3',
            'api_key' => 'sk-test-model-c-cancel',
        ];
        $previewC = $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex/preview', $targetC)
            ->assertOk()
            ->json('data');
        $runCId = (int) $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex', $targetC + [
                'confirmation_token' => $previewC['confirmation_token'],
                'confirmed' => true,
            ])
            ->assertStatus(202)
            ->json('data.id');

        TenantContext::set($ws['tenant']);
        app(KnowledgeEmbeddingReindexService::class)->processRun(
            KnowledgeEmbeddingReindexRun::withoutGlobalScopes()->findOrFail($runCId),
            maxBatches: 1,
        );
        $this->assertSame(
            1,
            KnowledgeChunkEmbedding::withoutGlobalScopes()
                ->where('tenant_id', $ws['tenant']->id)
                ->where('generation', 3)
                ->count(),
        );

        $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson("/api/v1/ai-keys/embedding-reindex/{$runCId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(2, (int) $ws['tenant']->fresh()->active_embedding_generation);
        $this->assertSame(
            0,
            KnowledgeChunkEmbedding::withoutGlobalScopes()
                ->where('tenant_id', $ws['tenant']->id)
                ->where('generation', 3)
                ->count(),
            'Cancelling a transition must purge all partial shadow generation vectors.',
        );
        $this->assertNull(DB::table('knowledge_embedding_reindex_runs')->where('id', $runCId)->value('encrypted_api_key'));
    }

    public function test_unknown_model_response_pauses_run_preserves_receipt_and_never_resends_on_job_replay_or_retry(): void
    {
        Queue::fake();
        $ws = $this->createOppositeVectorWorkspace('unknown-guard');

        $embedBatchCalls = 0;
        Http::fake(function (HttpClientRequest $request) use (&$embedBatchCalls) {
            $body = $request->data();
            $model = (string) ($body['model'] ?? '');
            if ($model === 'text-embedding-3-large') {
                $embedBatchCalls++;

                // 503 server error -> ModelEndpointClient classifies as status='unknown' (request may have been billed).
                return Http::response(['error' => ['message' => 'upstream gateway timeout']], 503);
            }

            return Http::response($this->oppositeEmbeddingHttpResponse($model, $body['input'] ?? []), 200);
        });

        $preview = $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex/preview', $this->targetModelBPayload('unknown-guard'))
            ->assertOk()
            ->json('data');

        $runId = (int) $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex', $this->targetModelBPayload('unknown-guard', [
                'confirmation_token' => $preview['confirmation_token'],
                'confirmed' => true,
            ]))
            ->assertStatus(202)
            ->json('data.id');

        (new ReindexKnowledgeEmbeddingsJob($ws['tenant']->id, $runId, 0))
            ->handle(app(KnowledgeEmbeddingReindexService::class));

        $paused = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()->findOrFail($runId);
        $this->assertSame('paused_unknown', $paused->status);
        $this->assertSame(1, $embedBatchCalls);
        $this->assertSame(1, (int) $ws['tenant']->fresh()->active_embedding_generation);

        $states = is_array($paused->batch_states) ? $paused->batch_states : [];
        $firstBatchState = reset($states);
        $this->assertIsArray($firstBatchState);
        $this->assertSame('unknown', $firstBatchState['status']);
        $this->assertSame('unknown', $firstBatchState['gateway']['status'] ?? null);

        // Status endpoint reports can_retry = false and can_cancel = true.
        $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->getJson('/api/v1/ai-keys/embedding-reindex')
            ->assertOk()
            ->assertJsonPath('data.run.status', 'paused_unknown')
            ->assertJsonPath('data.run.can_retry', false)
            ->assertJsonPath('data.run.can_cancel', true);

        // Replaying queue job or calling retry MUST produce 0 duplicate embedBatch calls!
        (new ReindexKnowledgeEmbeddingsJob($ws['tenant']->id, $runId, 0))
            ->handle(app(KnowledgeEmbeddingReindexService::class));
        $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson("/api/v1/ai-keys/embedding-reindex/{$runId}/retry")
            ->assertConflict();

        $this->assertSame(1, $embedBatchCalls, 'Unknown embedding batch must never be resent automatically or via retry.');

        // Explicit cancel cleans up transitional state and keeps Generation 1 intact.
        $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson("/api/v1/ai-keys/embedding-reindex/{$runId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
    }

    public function test_r6_workspace_purge_advances_epoch_cancels_queued_and_midflight_reindex_with_zero_extra_calls_and_isolates_other_workspace(): void
    {
        Queue::fake();
        $wsA = $this->createOppositeVectorWorkspace('purge-reindex-a');
        $wsB = $this->createOppositeVectorWorkspace('purge-reindex-b');

        // 1. Start reindex in Workspace A AND Workspace B.
        $previewA = $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex/preview', $this->targetModelBPayload('purge-reindex-a'))
            ->assertOk()
            ->json('data');
        $runAId = (int) $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex', $this->targetModelBPayload('purge-reindex-a', [
                'confirmation_token' => $previewA['confirmation_token'],
                'confirmed' => true,
            ]))
            ->assertStatus(202)
            ->json('data.id');

        $previewB = $this->actingInWorkspace($wsB['tenant'], $wsB['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex/preview', $this->targetModelBPayload('purge-reindex-b'))
            ->assertOk()
            ->json('data');
        $runBId = (int) $this->actingInWorkspace($wsB['tenant'], $wsB['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex', $this->targetModelBPayload('purge-reindex-b', [
                'confirmation_token' => $previewB['confirmation_token'],
                'confirmed' => true,
            ]))
            ->assertStatus(202)
            ->json('data.id');

        // Cross-workspace isolation: Workspace A cannot view, retry, or cancel Workspace B's run!
        $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->postJson("/api/v1/ai-keys/embedding-reindex/{$runBId}/cancel")
            ->assertNotFound();
        $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->postJson("/api/v1/ai-keys/embedding-reindex/{$runBId}/retry")
            ->assertNotFound();

        // RBAC boundaries in Workspace A:
        foreach ([$wsA['editor'], $wsA['member']] as $nonAdmin) {
            $this->actingInWorkspace($wsA['tenant'], $nonAdmin)
                ->getJson('/api/v1/ai-keys/embedding-reindex')
                ->assertForbidden();
            $this->actingInWorkspace($wsA['tenant'], $nonAdmin)
                ->postJson('/api/v1/ai-keys/embedding-reindex/preview', $this->targetModelBPayload('purge-reindex-a'))
                ->assertForbidden();
        }

        // 2. Execute R6 workspace purge on Workspace A before queued reindex job runs!
        $purgePreviewA = $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->getJson('/api/v1/knowledge/workspace-purge-preview')
            ->assertOk()
            ->json('data');
        $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->postJson('/api/v1/knowledge/workspace-purge', [
                'confirm_text' => $purgePreviewA['confirm_text'],
                'confirmation_token' => $purgePreviewA['confirmation_token'],
            ])
            ->assertOk();

        $this->assertSame(1, (int) $wsA['tenant']->fresh()->knowledge_purge_epoch);
        $this->assertSame('cancelled', KnowledgeEmbeddingReindexRun::withoutGlobalScopes()->findOrFail($runAId)->status);

        // Delayed job for Workspace A executes after purge -> 0 HTTP requests, 0 resurrected vectors!
        $wsACalls = 0;
        Http::fake(function (HttpClientRequest $request) use (&$wsACalls) {
            $auth = $request->header('Authorization')[0] ?? '';
            if (str_contains($auth, 'purge-reindex-a')) {
                $wsACalls++;
            }
            $body = $request->data();

            return Http::response($this->oppositeEmbeddingHttpResponse((string) ($body['model'] ?? ''), $body['input'] ?? []), 200);
        });

        (new ReindexKnowledgeEmbeddingsJob($wsA['tenant']->id, $runAId, 0))
            ->handle(app(KnowledgeEmbeddingReindexService::class));
        $this->assertSame(0, $wsACalls, 'Purged workspace delayed reindex job must send 0 model requests.');
        $this->assertSame(0, KnowledgeChunk::withoutGlobalScopes()->where('tenant_id', $wsA['tenant']->id)->count());
        $this->assertSame(0, KnowledgeChunkEmbedding::withoutGlobalScopes()->where('tenant_id', $wsA['tenant']->id)->count());

        // Meanwhile Workspace B's reindex completes cleanly and switches Workspace B to Gen 2 without touching Workspace A!
        (new ReindexKnowledgeEmbeddingsJob($wsB['tenant']->id, $runBId, 0))
            ->handle(app(KnowledgeEmbeddingReindexService::class));
        $this->assertSame('completed', KnowledgeEmbeddingReindexRun::withoutGlobalScopes()->findOrFail($runBId)->status);
        $this->assertSame(2, (int) $wsB['tenant']->fresh()->active_embedding_generation);
        $this->assertSame(1, (int) $wsA['tenant']->fresh()->active_embedding_generation);

        // 3. Mid-flight epoch advance test: seed 2 new documents in Workspace A (epoch=1), start reindex,
        //    and advance knowledge_purge_epoch during Batch 0's embedBatch call -> Batch 1 is NEVER sent!
        TenantContext::set($wsA['tenant']);
        $doc1 = $this->seedReadyDocument($wsA['base1'], $wsA['admin']->id, 'A 新材料 1');
        KnowledgeChunk::create([
            'tenant_id' => $wsA['tenant']->id,
            'document_id' => $doc1->id,
            'chunk_index' => 0,
            'content' => '第一篇重测材料',
            'embedding' => $this->unitAxis(0, +1.0),
        ]);
        $doc1->update(['chunk_count' => 1]);

        $doc2 = $this->seedReadyDocument($wsA['base1'], $wsA['admin']->id, 'A 新材料 2');
        KnowledgeChunk::create([
            'tenant_id' => $wsA['tenant']->id,
            'document_id' => $doc2->id,
            'chunk_index' => 0,
            'content' => '第二篇重测材料',
            'embedding' => $this->unitAxis(0, +1.0),
        ]);
        $doc2->update(['chunk_count' => 1]);
        TenantContext::forget();

        $midFlightCalls = 0;
        $epochMockProvider = $this->createMock(AiProvider::class);
        $epochMockProvider->expects($this->once())->method('embedBatch')->willReturnCallback(
            function (array $texts) use ($wsA, &$midFlightCalls): array {
                $midFlightCalls++;
                // Simulate concurrent R6 purge advancing knowledge_purge_epoch while Batch 0 is in flight.
                $wsA['tenant']->fresh()->update(['knowledge_purge_epoch' => 2]);

                return [
                    'embeddings' => array_fill(0, count($texts), $this->unitAxis(0, -1.0)),
                    'provider' => 'openai',
                    'model' => 'text-embedding-3-large',
                ];
            },
        );
        $this->app->instance(AiProvider::class, $epochMockProvider);

        $previewA2 = $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex/preview', $this->targetModelBPayload('purge-reindex-a'))
            ->assertOk()
            ->json('data');
        $runA2Id = (int) $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->postJson('/api/v1/ai-keys/embedding-reindex', $this->targetModelBPayload('purge-reindex-a', [
                'confirmation_token' => $previewA2['confirmation_token'],
                'confirmed' => true,
            ]))
            ->assertStatus(202)
            ->json('data.id');

        (new ReindexKnowledgeEmbeddingsJob($wsA['tenant']->id, $runA2Id, 1))
            ->handle(app(KnowledgeEmbeddingReindexService::class));

        $this->assertSame(1, $midFlightCalls, 'Batch 2 must never be sent after knowledge_purge_epoch advances.');
        $abortedRun = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()->findOrFail($runA2Id);
        $this->assertSame('cancelled', $abortedRun->status);
        $this->assertSame(
            0,
            KnowledgeChunkEmbedding::withoutGlobalScopes()
                ->where('tenant_id', $wsA['tenant']->id)
                ->where('generation', $abortedRun->target_generation)
                ->count(),
        );
        $this->assertSame('text-embedding-3-small', app(ModelConfiguration::class)->active('embedding', $wsA['tenant']->id)->metadata['model']);
    }

    public function test_machine_api_tokens_and_invalid_1536_vectors_are_rejected_without_corrupting_active_generation(): void
    {
        Queue::fake();
        $tenant = Tenant::create([
            'name' => '机器令牌与坏向量边界工作区',
            'subdomain' => 'machine-bad-vec',
            'plan' => 'basic',
            'status' => 'active',
        ]);
        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'admin',
            'email' => 'machine-admin@example.com',
        ]);

        // 1. Machine API token (even with all business scopes) cannot access embedding-reindex credential endpoints.
        $allScopes = app(\App\Services\Api\ApiTokenService::class)->getAvailableScopes();
        $machineToken = $admin->createToken('integration-token', $allScopes)->plainTextToken;
        foreach ([
            ['GET', '/api/v1/ai-keys/embedding-reindex'],
            ['POST', '/api/v1/ai-keys/embedding-reindex/preview'],
            ['POST', '/api/v1/ai-keys/embedding-reindex'],
        ] as [$method, $uri]) {
            $this->withHeader('X-Tenant', $tenant->subdomain)
                ->withToken($machineToken)
                ->json($method, $uri, $this->targetModelBPayload('machine-bad-vec'))
                ->assertForbidden();
        }

        // 2. Bad 1536-dim vector returned by target model during reindex fails closed without touching Generation 1!
        $this->withoutToken();
        $this->app['auth']->forgetGuards();
        TenantContext::set($tenant);
        app(ModelConfiguration::class)->save($tenant->id, [
            'slot' => 'embedding',
            'provider' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'text-embedding-3-small',
            'api_key' => 'sk-test-good-a',
        ]);
        $project = Project::create(['tenant_id' => $tenant->id, 'owner_id' => $admin->id, 'name' => '坏向量项目']);
        $base = KnowledgeBase::create(['tenant_id' => $tenant->id, 'project_id' => $project->id, 'name' => '坏向量知识库', 'status' => 'active']);
        $doc = $this->seedReadyDocument($base, $admin->id, '完好材料');
        $chunk = KnowledgeChunk::create([
            'tenant_id' => $tenant->id,
            'document_id' => $doc->id,
            'chunk_index' => 0,
            'content' => '完好 1024 维切片正文',
            'embedding' => $this->unitAxis(0, +1.0),
        ]);
        $doc->update(['chunk_count' => 1]);
        TenantContext::forget();

        Http::fake([
            '*/embeddings' => Http::response([
                'id' => 'bad-dim-1',
                'object' => 'list',
                'data' => [
                    ['index' => 0, 'embedding' => array_fill(0, 1536, 0.1)],
                ],
                'usage' => ['prompt_tokens' => 8, 'total_tokens' => 8],
            ], 200),
        ]);

        $preview = $this->actingInWorkspace($tenant, $admin)
            ->postJson('/api/v1/ai-keys/embedding-reindex/preview', $this->targetModelBPayload('machine-bad-vec'))
            ->assertOk()
            ->json('data');
        $runId = (int) $this->actingInWorkspace($tenant, $admin)
            ->postJson('/api/v1/ai-keys/embedding-reindex', $this->targetModelBPayload('machine-bad-vec', [
                'confirmation_token' => $preview['confirmation_token'],
                'confirmed' => true,
            ]))
            ->assertStatus(202)
            ->json('data.id');

        (new ReindexKnowledgeEmbeddingsJob($tenant->id, $runId, 0))
            ->handle(app(KnowledgeEmbeddingReindexService::class));

        $failed = KnowledgeEmbeddingReindexRun::withoutGlobalScopes()->findOrFail($runId);
        $this->assertSame('failed', $failed->status);
        $this->assertStringContainsString('1024', (string) $failed->error_message);
        $this->assertSame(1, (int) $tenant->fresh()->active_embedding_generation);
        $this->assertSame(1, (int) $chunk->fresh()->embedding_generation);
        $this->assertSame(0, KnowledgeChunkEmbedding::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('generation', 2)->count());
    }
}
