<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The storages a template's disks and cloud-init drive are on, read by the
 * sync from its configuration: a copy goes only to storages Proxmox can copy
 * them to (docs/adr/0058). Empty until the sync read it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proxmox_templates', function (Blueprint $table) {
            $table->json('disk_storages')->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('proxmox_templates', function (Blueprint $table) {
            $table->dropColumn('disk_storages');
        });
    }
};
