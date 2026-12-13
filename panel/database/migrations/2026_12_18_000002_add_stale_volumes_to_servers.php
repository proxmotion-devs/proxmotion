<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Old copies of a server's disks Proxmox could not delete after a disk
     * move because the running VM still had them open (App\Provisioning\StaleVolumes).
     */
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->json('stale_volumes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('stale_volumes');
        });
    }
};
