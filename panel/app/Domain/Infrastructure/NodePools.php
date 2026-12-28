<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Enums\NodePoolKind;
use App\Models\AuditLog;
use App\Models\Node;
use App\Models\NodePool;
use App\Proxmox\Data\DirectoryMount;
use App\Proxmox\Data\StorageConfig;
use App\Proxmox\Data\ThinPoolInfo;
use App\Proxmox\Data\VolumeGroupInfo;
use App\Proxmox\Data\ZfsPoolDetails;
use App\Proxmox\Data\ZfsPoolInfo;
use App\Proxmox\Exceptions\ProxmoxException;
use Illuminate\Support\Facades\DB;

/** Reconcile a node's pools (docs/adr/0102 and 0103). */
final class NodePools
{
    /**
     * @param  list<ZfsPoolInfo>  $zfs
     * @param  array<string, StorageConfig>|null  $configs
     * @param  array{groups: list<VolumeGroupInfo>, thin: list<ThinPoolInfo>, mounts: list<DirectoryMount>, details: array<string, ZfsPoolDetails>}|null  $inventory
     * @return array<string, list<string>> ZFS devices for the disk layout, including the last reading on failure
     */
    public static function store(Node $node, array $zfs, ?array $configs, StorageHealthCheck $check, ?array $inventory = null): array
    {
        if ($inventory === null && $zfs === []) {
            return [];
        }

        $rows = [];
        foreach ($zfs as $info) {
            $rows[] = [
                'kind' => NodePoolKind::Zfs, 'name' => $info->name, 'volume_group' => '',
                'size_bytes' => $info->sizeBytes, 'used_bytes' => $info->usedBytes,
                'details' => ['state' => $info->health, 'frag' => $info->fragmentation, 'dedup' => $info->deduplication],
            ];
        }

        $devices = [];
        foreach ($inventory['groups'] ?? [] as $group) {
            $devices[$group->name] = $group->devices;
            $rows[] = [
                'kind' => NodePoolKind::Lvm, 'name' => $group->name, 'volume_group' => '',
                'devices' => $group->devices, 'size_bytes' => $group->sizeBytes, 'used_bytes' => $group->usedBytes,
                'details' => ['volumes' => $group->volumes],
            ];
        }

        foreach ($inventory['thin'] ?? [] as $pool) {
            $rows[] = [
                'kind' => NodePoolKind::LvmThin, 'name' => $pool->name, 'volume_group' => $pool->volumeGroup,
                'devices' => $devices[$pool->volumeGroup] ?? [], 'size_bytes' => $pool->sizeBytes, 'used_bytes' => $pool->usedBytes,
                'metadata_size_bytes' => $pool->metadataTotalBytes, 'metadata_used_bytes' => $pool->metadataUsedBytes,
                'details' => ['state' => $pool->state],
            ];
        }

        $mounts = [];
        foreach ($inventory['mounts'] ?? [] as $mount) {
            $mounts[$mount->path] = $mount;
            $rows[] = [
                'kind' => NodePoolKind::Directory, 'name' => $mount->path, 'volume_group' => '',
                'devices' => $mount->device === null ? [] : [$mount->device],
                'details' => ['path' => $mount->path, 'filesystem' => $mount->filesystem],
            ];
        }

        return DB::transaction(function () use ($node, $rows, $configs, $inventory, $mounts, $check): array {
            $query = $node->pools()->lockForUpdate();
            if ($inventory === null) {
                $query->where('kind', NodePoolKind::Zfs);
            }
            $existing = $query->get()->keyBy(fn (NodePool $pool) => self::key($pool->kind, $pool->volume_group, $pool->name));
            $layout = [];
            $seen = [];

            foreach ($rows as $row) {
                $key = self::key($row['kind'], $row['volume_group'], $row['name']);
                if ($row['name'] === '' || mb_strlen($row['name']) > 512 || mb_strlen($row['volume_group']) > 128
                    || ($row['kind'] === NodePoolKind::LvmThin && $row['volume_group'] === '') || isset($seen[$key])) {
                    throw new ProxmoxException('Incomplete storage pool identity.');
                }

                $seen[$key] = true;
                $pool = $existing->pull($key) ?? $node->pools()->make();
                // Between disk readings only refresh the list values of known pools.
                if ($inventory === null && (! $pool->exists || ! $pool->is_present)) {
                    continue;
                }
                $appeared = ! $pool->exists || ! $pool->is_present;
                if ($row['kind'] === NodePoolKind::Zfs) {
                    $detail = $inventory['details'][$row['name']] ?? null;
                    $row['devices'] = $detail !== null ? $detail->devices : ($pool->exists ? $pool->devices : []);
                    $layout[$row['name']] = $row['devices'];
                    $previous = $pool->exists ? $pool->details : [];
                    $row['details'] += $detail === null ? $previous : [
                        'vdevs' => $detail->vdevs, 'scan' => $detail->scan, 'errors' => $detail->errors,
                        'first_fault' => $detail->firstFault, 'faults' => $detail->faults,
                    ];
                    $row['details']['datasets'] = $previous['datasets'] ?? [];
                    if ($inventory !== null) {
                        $row['details']['stale'] = $detail === null;
                    }
                }
                $pool->forceFill($row + ['is_present' => true]);
                if ($configs !== null && $inventory !== null) {
                    self::matchStorages($node, $pool, $configs, $mounts);
                }
                [$health, $problems] = $check->pool($pool);
                $pool->forceFill(['health' => $health, 'health_problems' => $problems, 'missing_since' => null])->save();

                if ($appeared && $node->pools_read_at !== null) {
                    AuditLog::record('node_pool.appeared', null, $node, $pool->identity());
                }
            }

            if ($inventory === null) {
                return $layout;
            }

            foreach ($existing as $pool) {
                if ($pool->is_present) {
                    $pool->forceFill(['is_present' => false, 'missing_since' => now()]);
                    [$health, $problems] = $check->pool($pool);
                    $pool->forceFill(['health' => $health, 'health_problems' => $problems])->save();
                    AuditLog::record('node_pool.missing', null, $node, $pool->identity());
                }
            }

            $node->forceFill(['pools_read_at' => now()])->save();

            return $layout;
        });
    }

