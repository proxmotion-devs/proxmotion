<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Models\Cluster;
use App\Models\NetworkStorage;
use App\Proxmox\Data\StorageConfig;
use Illuminate\Support\Facades\DB;

/** Cluster-wide definitions. The readings stay on the nodes (ADR 0104). */
final class NetworkStorages
{
    /**
     * @param  array<string, StorageConfig>  $configs
     * @return array<string, NetworkStorage>
     */
    public static function store(Cluster $cluster, array $configs): array
    {
        return DB::transaction(function () use ($cluster, $configs): array {
            $existing = NetworkStorage::query()->where('cluster_id', $cluster->id)->lockForUpdate()->get()->keyBy('name');
            $current = [];

            foreach ($configs as $config) {
                if (! in_array($config->type, ['nfs', 'cifs'], true)) {
                    continue;
                }

                $share = $existing->get($config->name) ?? new NetworkStorage;
                $share->forceFill([
                    'cluster_id' => $cluster->id,
                    'name' => $config->name,
                    'type' => $config->type,
                    'server' => $config->server,
                    'target' => $config->target,
                    'version' => $config->version,
                    'content' => $config->content,
                    'nodes' => $config->nodes,
                    'disabled' => $config->disabled,
                    'is_present' => true,
                    'missing_since' => null,
                ])->save();
                $current[$config->name] = $share;
            }

            foreach ($existing as $share) {
                if ($share->is_present && ! isset($current[$share->name])) {
                    $share->forceFill(['is_present' => false, 'missing_since' => now()])->save();
                }
            }

            return $current;
        });
    }
}
