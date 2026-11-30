<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GEO-06：项目级客户周期战报不可变快照表。
 *
 * 契约：
 * - 严格按 tenant_id + project_id 双层归属隔离；
 * - snapshot_payload 冻结生成时刻的完整统计、run IDs、问集/配置/实体版本、已完成工作与同口径对比；
 * - 重开与重新导出历史战报直接读取 snapshot_payload，后续新监测运行、改实体配置或删草稿均不漂移。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_periodic_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 200);
            $table->date('period_start');
            $table->date('period_end');
            $table->foreignId('question_set_id')->nullable()->constrained('ai_visibility_question_sets')->nullOnDelete();
            $table->foreignId('question_set_version_id')->nullable()->constrained('ai_visibility_question_set_versions')->nullOnDelete();
            $table->string('config_version', 120)->nullable();
            $table->foreignId('baseline_report_id')->nullable()->constrained('project_periodic_reports')->nullOnDelete();
            $table->string('rule_version', 64)->default('geo06_v1');
            $table->json('snapshot_payload');
            $table->text('notes_summary')->nullable();
            $table->text('notes_limitations')->nullable();
            $table->text('notes_next_actions')->nullable();
            $table->timestamp('generated_at');
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'generated_at'], 'ppr_tenant_project_generated');
            $table->index(
                ['tenant_id', 'project_id', 'question_set_version_id', 'config_version'],
                'ppr_tenant_project_cohort',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_periodic_reports');
    }
};
