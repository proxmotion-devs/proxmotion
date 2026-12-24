<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One operation on many servers, a few at a time (docs/adr/0093).
        Schema::create('bulk_operations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('request_uuid');
            $table->string('kind', 32);
            $table->string('status', 32)->index();
            $table->json('options');
            $table->unsignedTinyInteger('concurrency');
            $table->foreignId('source_node_id')->nullable()->constrained('nodes')->nullOnDelete();
            $table->string('source_storage')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'request_uuid']);
        });

        Schema::create('bulk_operation_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bulk_operation_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->foreignId('server_id')->nullable()->constrained()->nullOnDelete();
            $table->string('hostname');
            $table->string('status', 32);
            $table->foreignId('target_node_id')->nullable()->constrained('nodes')->nullOnDelete();
            $table->string('target_storage')->nullable();
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('server_move_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('retry_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->text('error')->nullable();
            $table->json('error_parameters')->nullable();
            $table->timestamps();
            $table->unique(['bulk_operation_id', 'position']);
            $table->index(['bulk_operation_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_operation_items');
        Schema::dropIfExists('bulk_operations');
    }
};
