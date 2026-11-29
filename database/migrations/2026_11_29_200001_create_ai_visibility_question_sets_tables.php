<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GEO-07：项目级固定问集与不可变版本表。
 *
 * 契约：
 *  - 严格受 tenant_id + project_id 归属隔离；
 *  - 每次增删题目或修改文本/品牌词标记/意图分层/优先级/语言，均新增不可变 version_number，
 *    绝不原地覆写历史运行引用的旧版本。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_visibility_question_sets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('locale', 20)->default('zh-CN');
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->unsignedInteger('latest_version_number')->default(1);
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'status'], 'avqs_tenant_project_status');
            $table->index(['tenant_id', 'created_at'], 'avqs_tenant_created');
        });

        Schema::create('ai_visibility_question_set_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('question_set_id');
            $table->unsignedInteger('version_number');
            $table->string('locale', 20)->default('zh-CN');
            $table->unsignedSmallInteger('question_count');
            $table->unsignedSmallInteger('branded_count')->default(0);
            $table->unsignedSmallInteger('unbranded_count')->default(0);
            $table->string('content_hash', 64);
            $table->string('change_summary', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['question_set_id', 'version_number'], 'avqsv_set_version_unique');
            $table->index(['tenant_id', 'project_id', 'question_set_id'], 'avqsv_tenant_project_set');
        });

        Schema::create('ai_visibility_question_set_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('question_set_id');
            $table->unsignedBigInteger('question_set_version_id');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('item_key', 64);
            $table->text('question');
            $table->boolean('is_branded')->default(false);
            $table->string('intent_tier', 20);
            $table->string('priority', 10)->default('P1');
            $table->string('source_cluster', 120)->nullable();
            $table->timestamps();

            $table->unique(['question_set_version_id', 'item_key'], 'avqsi_version_item_key_unique');
            $table->unique(['question_set_version_id', 'sort_order'], 'avqsi_version_sort_unique');
            $table->index(['tenant_id', 'project_id', 'question_set_version_id'], 'avqsi_tenant_project_ver');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_visibility_question_set_items');
        Schema::dropIfExists('ai_visibility_question_set_versions');
        Schema::dropIfExists('ai_visibility_question_sets');
    }
};
