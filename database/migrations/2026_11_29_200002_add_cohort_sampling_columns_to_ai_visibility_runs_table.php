<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GEO-07：扩展 ai_visibility_runs 绑定固定问集版本、意图分层、重复采样序号与配置版本。
 *
 * 历史运行与自由提问运行保持这些字段为 null，不混入固定问集可比统计。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_visibility_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('question_set_id')->nullable();
            $table->unsignedBigInteger('question_set_version_id')->nullable();
            $table->string('question_item_key', 64)->nullable();
            $table->string('intent_tier', 20)->nullable();
            $table->boolean('is_branded')->nullable();
            $table->unsignedSmallInteger('sample_no')->nullable();
            $table->unsignedSmallInteger('planned_samples')->nullable();
            $table->string('locale', 20)->nullable();
            $table->string('config_version', 64)->nullable();

            $table->index(
                ['tenant_id', 'project_id', 'question_set_version_id', 'config_version'],
                'avr_tenant_proj_qver_cfg',
            );
            $table->index(['tenant_id', 'question_set_id'], 'avr_tenant_qset');
        });
    }

    public function down(): void
    {
        Schema::table('ai_visibility_runs', function (Blueprint $table) {
            $table->dropIndex('avr_tenant_proj_qver_cfg');
            $table->dropIndex('avr_tenant_qset');
            $table->dropColumn([
                'question_set_id',
                'question_set_version_id',
                'question_item_key',
                'intent_tier',
                'is_branded',
                'sample_no',
                'planned_samples',
                'locale',
                'config_version',
            ]);
        });
    }
};
