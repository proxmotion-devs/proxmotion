<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Backup and replication jobs of Proxmox itself (docs/adr/0111). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cluster_id')->constrained()->cascadeOnDelete();
            $table->foreignId('node_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 16);
            $table->string('external_id', 128);
            $table->string('name', 512)->nullable();
            $table->string('schedule', 128)->nullable();
            $table->boolean('enabled')->default(true);
            $table->string('storage', 128)->nullable();
            $table->string('mode', 16)->nullable();
            $table->string('target', 128)->nullable();
            $table->json('guests');
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->boolean('is_running')->default(false);
            $table->boolean('is_overdue')->default(false);
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->unsignedInteger('last_duration')->nullable();
            $table->text('last_error')->nullable();
            $table->json('archives')->nullable();
            $table->string('health', 16)->default('unknown')->index();
            $table->json('health_problems')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->unique(['cluster_id', 'kind', 'external_id']);
        });

        Schema::create('backup_job_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('backup_job_id')->constrained()->cascadeOnDelete();
            $table->string('upid', 255);
            $table->string('node', 128);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->boolean('ok')->nullable();
            $table->text('error')->nullable();
            $table->unique(['backup_job_id', 'upid']);
            $table->index(['backup_job_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_job_runs');
        Schema::dropIfExists('backup_jobs');
    }
};
