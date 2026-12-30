<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When the bridges of a node were last read: a failed reading keeps the old ones.
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dateTime('bridges_read_at')->nullable();
        });

        // Where the device stood in that hour, so moving it does not price its past anew.
        Schema::table('energy_hours', function (Blueprint $table): void {
            $table->unsignedBigInteger('node_id')->nullable()->index();
            $table->unsignedBigInteger('location_id')->nullable();
        });

        foreach (DB::table('extension_devices')->leftJoin('nodes', 'nodes.id', '=', 'extension_devices.node_id')->leftJoin('clusters', 'clusters.id', '=', 'nodes.cluster_id')
            ->get(['extension_devices.id', 'extension_devices.node_id', 'extension_devices.location_id', 'clusters.location_id as node_location_id']) as $device) {
            DB::table('energy_hours')->where('extension_device_id', $device->id)
                ->update(['node_id' => $device->node_id, 'location_id' => $device->node_location_id ?? $device->location_id]);
        }
    }

    public function down(): void
    {
        Schema::table('energy_hours', function (Blueprint $table): void {
            $table->dropIndex(['node_id']);
            $table->dropColumn(['node_id', 'location_id']);
        });
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('bridges_read_at');
        });
    }
};
