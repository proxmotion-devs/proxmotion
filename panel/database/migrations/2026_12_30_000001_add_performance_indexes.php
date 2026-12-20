<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->index(['status', 'finished_at'], 'tasks_status_finished_at_index');
            $table->index(['server_id', 'status'], 'tasks_server_id_status_index');
            $table->index('created_at', 'tasks_created_at_index');
        });

        Schema::table('server_drifts', function (Blueprint $table): void {
            $table->index(['resolved_at', 'dismissed_at'], 'server_drifts_resolved_dismissed_index');
        });

        Schema::table('traffic_periods', function (Blueprint $table): void {
            $table->index('period_start', 'traffic_periods_period_start_index');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropIndex('tasks_status_finished_at_index');
            $table->dropIndex('tasks_server_id_status_index');
            $table->dropIndex('tasks_created_at_index');
        });

        Schema::table('server_drifts', function (Blueprint $table): void {
            $table->dropIndex('server_drifts_resolved_dismissed_index');
        });

        Schema::table('traffic_periods', function (Blueprint $table): void {
            $table->dropIndex('traffic_periods_period_start_index');
        });
    }
};
