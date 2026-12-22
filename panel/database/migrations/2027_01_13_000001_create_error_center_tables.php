<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The error center (docs/adr/0073): one group per kind of failure of one
 * record, a few bounded samples of it, and which administrator resolved it.
 * Placement ids are snapshots without foreign keys, so an error outlives the
 * record it was about.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('error_groups', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('fingerprint', 64)->unique();
            $table->string('code', 48)->index();
            $table->string('severity', 16);
            $table->string('permission', 64);
            $table->string('source', 24);
            $table->string('operation', 120)->nullable();
            $table->string('subject_type', 120)->nullable();
            $table->string('subject_uuid', 64)->nullable();
            $table->string('subject_label')->nullable();
            $table->unsignedBigInteger('billing_system_id')->nullable();
            $table->unsignedBigInteger('location_id')->nullable()->index();
            $table->unsignedBigInteger('cluster_id')->nullable()->index();
            $table->unsignedBigInteger('node_id')->nullable()->index();
            $table->text('summary')->nullable();
            $table->json('parameters')->nullable();
            $table->unsignedBigInteger('occurrences')->default(0);
            $table->unsignedBigInteger('generation')->default(0);
            $table->unsignedBigInteger('opened_generation')->default(0);
            $table->text('recent_references')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamp('recovered_at')->nullable();
            $table->index(['source', 'operation', 'subject_uuid'], 'error_groups_origin_index');
        });

        Schema::create('error_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('error_group_id')->constrained()->cascadeOnDelete();
            $table->uuid('event_uuid')->unique();
            $table->string('event_key', 64)->nullable()->unique();
            $table->string('correlation_id', 64)->nullable();
            $table->string('release', 40)->nullable();
            $table->string('task_uuid', 64)->nullable();
            $table->string('stage', 120)->nullable();
            $table->json('parameters')->nullable();
            $table->text('sample')->nullable();
            $table->timestamp('occurred_at')->index();
        });

        Schema::create('error_resolutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('error_group_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('generation');
            $table->timestamp('resolved_at');
            $table->unique(['user_id', 'error_group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_resolutions');
        Schema::dropIfExists('error_occurrences');
        Schema::dropIfExists('error_groups');
    }
};
