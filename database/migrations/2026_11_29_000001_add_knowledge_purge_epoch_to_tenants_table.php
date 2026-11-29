<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->unsignedBigInteger('knowledge_purge_epoch')->default(0);
        });

        Schema::table('knowledge_documents', function (Blueprint $table) {
            $table->unsignedBigInteger('purge_epoch')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_documents', function (Blueprint $table) {
            $table->dropColumn('purge_epoch');
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('knowledge_purge_epoch');
        });
    }
};
