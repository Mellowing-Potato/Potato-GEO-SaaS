<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GEO-01：新增多引擎 AI 可见性监测连接表 ai_visibility_connections，
 * 并为 ai_visibility_runs 增量补充引擎快照与并排对比组字段。
 *
 * 原有 tenant_ai_keys(slot='visibility') 继续保留兼容，不覆盖既有工作区配置。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_visibility_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 40);
            $table->string('label', 120);
            $table->string('base_url', 2048);
            $table->string('model', 120);
            $table->text('encrypted_key');
            $table->string('locale', 20)->default('zh-CN');
            $table->string('region', 64)->nullable();
            $table->string('protocol_version', 64)->default('responses_v1');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('revision')->default(1);
            $table->timestamp('last_tested_at')->nullable();
            $table->string('last_test_status', 32)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'is_active'], 'avc_tenant_active');
            $table->index(['tenant_id', 'provider'], 'avc_tenant_provider');
        });

        Schema::table('ai_visibility_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('visibility_connection_id')->nullable();
            $table->string('engine_key', 80)->nullable();
            $table->string('engine_label', 120)->nullable();
            $table->string('protocol_version', 64)->nullable();
            $table->boolean('search_performed')->nullable();
            $table->string('comparison_group_id', 64)->nullable();

            $table->index(
                ['tenant_id', 'project_id', 'comparison_group_id'],
                'avr_tenant_proj_cmpgrp',
            );
            $table->index(['tenant_id', 'visibility_connection_id'], 'avr_tenant_visconn');
        });
    }

    public function down(): void
    {
        Schema::table('ai_visibility_runs', function (Blueprint $table) {
            $table->dropIndex('avr_tenant_proj_cmpgrp');
            $table->dropIndex('avr_tenant_visconn');
            $table->dropColumn([
                'visibility_connection_id',
                'engine_key',
                'engine_label',
                'protocol_version',
                'search_performed',
                'comparison_group_id',
            ]);
        });

        Schema::dropIfExists('ai_visibility_connections');
    }
};
