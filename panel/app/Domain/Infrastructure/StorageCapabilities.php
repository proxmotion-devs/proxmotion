<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Models\Storage;
use App\Provisioning\LinkedClones;

/**
 * What the panel can do with a storage (docs/adr/0107), by the same rules its
 * operations follow. `qcow2`: only for disks in that format, which the panel
 * asks for itself.
 */
final class StorageCapabilities
{
    /** What Proxmox VE 9 ships; any other type was added by a plugin (docs/adr/0108 §4). */
    private const array BUILT_IN = ['dir', 'nfs', 'cifs', 'btrfs', 'cephfs', 'glusterfs', 'lvm', 'lvmthin', 'zfspool', 'zfs', 'rbd', 'iscsi', 'iscsidirect', 'nvmeof', 'pbs', 'esxi'];

    /**
     * @return array{plugin: bool, disks: bool, containers: bool, templates: bool, linked_clones: string, snapshots: string, rollback: string|null, grows_with_snapshots: bool, offline_copies: string|null, backups: bool, isos: bool, archives: bool, imports: bool, snippets: bool}
     */
    public static function of(Storage $storage): array
    {
        $holds = fn (string $content): bool => in_array($content, $storage->content, true);
        $disks = $storage->supportsVmDisks();
        $snapshots = $disks && $storage->takesSnapshots();

        return [
            'plugin' => ! in_array($storage->type, self::BUILT_IN, true),
            'disks' => $disks,
            'containers' => $holds('rootdir'),
            // Proxmox turns no VM on plain LVM or a raw LUN into a template.
            'templates' => $disks && ! in_array($storage->type, ['lvm', 'iscsi', 'iscsidirect', 'zfs', 'nvmeof'], true),
            'linked_clones' => $disks ? LinkedClones::support($storage) : 'no',
            'snapshots' => ! $snapshots ? 'no' : ($storage->imageFormat() === null ? 'yes' : 'qcow2'),
            'rollback' => ! $snapshots ? null : ($storage->rollsBackOnlyToNewest() ? 'newest' : 'any'),
            'grows_with_snapshots' => $snapshots && $storage->growsWithSnapshots(),
            'offline_copies' => ! $disks ? null : ($storage->copiesRaw() ? 'raw' : 'same'),
            'backups' => $storage->supportsBackups(),
            'isos' => $holds('iso'),
            'archives' => $holds('vztmpl'),
            'imports' => $holds('import'),
            'snippets' => $holds('snippets'),
        ];
    }

    /**
     * Every storage of the administrator's nodes; a shared one, and one with
     * the same name and rules on every node, once per cluster.
     *
     * @return list<array<string, mixed>>
     */
    public static function page(): array
    {
        $rows = [];
        $storages = Storage::query()->inScope()
            ->whereHas('node', fn ($query) => $query->withoutTrashed()->whereHas('cluster'))
            ->where(fn ($query) => $query->where('is_available', true)->orWhereNotNull('unavailable_since'))
            ->with('node.cluster:id,uuid,name')->orderBy('name')->orderBy('id')->get();

        foreach ($storages as $storage) {
            $capabilities = self::of($storage);
            $key = json_encode([$storage->node->cluster_id, $storage->name, $storage->type, $storage->is_shared, $capabilities]);
            $rows[$key] ??= [
                'cluster' => $storage->node->cluster->only(['uuid', 'name']),
                'name' => $storage->name,
                'type' => $storage->type,
                'shared' => $storage->is_shared,
                'volume_chains' => $storage->volume_chains,
                'nodes' => [],
                'capabilities' => $capabilities,
            ];
            $rows[$key]['nodes'][] = $storage->node->name;
        }

        usort($rows, fn (array $a, array $b): int => [$a['cluster']['name'], $a['name']] <=> [$b['cluster']['name'], $b['name']]);

        return $rows;
    }
}
