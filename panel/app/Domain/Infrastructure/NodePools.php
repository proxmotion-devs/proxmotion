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
use App\Proxmox\Exceptions\ProxmoxException;
use Illuminate\Support\Facades\DB;

/** Reconcile one complete reading of a node's pools (docs/adr/0102). */
final class NodePools
{
    /**
     * @param  list<VolumeGroupInfo>  $groups
     * @param  list<ThinPoolInfo>  $thin
     * @param  list<DirectoryMount>  $mounts
     * @param  array<string, StorageConfig>|null  $configs
     */
    public static function store(Node $node, array $groups, array $thin, array $mounts, ?array $configs, StorageHealthCheck $check): void
    {
        $rows = [];
        $devices = [];
        foreach ($groups as $group) {
            $devices[$group->name] = $group->devices;
            $rows[] = [
                'kind' => NodePoolKind::Lvm, 'name' => $group->name, 'volume_group' => '',
                'devices' => $group->devices, 'size_bytes' => $group->sizeBytes, 'used_bytes' => $group->usedBytes,
                'details' => ['volumes' => $group->volumes],
            ];
        }

        foreach ($thin as $pool) {
            $rows[] = [
                'kind' => NodePoolKind::LvmThin, 'name' => $pool->name, 'volume_group' => $pool->volumeGroup,
                'devices' => $devices[$pool->volumeGroup] ?? [], 'size_bytes' => $pool->sizeBytes, 'used_bytes' => $pool->usedBytes,
                'metadata_size_bytes' => $pool->metadataTotalBytes, 'metadata_used_bytes' => $pool->metadataUsedBytes,
                'details' => ['state' => $pool->state],
            ];
        }

        foreach ($mounts as $mount) {
            $rows[] = [
                'kind' => NodePoolKind::Directory, 'name' => $mount->path, 'volume_group' => '',
                'devices' => $mount->device === null ? [] : [$mount->device],
                'details' => ['path' => $mount->path, 'filesystem' => $mount->filesystem],
            ];
        }

        $paths = array_map(fn (DirectoryMount $mount) => $mount->path, $mounts);
        DB::transaction(function () use ($node, $rows, $configs, $paths, $check): void {
            $existing = $node->pools()->lockForUpdate()->get()->keyBy(fn (NodePool $pool) => self::key($pool->kind, $pool->volume_group, $pool->name));
            $seen = [];

            foreach ($rows as $row) {
                $key = self::key($row['kind'], $row['volume_group'], $row['name']);
                if ($row['name'] === '' || mb_strlen($row['name']) > 512 || mb_strlen($row['volume_group']) > 128
                    || ($row['kind'] === NodePoolKind::LvmThin && $row['volume_group'] === '') || isset($seen[$key])) {
                    throw new ProxmoxException('Incomplete storage pool identity.');
                }

                $seen[$key] = true;
                $pool = $existing->pull($key) ?? $node->pools()->make();
                $appeared = ! $pool->exists || ! $pool->is_present;
                $pool->forceFill($row + ['is_present' => true]);
                if ($configs !== null) {
                    $pool->forceFill(['storages' => self::storages($node, $pool, $configs, $paths)]);
                }
                [$health, $problems] = $check->pool($pool);
                $pool->forceFill(['health' => $health, 'health_problems' => $problems, 'missing_since' => null])->save();

                if ($appeared && $node->pools_read_at !== null) {
                    AuditLog::record('node_pool.appeared', null, $node, $pool->identity());
                }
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
     * @param  list<string>  $paths
     * @return list<string>
     */
    private static function storages(Node $node, NodePool $pool, array $configs, array $paths): array
    {
        $names = [];
        foreach ($node->storages as $storage) {
            $config = $configs[$storage->name] ?? null;
            if ($config === null) {
                continue;
            }

            $matches = match ($pool->kind) {
                NodePoolKind::Lvm => in_array($config->type, ['lvm', 'lvmthin'], true) && $config->volumeGroup === $pool->name,
                NodePoolKind::LvmThin => $config->type === 'lvmthin' && $config->volumeGroup === $pool->volume_group && $config->thinPool === $pool->name,
                NodePoolKind::Directory => $config->type === 'dir' && $config->path !== null && StorageDisks::mount($config->path, $paths) === $pool->name,
            };
            if ($matches) {
                $names[] = $storage->name;
            }
        }

        sort($names);

        return $names;
    }
}
