<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What Proxmox says about a node's own system: versions, kernels, how it was
 * started, its processor (docs/adr/0098). Filled by the sync.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            $table->json('system')->nullable();
            $table->timestamp('system_read_at')->nullable();
            $table->string('system_error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            $table->dropColumn(['system', 'system_read_at', 'system_error']);
        });
    }
};
