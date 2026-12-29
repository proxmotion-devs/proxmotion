<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Nodes removed before NodeRemover took their address off the cluster's API
     * hosts left it there. The last host of a cluster stays, and so does an
     * address one of its present nodes has.
     */
    public function up(): void
    {
        foreach (DB::table('clusters')->whereNull('deleted_at')->get(['id', 'hosts']) as $cluster) {
            $hosts = json_decode((string) $cluster->hosts, true);

            if (! is_array($hosts)) {
                continue;
            }

            $addresses = fn (bool $removed): array => DB::table('nodes')
                ->where('cluster_id', $cluster->id)
                ->whereNull('deleted_at', 'and', $removed)
                ->get(['address', 'api_host'])
                ->flatMap(fn (object $node): array => [$node->address, $node->api_host])
                ->filter()
                ->all();

            $kept = array_values(array_diff($hosts, array_diff($addresses(true), $addresses(false))));

            if ($kept !== [] && count($kept) < count($hosts)) {
                DB::table('clusters')->where('id', $cluster->id)->update(['hosts' => json_encode($kept)]);
            }
        }
    }

    public function down(): void
    {
        // The addresses are not put back; an administrator can enter them again.
    }
};
