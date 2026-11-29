<?php

namespace Tests\Postgres;

use App\Models\KnowledgeBase;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Knowledge\WorkspaceKnowledgePurge;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Process\Process;
use Tests\Support\UsesWorkspaceModels;
use Tests\TestCase;

/** Real PostgreSQL row-lock barrier between uncommitted stageText and workspace-level purge. */
class WorkspaceKnowledgePurgeTransactionTest extends TestCase
{
    use DatabaseMigrations, UsesWorkspaceModels;

    private ?Process $writer = null;
    private ?string $directory = null;

    public function runDatabaseMigrations(): void
    {
        $this->beforeRefreshingDatabase();
        $this->refreshTestDatabase();
        $this->afterRefreshingDatabase();
    }

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFileDoesNotExist(base_path('.env'));
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('postgres', config('database.connections.pgsql.host'));
        $this->assertSame('geo_test', config('database.connections.pgsql.database'));
        $this->assertSame('geo_test', config('database.connections.pgsql.username'));
        $this->assertEmpty(config('database.connections.pgsql.url'));
    }

    protected function tearDown(): void
    {
        try {
            if ($this->writer?->isRunning()) {
                $this->writer->stop(1);
            }
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($this->directory !== null) {
                File::deleteDirectory($this->directory);
            }
            TenantContext::forget();
            parent::tearDown();
        } finally {
            RefreshDatabaseState::$migrated = false;
            RefreshDatabaseState::$lazilyRefreshed = false;
        }
    }

    public function test_workspace_purge_waits_for_uncommitted_stage_text_across_projects_and_leaves_no_orphan_files(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['app.tenant_domain' => 'geo.example.test']);

        $tenant = Tenant::create(['name' => 'PG workspace purge', 'subdomain' => 'pg-ws-purge', 'status' => 'active']);
        TenantContext::set($tenant);
        $this->configureWorkspaceModelSlots($tenant);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin']);
        $projectA = Project::create(['tenant_id' => $tenant->id, 'owner_id' => $admin->id, 'name' => '项目 A', 'status' => 'active']);
        $projectB = Project::create(['tenant_id' => $tenant->id, 'owner_id' => $admin->id, 'name' => '项目 B', 'status' => 'active']);
        $baseA = KnowledgeBase::create(['tenant_id' => $tenant->id, 'project_id' => $projectA->id, 'name' => '库 A', 'status' => 'active']);
        $baseB = KnowledgeBase::create(['tenant_id' => $tenant->id, 'project_id' => $projectB->id, 'name' => '库 B', 'status' => 'active']);

        Sanctum::actingAs($admin, ['*']);
        $this->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain)
            ->withHeader('X-Project-Id', (string) $projectA->id);

        $preview = app(WorkspaceKnowledgePurge::class)->preview($tenant, $admin);
        $this->assertSame(0, DB::transactionLevel());
        $parentBackend = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        DB::statement("SET lock_timeout = '15s'");

        $this->directory = storage_path('framework/testing/workspace-purge-pg-'.Str::uuid());
        File::makeDirectory($this->directory, 0700, true);
        $this->writer = new Process([
            PHP_BINARY, '-r', $this->writerScript(), $this->directory, Storage::disk('local')->path(''),
            (string) $tenant->id, (string) $baseB->id, (string) $parentBackend,
        ], base_path(), [
            'APP_ENV' => 'testing', 'AI_MOCK_MODE' => 'true', 'APP_KEY' => config('app.key'),
            'DB_CONNECTION' => 'pgsql', 'DB_HOST' => 'postgres', 'DB_PORT' => '5432',
            'DB_DATABASE' => 'geo_test', 'DB_USERNAME' => 'geo_test', 'DB_PASSWORD' => 'geo_test_disposable', 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array',
            'BROADCAST_CONNECTION' => 'null', 'MAIL_MAILER' => 'array',
        ], timeout: 25);
        $this->writer->start();
        $this->awaitReady();

        $registered = json_decode(file_get_contents($this->directory.'/ready.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, DB::table('knowledge_documents')->where('tenant_id', $tenant->id)->count());
        $this->assertTrue(Storage::disk('local')->exists($registered['directory'].'/content.md'));

        $this->postJson('/api/v1/knowledge/workspace-purge', [
            'confirm_text' => $preview['confirm_text'],
            'confirmation_token' => $preview['confirmation_token'],
        ])->assertOk();

        $this->assertSame(0, $this->writer->wait(), $this->writer->getErrorOutput().$this->writer->getOutput());
        $this->assertFalse(Storage::disk('local')->directoryExists($registered['directory']));
        $this->assertFalse(Storage::disk('local')->directoryExists('knowledge/'.$tenant->id));
        $this->assertDatabaseMissing('knowledge_documents', ['id' => $registered['id']]);
        $this->assertDatabaseHas('knowledge_bases', ['id' => $baseA->id, 'status' => 'active']);
        $this->assertDatabaseHas('knowledge_bases', ['id' => $baseB->id, 'status' => 'active']);
        Http::assertNothingSent();
    }

    private function awaitReady(): void
    {
        $deadline = microtime(true) + 12;
        do {
            clearstatcache();
            if (is_file($this->directory.'/ready.json')) {
                return;
            }
            if (! $this->writer->isRunning()) {
                $this->fail('Writer exited early: '.$this->writer->getErrorOutput().$this->writer->getOutput());
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->fail('Timed out waiting for PostgreSQL uncommitted stageText fixture.');
    }

    private function writerScript(): string
    {
        return <<<'PHP'
if (getenv('APP_ENV') !== 'testing' || getenv('AI_MOCK_MODE') !== 'true'
    || getenv('DB_HOST') !== 'postgres' || getenv('DB_DATABASE') !== 'geo_test'
    || getenv('DB_USERNAME') !== 'geo_test' || getenv('DB_URL') !== '' || is_file('.env')) {
    fwrite(STDERR, "Refusing non-disposable PostgreSQL fixture.\n"); exit(2);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['filesystems.disks.local.root' => $argv[2]]);
Illuminate\Support\Facades\Storage::forgetDisk('local');
Illuminate\Support\Facades\Http::preventStrayRequests();
App\Support\TenantContext::set(App\Models\Tenant::findOrFail((int) $argv[3]));
$write = static function (string $name, array $data) use ($argv): void {
    $path = $argv[1].'/'.$name.'.json';
    file_put_contents($path.'.tmp', json_encode($data, JSON_THROW_ON_ERROR));
    rename($path.'.tmp', $path);
};
Illuminate\Support\Facades\DB::beginTransaction();
try {
    $service = new App\Services\Knowledge\DocumentIngestionService(new App\Services\AI\MockAiProvider);
    $document = $service->stageText((int) $argv[4], '未提交跨项目材料', '真实 PostgreSQL 跨项目待提交材料。');
    $writerBackend = (int) Illuminate\Support\Facades\DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
    $write('ready', ['id' => $document->id, 'directory' => $document->storageDirectory(), 'backend_pid' => $writerBackend]);
    $deadline = microtime(true) + 12;
    do {
        Illuminate\Support\Facades\DB::select('SELECT pg_stat_clear_snapshot()');
        $waiting = Illuminate\Support\Facades\DB::selectOne(
            "SELECT pid, query FROM pg_stat_activity WHERE pid = ? AND wait_event_type = 'Lock'
                AND CAST(? AS integer) = ANY(pg_blocking_pids(pid))",
            [(int) $argv[5], $writerBackend],
        );
        if ($waiting) {
            $write('blocked', ['blocked_pid' => (int) $waiting->pid, 'query' => $waiting->query]);
            Illuminate\Support\Facades\DB::commit();
            Illuminate\Support\Facades\Http::assertNothingSent();
            exit(0);
        }
        usleep(10000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Workspace purge never waited for uncommitted stageText transaction.');
} catch (Throwable $error) {
    while (Illuminate\Support\Facades\DB::transactionLevel() > 0) {
        Illuminate\Support\Facades\DB::rollBack();
    }
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}
PHP;
    }
}
