<?php

namespace Tests\Feature;

use App\Exceptions\IngestionFailure;
use App\Exceptions\KnowledgeDocumentUnavailable;
use App\Jobs\IngestKnowledgeDocumentJob;
use App\Models\AdminActivityLog;
use App\Models\Article;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\ModelCallLog;
use App\Models\Project;
use App\Models\SkillExecution;
use App\Models\Tenant;
use App\Models\TenantAiKey;
use App\Models\User;
use App\Services\AI\ModelConfiguration;
use App\Services\Billing\AssistUsageRecorder;
use App\Services\Contracts\AiProvider;
use App\Services\DTOs\AiProviderCallResult;
use App\Services\Knowledge\DocumentIngestionService;
use App\Services\Knowledge\PendingEmbeddingResponse;
use App\Services\Knowledge\WorkspaceKnowledgePurge;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\UsesWorkspaceModels;
use Tests\TestCase;

class WorkspaceKnowledgePurgeTest extends TestCase
{
    use RefreshDatabase, UsesWorkspaceModels;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        Http::preventStrayRequests();
        config(['app.tenant_domain' => 'geo.example.test']);
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        parent::tearDown();
    }

    /**
     * Build a workspace with 2 projects, knowledge bases, real private files
     * (source/pages/receipts), chunks, articles, AI keys, and model usage ledgers.
     *
     * @return array{
     *   tenant: Tenant,
     *   admin: User,
     *   editor: User,
     *   member: User,
     *   projects: list<Project>,
     *   bases: list<KnowledgeBase>,
     *   documents: list<KnowledgeDocument>,
     *   articles: list<Article>,
     *   call_logs: list<ModelCallLog>,
     *   executions: list<SkillExecution>,
     *   ai_key_ids: list<int>
     * }
     */
    private function createPopulatedWorkspace(string $slug): array
    {
        $tenant = Tenant::create([
            'name' => '工作区 '.$slug,
            'subdomain' => $slug,
            'plan' => 'basic',
            'status' => 'active',
        ]);
        TenantContext::set($tenant);
        $this->configureWorkspaceModelSlots($tenant);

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

        $projects = [];
        $bases = [];
        $documents = [];
        $articles = [];
        $callLogs = [];
        $executions = [];

        foreach ([1, 2] as $index) {
            $project = Project::create([
                'tenant_id' => $tenant->id,
                'owner_id' => $admin->id,
                'name' => "{$slug} 项目 {$index}",
                'status' => 'active',
            ]);
            $projects[] = $project;

            $base = KnowledgeBase::create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'name' => "{$slug} 知识库 {$index}",
                'status' => 'active',
            ]);
            $bases[] = $base;

            $doc = $this->seedDocument($base, "{$slug} 材料 {$index}-1", 'ready', 'upload', $admin->id);
            $this->seedChunk($doc, 0, "{$slug} 独占检索事实段落 {$index}-1：精密制造交付周期为 14 天。");
            $documents[] = $doc;

            $urlDoc = $this->seedDocument($base, "{$slug} 网页材料 {$index}-2", 'ready', 'url', $admin->id);
            $this->seedChunk($urlDoc, 0, "{$slug} 网页检索事实段落 {$index}-2：质保覆盖 36 个月。");
            $documents[] = $urlDoc;

            $articles[] = Article::create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'title' => "{$slug} 保留文章 {$index}",
                'body_markdown' => "# {$slug} 文章正文 {$index}",
                'status' => 'draft',
                'source_type' => 'manual',
                'metadata' => [],
            ]);

            $log = app(AssistUsageRecorder::class)->record(
                $project->id,
                $admin->id,
                new AiProviderCallResult(
                    success: true,
                    provider: 'custom',
                    model: 'test-embedding',
                    promptTokens: 120 * $index,
                    completionTokens: 0,
                    totalTokens: 120 * $index,
                    gateway: ['request_id' => "req-{$slug}-{$index}", 'status' => 'succeeded'],
                ),
                'ai-assist-kb-embedding',
                '知识库向量化',
                metadata: ['sentinel' => "{$slug}-{$index}"],
            );
            $this->assertNotNull($log);
            $callLogs[] = $log;
            $executions[] = SkillExecution::withoutGlobalScopes()->findOrFail($log->skill_execution_id);
        }

        $aiKeyIds = TenantAiKey::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        TenantContext::forget();

        return [
            'tenant' => $tenant->fresh(),
            'admin' => $admin,
            'editor' => $editor,
            'member' => $member,
            'projects' => $projects,
            'bases' => $bases,
            'documents' => $documents,
            'articles' => $articles,
            'call_logs' => $callLogs,
            'executions' => $executions,
            'ai_key_ids' => $aiKeyIds,
        ];
    }

    private function seedDocument(
        KnowledgeBase $base,
        string $title,
        string $status = 'ready',
        string $source = 'upload',
        ?int $uploadedBy = null,
    ): KnowledgeDocument {
        TenantContext::set($base->tenant);
        $document = app(ModelConfiguration::class)->createDocument([
            'tenant_id' => $base->tenant_id,
            'knowledge_base_id' => $base->id,
            'project_id' => $base->project_id,
            'uploaded_by' => $uploadedBy,
            'title' => $title,
            'source_type' => $source,
            'source_url' => $source === 'url' ? 'https://example.com/material-'.$base->id : null,
            'mime_type' => 'text/plain',
            'file_size' => 128,
            'status' => $status,
            'review_status' => 'approved',
        ]);
        if ($source !== 'url') {
            $filePath = $document->storageDirectory().'/source.txt';
            $document->update(['file_path' => $filePath]);
            Storage::disk('local')->put($filePath, "私有原文：{$title}");
        }
        Storage::disk('local')->put($document->storageDirectory().'/pages/p1.jpg', "私有页图：{$title}");
        (new PendingEmbeddingResponse($document, 'batch-0'))->save([
            'embeddings' => [array_pad([1.0], 1024, 0.0)],
            'provider' => 'custom',
            'model' => 'test-embedding',
        ]);

        return $document->fresh();
    }

    private function seedChunk(KnowledgeDocument $document, int $index, string $content): KnowledgeChunk
    {
        $chunk = KnowledgeChunk::create([
            'tenant_id' => $document->tenant_id,
            'document_id' => $document->id,
            'chunk_index' => $index,
            'section_title' => '核心事实',
            'content' => $content,
            'token_count' => 16,
            'embedding' => array_pad([0.75, 0.25], 1024, 0.0),
        ]);
        $document->update(['chunk_count' => $document->chunks()->count()]);

        return $chunk;
    }

    private function actingInWorkspace(Tenant $tenant, User $user, array $abilities = ['*']): self
    {
        Sanctum::actingAs($user, $abilities);

        return $this
            ->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain);
    }

    private function fetchPreview(Tenant $tenant, User $user): array
    {
        return $this->actingInWorkspace($tenant, $user)
            ->getJson('/api/v1/knowledge/workspace-purge-preview')
            ->assertOk()
            ->json('data');
    }

    public function test_workspace_purge_clears_all_projects_materials_and_files_in_workspace_a_while_preserving_sentinels_and_workspace_b(): void
    {
        $wsA = $this->createPopulatedWorkspace('ws-purge-a');
        $wsB = $this->createPopulatedWorkspace('ws-purge-b');

        $disk = Storage::disk('local');
        foreach ($wsA['documents'] as $doc) {
            $this->assertTrue($disk->directoryExists($doc->storageDirectory()));
        }
        foreach ($wsB['documents'] as $doc) {
            $this->assertTrue($disk->directoryExists($doc->storageDirectory()));
        }

        // Preview reflects all 2 projects, 2 knowledge bases, 4 documents, 4 chunks in Workspace A,
        // even when X-Project-Id points to only Project 1.
        $previewA = $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->withHeader('X-Project-Id', (string) $wsA['projects'][0]->id)
            ->getJson('/api/v1/knowledge/workspace-purge-preview')
            ->assertOk()
            ->assertJsonPath('data.workspace.id', $wsA['tenant']->id)
            ->assertJsonPath('data.workspace.subdomain', 'ws-purge-a')
            ->assertJsonPath('data.actor.id', $wsA['admin']->id)
            ->assertJsonPath('data.counts.projects_count', 2)
            ->assertJsonPath('data.counts.knowledge_bases_count', 2)
            ->assertJsonPath('data.counts.documents_count', 4)
            ->assertJsonPath('data.counts.chunks_count', 4)
            ->assertJsonPath('data.counts.processing_documents_count', 0)
            ->assertJsonPath('data.confirm_text', '清空 ws-purge-a 知识材料')
            ->json('data');

        $purgeResponse = $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->withHeader('X-Project-Id', (string) $wsA['projects'][0]->id)
            ->postJson('/api/v1/knowledge/workspace-purge', [
                'confirm_text' => $previewA['confirm_text'],
                'confirmation_token' => $previewA['confirmation_token'],
            ])
            ->assertOk()
            ->assertJsonPath('data.already_empty', false)
            ->assertJsonPath('data.purged_projects_count', 2)
            ->assertJsonPath('data.purged_documents_count', 4)
            ->assertJsonPath('data.purged_chunks_count', 4)
            ->assertJsonPath('data.knowledge_bases_retained_count', 2);

        $this->assertSame(1, (int) $purgeResponse->json('data.purge_epoch'));
        $this->assertSame(1, (int) $wsA['tenant']->fresh()->knowledge_purge_epoch);
        $this->assertSame(0, (int) $wsB['tenant']->fresh()->knowledge_purge_epoch);

        // 1. All documents, chunks, and private directories in Workspace A are gone across BOTH projects.
        $this->assertSame(0, KnowledgeDocument::withoutGlobalScopes()->where('tenant_id', $wsA['tenant']->id)->count());
        $this->assertSame(0, KnowledgeChunk::withoutGlobalScopes()->where('tenant_id', $wsA['tenant']->id)->count());
        foreach ($wsA['documents'] as $doc) {
            $this->assertFalse($disk->directoryExists($doc->storageDirectory()));
        }
        $this->assertFalse($disk->directoryExists('knowledge/'.$wsA['tenant']->id));

        // 2. Real retrieval across BOTH projects in Workspace A returns empty hits; Workspace B still retrieves hits.
        foreach ($wsA['bases'] as $idx => $baseA) {
            $searchA = $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
                ->withHeader('X-Project-Id', (string) $baseA->project_id)
                ->postJson("/api/v1/knowledge-bases/{$baseA->id}/search-test", [
                    'query' => '精密制造交付周期',
                    'top_k' => 5,
                ], ['X-Idempotency-Key' => "search-after-purge-a-{$idx}"])
                ->assertOk();
            $this->assertSame([], $searchA->json('data.hits'));
            $this->assertSame(0, $searchA->json('data.meta.total_hits'));
        }

        $baseB0 = $wsB['bases'][0];
        $searchB = $this->actingInWorkspace($wsB['tenant'], $wsB['admin'])
            ->withHeader('X-Project-Id', (string) $baseB0->project_id)
            ->postJson("/api/v1/knowledge-bases/{$baseB0->id}/search-test", [
                'query' => '精密制造交付周期',
                'top_k' => 5,
            ], ['X-Idempotency-Key' => 'search-after-purge-b-0'])
            ->assertOk();
        $this->assertGreaterThanOrEqual(2, $searchB->json('data.meta.total_hits'));

        // 3. Workspace A projects, KB empty shells, articles, AI keys (decrypted secret intact), and usage logs are 100% preserved.
        foreach ($wsA['projects'] as $project) {
            $this->assertDatabaseHas('projects', ['id' => $project->id, 'tenant_id' => $wsA['tenant']->id, 'deleted_at' => null]);
        }
        foreach ($wsA['bases'] as $base) {
            $this->assertDatabaseHas('knowledge_bases', ['id' => $base->id, 'tenant_id' => $wsA['tenant']->id, 'status' => 'active']);
        }
        foreach ($wsA['articles'] as $article) {
            $this->assertDatabaseHas('articles', ['id' => $article->id, 'tenant_id' => $wsA['tenant']->id, 'title' => $article->title]);
        }
        foreach ($wsA['ai_key_ids'] as $keyId) {
            $key = TenantAiKey::withoutGlobalScopes()->find($keyId);
            $this->assertNotNull($key);
            $this->assertTrue($key->is_active);
            $this->assertStringStartsWith('sk-test-', $key->getDecryptedKey());
        }
        foreach ($wsA['call_logs'] as $callLog) {
            // Note: search-test above also recorded query usage, so verify original ledger rows are still intact.
            $this->assertDatabaseHas('model_call_logs', [
                'id' => $callLog->id,
                'tenant_id' => $wsA['tenant']->id,
                'total_tokens' => $callLog->total_tokens,
            ]);
        }
        foreach ($wsA['executions'] as $execution) {
            $this->assertDatabaseHas('skill_executions', ['id' => $execution->id, 'project_id' => $execution->project_id]);
        }

        // 4. Workspace B database rows and disk files (source, page image, receipt) are 100% untouched.
        $this->assertSame(4, KnowledgeDocument::withoutGlobalScopes()->where('tenant_id', $wsB['tenant']->id)->count());
        $this->assertSame(4, KnowledgeChunk::withoutGlobalScopes()->where('tenant_id', $wsB['tenant']->id)->count());
        foreach ($wsB['documents'] as $docB) {
            if ($docB->file_path) {
                $disk->assertExists($docB->file_path);
            }
            $disk->assertExists($docB->storageDirectory().'/pages/p1.jpg');
            $this->assertNotNull((new PendingEmbeddingResponse($docB, 'batch-0'))->read());
        }

        // 5. Sensitive action audit is recorded without leaking AI key secrets.
        $audit = AdminActivityLog::query()
            ->where('tenant_id', $wsA['tenant']->id)
            ->where('action', 'workspace_knowledge.purged')
            ->latest('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('sk-test-', (string) $audit->details);

        // 6. Repeating workspace purge on the now-empty workspace is idempotent (200 OK).
        $repeat = $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->postJson('/api/v1/knowledge/workspace-purge', [
                'confirm_text' => $previewA['confirm_text'],
                'confirmation_token' => $previewA['confirmation_token'],
            ])
            ->assertOk()
            ->assertJsonPath('data.already_empty', true)
            ->assertJsonPath('data.purged_documents_count', 0)
            ->assertJsonPath('data.purged_chunks_count', 0)
            ->assertJsonPath('data.knowledge_bases_retained_count', 2);
        $this->assertSame(1, (int) $repeat->json('data.purge_epoch'));

        Http::assertNothingSent();
    }

    public function test_missing_wrong_or_mismatched_confirmation_is_rejected_with_422_and_zero_side_effects(): void
    {
        $wsA = $this->createPopulatedWorkspace('confirm-a');
        $wsB = $this->createPopulatedWorkspace('confirm-b');

        $previewA = $this->fetchPreview($wsA['tenant'], $wsA['admin']);
        $previewB = $this->fetchPreview($wsB['tenant'], $wsB['admin']);
        $otherAdminA = User::factory()->create([
            'tenant_id' => $wsA['tenant']->id,
            'role' => 'admin',
            'email' => 'second-admin@example.com',
        ]);

        // Missing confirm_text / confirmation_token
        $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->postJson('/api/v1/knowledge/workspace-purge', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirm_text', 'confirmation_token']);

        // Wrong confirm_text
        $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->postJson('/api/v1/knowledge/workspace-purge', [
                'confirm_text' => '清空知识材料',
                'confirmation_token' => $previewA['confirmation_token'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirm_text']);

        // Workspace B's confirm_text or token submitted to Workspace A
        $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->postJson('/api/v1/knowledge/workspace-purge', [
                'confirm_text' => $previewB['confirm_text'],
                'confirmation_token' => $previewB['confirmation_token'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirm_text']);

        $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->postJson('/api/v1/knowledge/workspace-purge', [
                'confirm_text' => $previewA['confirm_text'],
                'confirmation_token' => $previewB['confirmation_token'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirmation_token']);

        // Another admin in the same workspace cannot reuse User 1's confirmation_token
        $this->actingInWorkspace($wsA['tenant'], $otherAdminA)
            ->postJson('/api/v1/knowledge/workspace-purge', [
                'confirm_text' => $previewA['confirm_text'],
                'confirmation_token' => $previewA['confirmation_token'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirmation_token']);

        // Expired confirmation_token
        $this->travel(16)->minutes();
        $this->actingInWorkspace($wsA['tenant'], $wsA['admin'])
            ->postJson('/api/v1/knowledge/workspace-purge', [
                'confirm_text' => $previewA['confirm_text'],
                'confirmation_token' => $previewA['confirmation_token'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirmation_token']);
        $this->travelBack();

        $this->assertSame(0, (int) $wsA['tenant']->fresh()->knowledge_purge_epoch);
        $this->assertSame(4, KnowledgeDocument::withoutGlobalScopes()->where('tenant_id', $wsA['tenant']->id)->count());
        $this->assertSame(4, KnowledgeChunk::withoutGlobalScopes()->where('tenant_id', $wsA['tenant']->id)->count());
        foreach ($wsA['documents'] as $doc) {
            $this->assertTrue(Storage::disk('local')->directoryExists($doc->storageDirectory()));
        }
    }

    public function test_non_admin_roles_and_read_only_machine_scopes_are_rejected_with_403(): void
    {
        $ws = $this->createPopulatedWorkspace('rbac-ws');
        $adminPreview = $this->fetchPreview($ws['tenant'], $ws['admin']);

        foreach ([$ws['editor'], $ws['member']] as $unprivileged) {
            $this->actingInWorkspace($ws['tenant'], $unprivileged)
                ->getJson('/api/v1/knowledge/workspace-purge-preview')
                ->assertForbidden();

            $this->actingInWorkspace($ws['tenant'], $unprivileged)
                ->postJson('/api/v1/knowledge/workspace-purge', [
                    'confirm_text' => $adminPreview['confirm_text'],
                    'confirmation_token' => $adminPreview['confirmation_token'],
                ])
                ->assertForbidden();
        }

        // Read-only machine token lacks scope:knowledge:write
        $this->actingInWorkspace($ws['tenant'], $ws['admin'], ['knowledge:read'])
            ->getJson('/api/v1/knowledge/workspace-purge-preview')
            ->assertForbidden();

        $this->actingInWorkspace($ws['tenant'], $ws['admin'], ['knowledge:read'])
            ->postJson('/api/v1/knowledge/workspace-purge', [
                'confirm_text' => $adminPreview['confirm_text'],
                'confirmation_token' => $adminPreview['confirmation_token'],
            ])
            ->assertForbidden();

        $this->assertSame(4, KnowledgeDocument::withoutGlobalScopes()->where('tenant_id', $ws['tenant']->id)->count());
    }

    public function test_live_locked_document_rejects_workspace_purge_with_409_without_partial_deletion(): void
    {
        $ws = $this->createPopulatedWorkspace('live-lock-ws');
        $busyDoc = $this->seedDocument($ws['bases'][1], '正在解析材料', 'processing', 'upload', $ws['admin']->id);

        $preview = $this->fetchPreview($ws['tenant'], $ws['admin']);
        $this->assertSame(1, $preview['counts']['processing_documents_count']);
        $this->assertSame(5, $preview['counts']['documents_count']);

        // 1. Separate OS process holds real flock on project 2's document.
        // Project 1's materials and files must NOT be partially deleted!
        Storage::disk('local')->makeDirectory('.knowledge-locks');
        $lockPath = Storage::disk('local')->path('.knowledge-locks/'.$ws['tenant']->id.'-document-'.$busyDoc->id.'.lock');
        $script = <<<'PHP'
$lock = fopen($argv[1], 'c+b');
if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) exit(2);
fwrite(STDOUT, "locked\n");
fflush(STDOUT);
while (true) usleep(10000);
PHP;
        $worker = new Process([PHP_BINARY, '-r', $script, $lockPath]);
        $worker->setTimeout(10);
        $worker->start();
        try {
            $this->assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, "locked\n")));
            $this->actingInWorkspace($ws['tenant'], $ws['admin'])
                ->postJson('/api/v1/knowledge/workspace-purge', [
                    'confirm_text' => $preview['confirm_text'],
                    'confirmation_token' => $preview['confirmation_token'],
                ])
                ->assertConflict();

            $this->assertSame(0, (int) $ws['tenant']->fresh()->knowledge_purge_epoch);
            $this->assertSame(5, KnowledgeDocument::withoutGlobalScopes()->where('tenant_id', $ws['tenant']->id)->count());
            foreach ($ws['documents'] as $doc) {
                $this->assertSame('ready', $doc->fresh()->status);
                $this->assertTrue(Storage::disk('local')->directoryExists($doc->storageDirectory()));
            }
        } finally {
            $worker->stop(0.1);
        }

        // 2. In-process live ingestion mid-embedBatch also rejects workspace purge with 409,
        // finishes without resending, and can then be purged cleanly once lock is released.
        $pendingDoc = $this->seedDocument($ws['bases'][0], '同进程向量化中材料', 'pending', 'upload', $ws['admin']->id);
        $provider = $this->createMock(AiProvider::class);
        $provider->expects($this->once())->method('embedBatch')->willReturnCallback(function (array $texts) use ($ws, $preview) {
            $this->actingInWorkspace($ws['tenant'], $ws['admin'])
                ->postJson('/api/v1/knowledge/workspace-purge', [
                    'confirm_text' => $preview['confirm_text'],
                    'confirmation_token' => $preview['confirmation_token'],
                ])
                ->assertConflict();
            TenantContext::set($ws['tenant']);

            return ['embeddings' => array_fill(0, count($texts), array_pad([1.0], 1024, 0.0))];
        });

        TenantContext::set($ws['tenant']);
        $ingested = (new DocumentIngestionService($provider))->process($pendingDoc);
        $this->assertSame('ready', $ingested->status);

        // Once the worker exits and releases the lock, workspace purge succeeds.
        $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson('/api/v1/knowledge/workspace-purge', [
                'confirm_text' => $preview['confirm_text'],
                'confirmation_token' => $preview['confirmation_token'],
            ])
            ->assertOk()
            ->assertJsonPath('data.purged_documents_count', 6);

        $this->assertSame(0, KnowledgeDocument::withoutGlobalScopes()->where('tenant_id', $ws['tenant']->id)->count());
        $this->assertFalse(Storage::disk('local')->directoryExists('knowledge/'.$ws['tenant']->id));
    }

    public function test_disk_cleanup_failure_keeps_deleting_state_blocks_new_registration_and_retries_to_completion(): void
    {
        foreach (['false', 'throw'] as $mode) {
            $ws = $this->createPopulatedWorkspace('disk-fail-'.$mode);
            $preview = $this->fetchPreview($ws['tenant'], $ws['admin']);

            $realDisk = Storage::disk('local');
            $secondDocDir = $ws['documents'][1]->storageDirectory();
            $failingDisk = Mockery::mock($realDisk);
            $failingDisk->shouldReceive('deleteDirectory')->andReturnUsing(
                function (string $path) use ($realDisk, $secondDocDir, $mode): bool {
                    if ($path === $secondDocDir) {
                        if ($mode === 'throw') {
                            throw new \RuntimeException('simulated disk cleanup error');
                        }

                        return false;
                    }

                    return $realDisk->deleteDirectory($path);
                }
            );

            Storage::set('local', $failingDisk);
            try {
                $this->actingInWorkspace($ws['tenant'], $ws['admin'])
                    ->postJson('/api/v1/knowledge/workspace-purge', [
                        'confirm_text' => $preview['confirm_text'],
                        'confirmation_token' => $preview['confirmation_token'],
                    ])
                    ->assertStatus(503)
                    ->assertJsonFragment(['message' => '工作区知识材料文件尚未清理完成，记录已保留；请稍后重试清空。']);
            } finally {
                Storage::set('local', $realDisk);
            }

            // Epoch advanced and all workspace documents stay in deleting state.
            $this->assertSame(1, (int) $ws['tenant']->fresh()->knowledge_purge_epoch);
            foreach ($ws['documents'] as $doc) {
                $this->assertDatabaseHas('knowledge_documents', [
                    'id' => $doc->id,
                    'status' => 'deleting',
                ]);
            }

            // Preview reports deleting_documents_count so the UI surfaces incomplete cleanup.
            $retryPreview = $this->fetchPreview($ws['tenant'], $ws['admin']);
            $this->assertSame(4, $retryPreview['counts']['deleting_documents_count']);

            // New upload registration is blocked with 409 while workspace purge cleanup is incomplete.
            $this->actingInWorkspace($ws['tenant'], $ws['admin'])
                ->withHeader('X-Project-Id', (string) $ws['projects'][0]->id)
                ->post('/api/v1/knowledge-bases/'.$ws['bases'][0]->id.'/documents', [
                    'file' => UploadedFile::fake()->createWithContent('blocked.txt', 'blocked during incomplete purge'),
                    'project_id' => $ws['projects'][0]->id,
                ], ['Accept' => 'application/json', 'X-Idempotency-Key' => 'blocked-upload-'.$mode])
                ->assertConflict();

            // Delayed job on a deleting document makes zero model calls and cannot revive it.
            $provider = $this->createMock(AiProvider::class);
            $provider->expects($this->never())->method('embedBatch');
            $job = new IngestKnowledgeDocumentJob($ws['tenant']->id, $ws['documents'][1]->id, 0);
            $job->handle(new DocumentIngestionService($provider));
            $job->failed(new \RuntimeException('delayed worker error'));
            $this->assertDatabaseHas('knowledge_documents', ['id' => $ws['documents'][1]->id, 'status' => 'deleting']);

            // Retrying workspace purge with the original confirmation credentials finishes cleanup.
            $this->actingInWorkspace($ws['tenant'], $ws['admin'])
                ->postJson('/api/v1/knowledge/workspace-purge', [
                    'confirm_text' => $preview['confirm_text'],
                    'confirmation_token' => $preview['confirmation_token'],
                ])
                ->assertOk()
                ->assertJsonPath('data.already_empty', false)
                ->assertJsonPath('data.purged_documents_count', 4);

            $this->assertSame(0, KnowledgeDocument::withoutGlobalScopes()->where('tenant_id', $ws['tenant']->id)->count());
            $this->assertSame(0, KnowledgeChunk::withoutGlobalScopes()->where('tenant_id', $ws['tenant']->id)->count());
            $this->assertFalse($realDisk->directoryExists('knowledge/'.$ws['tenant']->id));

            // After retry completes, normal material upload works again with the new purge_epoch.
            $uploaded = $this->actingInWorkspace($ws['tenant'], $ws['admin'])
                ->withHeader('X-Project-Id', (string) $ws['projects'][0]->id)
                ->post('/api/v1/knowledge-bases/'.$ws['bases'][0]->id.'/documents', [
                    'file' => UploadedFile::fake()->createWithContent('fresh.txt', 'fresh material after purge'),
                    'project_id' => $ws['projects'][0]->id,
                ], ['Accept' => 'application/json', 'X-Idempotency-Key' => 'fresh-upload-'.$mode])
                ->assertAccepted();
            $this->assertSame(
                (int) $ws['tenant']->fresh()->knowledge_purge_epoch,
                (int) KnowledgeDocument::withoutGlobalScopes()->findOrFail($uploaded->json('data.id'))->purge_epoch,
            );
        }
    }

    public function test_delayed_and_mid_flight_jobs_detect_new_epoch_never_revive_materials_and_never_resend_unknown_calls(): void
    {
        $ws = $this->createPopulatedWorkspace('epoch-race-ws');
        $base = $ws['bases'][0];

        // 1. Queued job created before workspace purge runs after purge: 0 model calls, 0 resurrected rows/files.
        $queuedUpload = $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->withHeader('X-Project-Id', (string) $base->project_id)
            ->post('/api/v1/knowledge-bases/'.$base->id.'/documents', [
                'file' => UploadedFile::fake()->createWithContent('queued.txt', str_repeat('排队等待解析的材料正文。', 20)),
                'project_id' => $base->project_id,
            ], ['Accept' => 'application/json', 'X-Idempotency-Key' => 'queued-before-purge'])
            ->assertAccepted();
        $queuedDocId = (int) $queuedUpload->json('data.id');
        $queuedDocDir = KnowledgeDocument::withoutGlobalScopes()->findOrFail($queuedDocId)->storageDirectory();
        $pushedJob = collect(Queue::pushed(IngestKnowledgeDocumentJob::class))
            ->first(fn (IngestKnowledgeDocumentJob $job) => $job->documentId === $queuedDocId);
        $this->assertNotNull($pushedJob);
        $this->assertSame(0, $pushedJob->purgeEpoch);

        $preview = $this->fetchPreview($ws['tenant'], $ws['admin']);
        $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson('/api/v1/knowledge/workspace-purge', [
                'confirm_text' => $preview['confirm_text'],
                'confirmation_token' => $preview['confirmation_token'],
            ])
            ->assertOk();

        $neverProvider = $this->createMock(AiProvider::class);
        $neverProvider->expects($this->never())->method('embedBatch');
        $pushedJob->handle(new DocumentIngestionService($neverProvider));
        $pushedJob->failed(new \RuntimeException('late timeout'));
        $this->assertSame(0, KnowledgeDocument::withoutGlobalScopes()->where('tenant_id', $ws['tenant']->id)->count());
        $this->assertFalse(Storage::disk('local')->directoryExists($queuedDocDir));

        // 2. Mid-flight multi-batch job: suppose batch 0 completed (or returned unknown), and before batch 1 / chunk write,
        // the workspace epoch advances. The job aborts immediately with 0 extra model calls, 0 chunks, and 0 receipt files.
        $multiBatchText = implode("\n\n", array_map(
            fn (int $n) => str_repeat("第 {$n} 段独立知识材料内容。", 130),
            range(1, 12),
        ));
        TenantContext::set($ws['tenant']);
        $inFlightDoc = (new DocumentIngestionService($neverProvider))->stageText($base->id, '多批次在途材料', $multiBatchText);
        $this->assertSame(1, (int) $inFlightDoc->purge_epoch);

        $batchCalls = 0;
        $epochAdvancingProvider = $this->createMock(AiProvider::class);
        $epochAdvancingProvider->expects($this->once())->method('embedBatch')->willReturnCallback(
            function (array $texts) use ($ws, &$batchCalls): array {
                $batchCalls++;
                // Simulate epoch advancement occurring while the model call is in flight.
                $ws['tenant']->fresh()->update(['knowledge_purge_epoch' => 2]);

                return ['embeddings' => array_fill(0, count($texts), array_pad([1.0], 1024, 0.0))];
            }
        );

        $job = new IngestKnowledgeDocumentJob($ws['tenant']->id, $inFlightDoc->id, 1);
        $job->handle(new DocumentIngestionService($epochAdvancingProvider));
        $this->assertSame(1, $batchCalls, 'Batch 2 must never be sent after purge_epoch advances.');
        $this->assertSame(0, KnowledgeChunk::withoutGlobalScopes()->where('document_id', $inFlightDoc->id)->count());
        $this->assertNotSame('ready', $inFlightDoc->fresh()->status);

        // 3. Unknown model response before purge is NEVER automatically resent before or after workspace purge.
        TenantContext::set($ws['tenant']);
        $unknownDoc = (new DocumentIngestionService($neverProvider))->stageText($base->id, '未知回执材料', '单批次未知结果保护测试。');
        $unknownCalls = 0;
        $unknownProvider = $this->createMock(AiProvider::class);
        $unknownProvider->expects($this->once())->method('embedBatch')->willReturnCallback(
            function () use (&$unknownCalls): array {
                $unknownCalls++;
                throw new IngestionFailure('测试模型结果未知');
            }
        );
        $unknownService = new DocumentIngestionService($unknownProvider);
        try {
            TenantContext::set($ws['tenant']);
            $unknownService->process($unknownDoc);
            $this->fail('Unknown model response must throw IngestionFailure.');
        } catch (IngestionFailure $e) {
            $this->assertStringContainsString('结果未知', $e->getMessage());
        }

        // Advance workspace purge via real HTTP endpoint and verify late replay never resends.
        $nextPreview = $this->fetchPreview($ws['tenant'], $ws['admin']);
        $this->actingInWorkspace($ws['tenant'], $ws['admin'])
            ->postJson('/api/v1/knowledge/workspace-purge', [
                'confirm_text' => $nextPreview['confirm_text'],
                'confirmation_token' => $nextPreview['confirmation_token'],
            ])
            ->assertOk();

        (new IngestKnowledgeDocumentJob($ws['tenant']->id, $unknownDoc->id, 2))->handle($unknownService);
        $this->assertSame(1, $unknownCalls);
        $this->assertSame(0, KnowledgeDocument::withoutGlobalScopes()->where('tenant_id', $ws['tenant']->id)->count());
        $this->assertFalse(Storage::disk('local')->directoryExists('knowledge/'.$ws['tenant']->id));
    }
}
