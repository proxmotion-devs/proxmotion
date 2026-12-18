<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Nodes removed before NodeRemover deleted their templates left them behind; nothing
     * can clone them without the node. The sync records them again if Proxmox lists
     * the node again.
     */
    public function up(): void
    {
        DB::table('proxmox_templates')
            ->whereIn('node_id', DB::table('nodes')->whereNotNull('deleted_at')->select('id'))
            ->delete();
    }

    public function down(): void
    {
        // The deleted rows are not restored; the next sync records what Proxmox lists.
    }
};
