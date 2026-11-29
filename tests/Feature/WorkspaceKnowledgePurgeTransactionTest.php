<?php

namespace Tests\Feature;

use App\Models\KnowledgeBase;
use App\Models\Project;
use App\Models\User;
use App\Services\Knowledge\WorkspaceKnowledgePurge;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Process\Process;
use Tests\Support\UsesFileSqlite;
use Tests\Support\UsesWorkspaceModels;
use Tests\TestCase;

class WorkspaceKnowledgePurgeTransactionTest extends TestCase
{
    use UsesFileSqlite, UsesWorkspaceModels;

    public function test_workspace_purge_waits_for_uncommitted_stage_text_in_another_project_and_leaves_no_orphan_file(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();

        $tenant = $this->useWorkspaceModels();
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin']);
        $projectA = Project::create(['tenant_id' => $tenant->id, 'owner_id' => $admin->id, 'name' => '项目 A', 'status' => 'active']);
        $projectB = Project::create(['tenant_id' => $tenant->id, 'owner_id' => $admin->id, 'name' => '项目 B', 'status' => 'active']);
        $baseA = KnowledgeBase::create(['tenant_id' => $tenant->id, 'project_id' => $projectA->id, 'name' => '知识库 A', 'status' => 'active']);
        $baseB = KnowledgeBase::create(['tenant_id' => $tenant->id, 'project_id' => $projectB->id, 'name' => '知识库 B', 'status' => 'active']);

        Sanctum::actingAs($admin, ['*']);
        $this->withHeader('X-Tenant', $tenant->subdomain)->withHeader('X-Project-Id', (string) $projectA->id);
        DB::statement('PRAGMA busy_timeout=3000');

        $preview = app(WorkspaceKnowledgePurge::class)->preview($tenant, $admin);

        $release = tempnam(sys_get_temp_dir(), 'workspace-purge-commit-');
        unlink($release);
        $script = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $argv[1],
    'database.connections.sqlite.journal_mode' => 'WAL', 'filesystems.disks.local.root' => $argv[2]]);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\Storage::forgetDisk('local');
App\Support\TenantContext::set(App\Models\Tenant::findOrFail((int) $argv[3]));
Illuminate\Support\Facades\DB::beginTransaction();
$service = new App\Services\Knowledge\DocumentIngestionService(new App\Services\AI\MockAiProvider);
$document = $service->stageText((int) $argv[4], '跨项目未提交材料', '真实登记后尚未提交的跨项目材料正文。');
fwrite(STDOUT, json_encode(['id' => $document->id, 'directory' => $document->storageDirectory()])."\n");
fflush(STDOUT);
$deadline = microtime(true) + 8;
while (! is_file($argv[5])) {
    if (microtime(true) > $deadline) exit(3);
    usleep(1000);
}
usleep(100000);
Illuminate\Support\Facades\DB::commit();
PHP;
        $worker = new Process([PHP_BINARY, '-r', $script, $this->databaseFile, Storage::disk('local')->path(''),
            (string) $tenant->id, (string) $baseB->id, $release], base_path(), ['APP_KEY' => config('app.key')]);
        $worker->setTimeout(10);
        $worker->start();
        $signalled = false;
        try {
            $this->assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, '"directory"')), $worker->getErrorOutput());
            $registered = json_decode(trim($worker->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(0, DB::table('knowledge_documents')->count());
            DB::connection()->beforeExecuting(function ($sql) use (&$signalled, $release): void {
                $sql = strtolower($sql);
                if (! $signalled && (str_starts_with($sql, 'update "tenants"')
                    || str_starts_with($sql, 'select * from "knowledge_documents"'))) {
                    $signalled = true;
                    touch($release);
                }
            });

            $this->postJson('/api/v1/knowledge/workspace-purge', [
                'confirm_text' => $preview['confirm_text'],
                'confirmation_token' => $preview['confirmation_token'],
            ])->assertOk();

            $this->assertTrue($signalled, 'The uncommitted writer must commit while workspace purge waits at its SQLite write barrier.');
            $worker->wait();
            $this->assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
            $this->assertFalse(Storage::disk('local')->directoryExists($registered['directory']));
            $this->assertFalse(Storage::disk('local')->directoryExists('knowledge/'.$tenant->id));
            $this->assertDatabaseMissing('knowledge_documents', ['id' => $registered['id']]);
            $this->assertDatabaseHas('knowledge_bases', ['id' => $baseA->id, 'status' => 'active']);
            $this->assertDatabaseHas('knowledge_bases', ['id' => $baseB->id, 'status' => 'active']);
        } finally {
            $worker->stop(0.1);
            if (is_file($release)) {
                unlink($release);
            }
        }

        TenantContext::forget();
        Http::assertNothingSent();
    }
}
