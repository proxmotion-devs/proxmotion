<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Enums\StorageHealth;
use App\Models\CephCluster;
use App\Models\Cluster;
use App\Models\Node;
use App\Proxmox\Data\CephStatus;
use App\Proxmox\Data\StorageConfig;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClient;

/**
 * Reads the Ceph cluster Proxmox manages at every sync (docs/adr/0106). What
 * cannot be read keeps its last known values with their time. Never changes Ceph.
 */
final class CephInventory
{
    /** Capacity stands still in Ceph's status while no manager is active. */
    private const array USAGE = ['bytes_total', 'bytes_used', 'bytes_avail', 'num_objects', 'pgs', 'pg_states',
        'degraded_objects', 'degraded_ratio', 'misplaced_objects', 'misplaced_ratio', 'unfound_objects',
        'recovering_bytes_per_sec', 'read_bytes_sec', 'write_bytes_sec', 'read_op_per_sec', 'write_op_per_sec'];

    /**
     * Only when a storage uses the Ceph cluster Proxmox manages: elsewhere the calls fail.
     *
     * @param  array<string, Node>  $nodes
     * @param  list<string>  $online
     * @param  array<string, StorageConfig>|null  $configs
     * @return list<array{0: string, 1?: array<string, string|int>}> the lines of new problems
     */
    public static function read(Cluster $cluster, ProxmoxClient $client, array $nodes, array $online, ?array $configs): array
    {
        if ($configs === null) {
            return [];
        }

        $storages = array_filter($configs, fn (StorageConfig $config): bool => $config->usesManagedCeph());
        if ($storages === []) {
            $cluster->forceFill(['ceph_health' => null, 'ceph_checks' => null])->save();
            CephCluster::query()->where('cluster_id', $cluster->id)->delete();

            return [];
        }

        try {
            $status = $client->cluster()->cephStatus();
        } catch (ProxmoxException) {
            return [];
        }

        $before = StorageHealthCheck::ceph($cluster->ceph_health);
        $ceph = CephCluster::query()->where('cluster_id', $cluster->id)->first() ?? new CephCluster;
        $known = $ceph->exists ? $ceph->check_codes : null;
        $sameCluster = $ceph->fsid === $status->fsid;

        $ceph->forceFill([
            'cluster_id' => $cluster->id,
            'fsid' => $status->fsid,
            'check_codes' => $status->codes,
            'has_manager' => $status->hasManager,
            'figures' => $status->hasManager || ! $sameCluster || $ceph->usage_read_at === null
                ? $status->figures
                : [...$status->figures, ...array_intersect_key($ceph->figures, array_flip(self::USAGE))],
            'status_read_at' => now(),
        ]);

        if (! $sameCluster) {
            // Another Ceph cluster: nothing known of the old one applies.
            $ceph->forceFill([
                'flags' => [], 'daemons' => [], 'file_systems' => [], 'osds' => [], 'pools' => [],
                'services_read_at' => null, 'usage_read_at' => null,
            ]);
        }

        self::readDetails($ceph, $client, $status, $storages, self::reader($status, $nodes, $online));
        $ceph->save();
        $cluster->forceFill(['ceph_health' => $status->health, 'ceph_checks' => $status->checks])->save();

        return self::newProblems($status, $known, $before);
    }

    /**
     * The node to ask: an online one with a monitor in the quorum, since a node
     * without Ceph cannot answer.
     *
     * @param  array<string, Node>  $nodes
     * @param  list<string>  $online
     */
    private static function reader(CephStatus $status, array $nodes, array $online): ?string
    {
        $known = array_values(array_intersect($online, array_map(strval(...), array_keys($nodes))));

        return array_values(array_intersect($status->quorum, $known))[0] ?? $known[0] ?? null;
    }

    /** @param  array<string, StorageConfig>  $storages */
    private static function readDetails(CephCluster $ceph, ProxmoxClient $client, CephStatus $status, array $storages, ?string $node): void
    {
        if ($node === null) {
            return;
        }

        try {
            $fileSystems = $client->nodes()->ceph($node, 'fs');
            $ceph->forceFill([
                'daemons' => [
                    ...$client->nodes()->ceph($node, 'mon'),
                    ...$client->nodes()->ceph($node, 'mgr'),
                    ...$client->nodes()->ceph($node, 'mds'),
                ],
                'file_systems' => array_map(fn (array $fs): array => [...$fs, 'storages' => self::storagesOf($storages, 'cephfs', $fs['name'], count($fileSystems))], $fileSystems),
                'flags' => $client->cluster()->cephFlags(),
                'services_read_at' => now(),
            ]);
        } catch (ProxmoxException) {
            // Keep what was read last.
        }

        // Proxmox waits for the manager to list the OSDs, and gives the pools' old usage as if it were new.
        if (! $status->hasManager) {
            return;
        }

        try {
            $pools = $client->nodes()->ceph($node, 'pool');
            $ceph->forceFill([
                'osds' => $client->nodes()->ceph($node, 'osd'),
                'pools' => array_map(fn (array $pool): array => [...$pool, 'storages' => self::storagesOf($storages, 'rbd', $pool['name'])], $pools),
                'usage_read_at' => now(),
            ]);
        } catch (ProxmoxException) {
            // Keep what was read last.
        }
    }

    /**
     * @param  array<string, StorageConfig>  $storages
     * @return list<string>
     */
    private static function storagesOf(array $storages, string $type, string $name, int $fileSystems = 0): array
    {
        return array_values(array_map(fn (StorageConfig $config): string => $config->name, array_filter(
            $storages,
            fn (StorageConfig $config): bool => $config->type === $type && ($type === 'rbd'
                ? ($config->pool ?? 'rbd') === $name
                // Without a name Ceph mounts its default file system: only clear when there is one.
                : ($config->target === $name || ($config->target === null && $fileSystems === 1))),
        )));
    }

    /**
     * Ceph's checks that were not there before: a cluster already in HEALTH_WARN
     * must still tell that an OSD went down.
     *
     * @param  list<string>|null  $known  null before the first reading
     * @return list<array{0: string, 1?: array<string, string|int>}>
     */
    private static function newProblems(CephStatus $status, ?array $known, StorageHealth $before): array
    {
        if ($known === null && $before->rank() > 0) {
            return [];
        }

        $lines = [];
        foreach ($status->codes as $index => $code) {
            if (! in_array($code, $known ?? [], true)) {
                $lines[] = ['Ceph: :message', ['message' => $status->checks[$index]['message']]];
            }
        }

        return $lines;
    }
}
