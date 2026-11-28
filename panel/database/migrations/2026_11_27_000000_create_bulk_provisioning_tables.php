<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provisioning_batches', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('request_uuid');
            $table->json('configuration');
            $table->unsignedTinyInteger('quantity');
            $table->timestamps();
            $table->unique(['user_id', 'request_uuid']);
        });

        Schema::create('provisioning_batch_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('provisioning_batch_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->foreignId('server_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('retry_at')->nullable();
            $table->text('error')->nullable();
            $table->json('error_parameters')->nullable();
            $table->timestamps();
            $table->unique(['provisioning_batch_id', 'position']);
            $table->index(['task_id', 'retry_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provisioning_batch_items');
        Schema::dropIfExists('provisioning_batches');
    }
};
