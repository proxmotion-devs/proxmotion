<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nodes removed before NodeRemover detached them stayed in placement groups,
 * and so did their storages.
 */
return new class extends Migration
{
    public function up(): void
    {
        $removed = DB::table('nodes')->whereNotNull('deleted_at')->pluck('id');

        if ($removed->isEmpty()) {
            return;
        }

        DB::table('node_placement_group')->whereIn('node_id', $removed)->delete();
        DB::table('placement_group_storage')
            ->whereIn('storage_id', DB::table('storages')->whereIn('node_id', $removed)->select('id'))
            ->delete();
    }

    public function down(): void
    {
        // Nothing to restore: removed nodes take no servers.
    }
};
