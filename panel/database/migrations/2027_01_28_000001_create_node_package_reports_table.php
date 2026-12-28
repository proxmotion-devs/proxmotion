<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The packages, pending updates and repositories of a node, as Proxmox lists
 * them (docs/adr/0099). One row per node, written only by the sync. Apart from
 * `nodes`, which many pages read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('node_package_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('node_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('updates_count')->default(0);
            $table->json('installed');
            $table->json('updates');
            $table->json('repositories');
            $table->json('problems');
            $table->timestamp('refreshed_at')->nullable();
            $table->boolean('refresh_failed')->default(false);
            $table->timestamp('read_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_package_reports');
    }
};
