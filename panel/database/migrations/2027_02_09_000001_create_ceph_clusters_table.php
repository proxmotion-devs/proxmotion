<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ceph_clusters', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cluster_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('fsid', 64)->nullable();
            // Ceph's names of the current health checks: a new one is reported once.
            $table->json('check_codes');
            $table->boolean('has_manager')->default(false);
            $table->json('figures');
            $table->json('flags');
            $table->json('daemons');
            $table->json('file_systems');
            $table->longText('osds');
            $table->json('pools');
            $table->timestamp('status_read_at')->nullable();
            // Monitors, managers, metadata servers, file systems and flags.
            $table->timestamp('services_read_at')->nullable();
            // OSDs, pools and capacity: they need an active manager.
            $table->timestamp('usage_read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ceph_clusters');
    }
};
