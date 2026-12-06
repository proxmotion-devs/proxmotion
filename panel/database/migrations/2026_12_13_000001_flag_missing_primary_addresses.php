<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Addresses handed out by the allocator used to stay unflagged, so the
 * lowest id passed for a server's primary. Flag the address each server got
 * first (by assignment time, then id) for every version that has none.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('ip_addresses')
            ->join('ip_pools', 'ip_pools.id', '=', 'ip_addresses.ip_pool_id')
            ->whereNotNull('ip_addresses.server_id')
            ->orderBy('ip_addresses.server_id')
            ->orderBy('ip_addresses.assigned_at')
            ->orderBy('ip_addresses.id')
            ->get(['ip_addresses.id', 'ip_addresses.server_id', 'ip_addresses.is_primary', 'ip_pools.version']);

        $groups = [];

        foreach ($rows as $row) {
            $groups[$row->server_id.'-'.$row->version][] = $row;
        }

        foreach ($groups as $addresses) {
            if (collect($addresses)->contains(fn (object $row) => (bool) $row->is_primary)) {
                continue;
            }

            DB::table('ip_addresses')->where('id', $addresses[0]->id)->update(['is_primary' => true]);
        }
    }

    public function down(): void
    {
        // The flags stay: they describe the same primaries the old order chose or should have.
    }
};
