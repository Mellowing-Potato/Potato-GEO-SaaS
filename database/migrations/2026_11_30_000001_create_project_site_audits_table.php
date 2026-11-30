<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GEO-04：轻量客户官网 GEO 技术体检快照表。
 *
 * 契约：
 * - 严格按 tenant_id + project_id 双层归属隔离；
 * - 仅保存确定性只读抓取与结构化诊断快照，不存储任何客户站点管理凭据；
 * - 项目期满硬删或租户删除时随外键级联清理，不遗留孤儿快照。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_site_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('requested_url', 2000);
            $table->string('final_url', 2000)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('verdict', 32)->default('attention');
            $table->json('crawl_facts');
            $table->json('robots_diagnosis');
            $table->json('json_ld_diagnosis');
            $table->json('llms_txt_draft')->nullable();
            $table->timestamp('audited_at');
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'audited_at'], 'psa_tenant_project_audited');
            $table->index(['tenant_id', 'created_at'], 'psa_tenant_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_site_audits');
    }
};
