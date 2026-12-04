<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GEO-05：品牌事实卡、幻觉确定性核查批次快照与冲突纠偏卡表结构。
 *
 * 契约：
 * - 全部表严格按 tenant_id + project_id 双层隔离；
 * - 事实卡记录证据层级（自报 vs 第三方）、来源文档快照、有效期、人工审批状态与可公开标记；
 * - evidence_document_id 不使用 cascadeOnDelete，由 KnowledgeDeletion / WorkspaceKnowledgePurge
 *   在删除或 R6 清空时显式解除关联并将无外链审批卡降级为 needs_revalidation；
 * - 核查批次快照冻结当时的事实卡版本与监测分母，冲突卡绑定 fact_version_number 与原文片段。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_brand_fact_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('fact_type', 40);
            $table->string('subject', 200);
            $table->string('predicate', 200);
            $table->text('fact_value');
            $table->decimal('numeric_value', 18, 4)->nullable();
            $table->string('unit', 60)->nullable();
            $table->string('locale', 24)->default('zh-CN');
            $table->json('aliases')->nullable();
            $table->json('forbidden_claims')->nullable();
            $table->string('evidence_tier', 32)->default('none');
            $table->string('evidence_url', 2000)->nullable();
            $table->unsignedBigInteger('evidence_document_id')->nullable();
            $table->string('evidence_document_title', 255)->nullable();
            $table->string('evidence_document_version', 96)->nullable();
            $table->text('evidence_excerpt')->nullable();
            $table->string('evidence_source_status', 32)->default('intact');
            $table->date('effective_from')->nullable();
            $table->date('expires_at')->nullable();
            $table->string('review_status', 32)->default('draft');
            $table->unsignedInteger('version_number')->default(1);
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->boolean('is_public_exportable')->default(false);
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'review_status'], 'pbfc_tenant_proj_status');
            $table->index(['tenant_id', 'evidence_document_id'], 'pbfc_tenant_doc');
        });

        Schema::create('project_fact_audit_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('audit_mode', 32)->default('deterministic_rules');
            $table->string('rule_version', 40)->default('geo05_rules_v1');
            $table->unsignedBigInteger('question_set_id')->nullable();
            $table->unsignedBigInteger('question_set_version_id')->nullable();
            $table->string('config_version', 120)->nullable();
            $table->string('batch_id', 120)->nullable();
            $table->string('engine_key', 64)->nullable();
            $table->unsignedInteger('checked_runs_count')->default(0);
            $table->unsignedInteger('skipped_runs_count')->default(0);
            $table->unsignedInteger('active_facts_count')->default(0);
            $table->unsignedInteger('expired_or_unapproved_facts_count')->default(0);
            $table->unsignedInteger('suspected_conflict_count')->default(0);
            $table->unsignedInteger('needs_verification_count')->default(0);
            $table->unsignedInteger('not_mentioned_count')->default(0);
            $table->unsignedInteger('consistent_count')->default(0);
            $table->json('facts_snapshot');
            $table->json('summary_payload');
            $table->timestamp('audited_at');
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'audited_at'], 'pfar_tenant_proj_audited');
        });

        Schema::create('project_fact_conflicts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('audit_run_id')->constrained('project_fact_audit_runs')->cascadeOnDelete();
            $table->foreignId('fact_card_id')->nullable()->constrained('project_brand_fact_cards')->nullOnDelete();
            $table->unsignedInteger('fact_version_number')->default(1);
            $table->foreignId('visibility_run_id')->nullable()->constrained('ai_visibility_runs')->nullOnDelete();
            $table->string('verdict', 32);
            $table->string('rule_code', 64);
            $table->string('confidence_level', 32)->default('deterministic');
            $table->text('answer_excerpt')->nullable();
            $table->string('observed_claim', 500)->nullable();
            $table->json('expected_fact_snapshot');
            $table->string('remediation_target_url', 2000)->nullable();
            $table->text('remediation_suggestion')->nullable();
            $table->string('human_status', 32)->default('pending_review');
            $table->text('human_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'human_status', 'verdict'], 'pfc_tenant_proj_review');
            $table->index(['tenant_id', 'audit_run_id', 'verdict'], 'pfc_tenant_run_verdict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_fact_conflicts');
        Schema::dropIfExists('project_fact_audit_runs');
        Schema::dropIfExists('project_brand_fact_cards');
    }
};
