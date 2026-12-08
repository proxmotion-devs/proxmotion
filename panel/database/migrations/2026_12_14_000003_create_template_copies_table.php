<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Copies of a VM template to another node of its cluster: Proxmox clones a
 * template to another node only onto shared storage, so the panel clones it
 * on its own node, moves the copy and turns it into a template there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('template_copies', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('cluster_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_template_id')->nullable()->constrained('proxmox_templates')->nullOnDelete();
            $table->foreignId('source_node_id')->constrained('nodes')->cascadeOnDelete();
            $table->unsignedInteger('source_vmid');
            $table->foreignId('target_node_id')->constrained('nodes')->cascadeOnDelete();
            $table->string('target_storage');
            $table->string('name')->nullable();
            $table->unsignedInteger('vmid');
            $table->string('status', 16)->index();
            $table->string('stage', 16)->nullable();
            $table->string('upid')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('template_copies');
    }
};
