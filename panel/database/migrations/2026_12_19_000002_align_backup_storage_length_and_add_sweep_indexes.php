<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            $table->string('storage', 255)->change();
        });

        Schema::table('usage_violations', function (Blueprint $table) {
            $table->index('resolved_at', 'usage_violations_resolved_at_index');
        });

        Schema::table('server_moves', function (Blueprint $table) {
            $table->index(['status', 'settling_at'], 'server_moves_status_settling_at_index');
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->index(['status', 'terminated_at'], 'servers_status_terminated_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropIndex('servers_status_terminated_at_index');
        });

        Schema::table('server_moves', function (Blueprint $table) {
            $table->dropIndex('server_moves_status_settling_at_index');
        });

        Schema::table('usage_violations', function (Blueprint $table) {
            $table->dropIndex('usage_violations_resolved_at_index');
        });

        Schema::table('backups', function (Blueprint $table) {
            $table->string('storage', 100)->change();
        });
    }
};
