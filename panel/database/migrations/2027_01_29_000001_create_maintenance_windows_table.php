<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Planned maintenance of single nodes (docs/adr/0100). */
    public function up(): void
    {
        Schema::create('maintenance_windows', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 16);
            $table->string('reason', 500)->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->boolean('evacuate')->default(false);
            $table->unsignedTinyInteger('concurrency')->default(1);
            $table->boolean('auto_finish')->default(false);
            $table->boolean('was_maintenance')->default(false);
            $table->json('before')->nullable();
            $table->json('checks')->nullable();
            $table->json('note')->nullable();
            $table->foreignId('bulk_operation_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->dateTime('overdue_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_windows');
    }
};
