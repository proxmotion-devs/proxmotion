<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every notification of the panel and where it went (docs/adr/0096).
        Schema::create('notices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('event', 40);
            $table->string('severity', 10);
            // English keys and their placeholders, never translated text.
            $table->string('subject');
            $table->json('replace');
            $table->json('lines');
            $table->string('url', 500)->nullable();
            // What an administrator must hold to see it, and where the record was.
            $table->string('permission', 60);
            $table->string('also_permission', 60)->nullable();
            $table->boolean('is_scoped');
            $table->unsignedBigInteger('location_id')->nullable();
            $table->unsignedBigInteger('cluster_id')->nullable();
            $table->unsignedBigInteger('node_id')->nullable();
            $table->string('dedup_key', 100)->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->boolean('is_quiet')->default(false);
            $table->timestamp('first_at')->nullable();
            $table->timestamp('last_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('acknowledged_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->index(['event', 'dedup_key']);
            $table->index('last_at');
        });

        Schema::create('notice_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notice_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);
            $table->string('channel', 10);
            $table->string('recipient')->nullable();
            $table->string('status', 10)->default('queued');
            $table->string('error', 300)->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('finished_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notice_deliveries');
        Schema::dropIfExists('notices');
    }
};
