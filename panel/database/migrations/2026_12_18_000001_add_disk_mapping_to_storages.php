<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which physical disks of its node a storage lives on, worked out from
     * Proxmox's LVM, ZFS and directory layout with the disk health
     * (App\Domain\Infrastructure\StorageDisks).
     */
    public function up(): void
    {
        Schema::table('storages', function (Blueprint $table) {
            $table->string('disk_backing', 191)->nullable()->after('metadata_total_bytes');
            $table->json('disk_devpaths')->nullable()->after('disk_backing');
            $table->boolean('disk_guessed')->default(false)->after('disk_devpaths');
        });
    }

    public function down(): void
    {
        Schema::table('storages', function (Blueprint $table) {
            $table->dropColumn(['disk_backing', 'disk_devpaths', 'disk_guessed']);
        });
    }
};