    private static function key(NodePoolKind $kind, string $group, string $name): string
    {
        return "{$kind->value}/{$group}/{$name}";
    }

    /**
     * A thin storage also uses the volume group that holds the thin pool.
     *
     * @param  array<string, StorageConfig>  $configs
     * @param  array<string, DirectoryMount>  $mounts
     */
    private static function matchStorages(Node $node, NodePool $pool, array $configs, array $mounts): void
    {
        $paths = array_keys($mounts);
        $names = $datasets = [];
        foreach ($node->storages as $storage) {
            $config = $configs[$storage->name] ?? null;
            if ($config === null) {
                continue;
            }

            $path = $config->type === 'dir' && $config->path !== null ? StorageDisks::mount($config->path, $paths) : null;
            $mount = $path === null ? null : ($mounts[$path] ?? null);
            $matches = match ($pool->kind) {
                NodePoolKind::Lvm => in_array($config->type, ['lvm', 'lvmthin'], true) && $config->volumeGroup === $pool->name,
                NodePoolKind::LvmThin => $config->type === 'lvmthin' && $config->volumeGroup === $pool->volume_group && $config->thinPool === $pool->name,
                NodePoolKind::Directory => $path === $pool->name,
                NodePoolKind::Zfs => $config->zpool() === $pool->name
                    || ($mount?->filesystem === 'zfs' && explode('/', $mount->device ?? '')[0] === $pool->name),
            };
            if ($matches) {
                $names[] = $storage->name;
                if ($config->zpool() !== null) {
                    $datasets[$storage->name] = $config->pool;
                }
            }
        }

        sort($names);

        $pool->forceFill(['storages' => $names]);
        if ($pool->kind === NodePoolKind::Zfs) {
            $pool->forceFill(['details' => ['datasets' => $datasets] + $pool->details]);
        }
    }
}
