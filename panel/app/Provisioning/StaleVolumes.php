<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Models\Server;
use App\Provisioning\Exceptions\ForeignVm;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxClientFactory;

/**
 * Old copies of a server's disks left behind by a disk move. Proxmox copies
 * the cloud-init drive of a running VM instead of mirroring it, and cannot
 * delete the old volume while the VM's QEMU process still has it open
 * ("Logical volume … in use", PVE 9.3.1, 2026-12-13); after a restart
 * through Proxmox (a new QEMU process) it can. The panel keeps such volumes
 * on the server and deletes them at its next start or restart through the
 * panel, and when it is terminated.
 *
 * Each entry names the cluster, node and VMID it was left on. An entry is
 * only ever deleted there: a server moved to another node or cluster (where
 * another VM may have its old VMID), reinstalled or restored drops them.
 */
final readonly class StaleVolumes
{
    public function __construct(private ProxmoxClientFactory $clients) {}

    /**
     * Delete a volume of the server's node; false when Proxmox refused.
     * A volume the VM's configuration names is never deleted: a later
     * reinstall, restore or disk move may have created a live disk under the
     * same name, and a file storage deletes a file in use without a word.
     *
     * Deleting through the storage needs `Datastore.Allocate` on it, which
     * the panel's token does not have (PVE 9.3.1, 2026-12-16). With
     * $detachFrom, a volume of that VM Proxmox refused this way is attached
     * to it as an unused disk and deleted through its configuration, which
     * `VM.Config.Disk` on the VM allows. Only when the VM's QEMU process
     * cannot have the volume open (the VM is stopped, or was started after
     * the volume was left): a volume in use fails the deletion after
     * Proxmox recorded the unused disk as a pending change.
     *
     * @param  array<string, mixed>|null  $config  the VM's current configuration, when it still exists
     */
    public static function remove(ProxmoxClient $client, string $node, string $volume, ?array $config = null, ?int $detachFrom = null): bool
    {
        $storage = strstr($volume, ':', true);

        if ($storage === false) {
            return true;
        }

        if ($config !== null) {
            $activeReferenced = self::referenced(array_filter(
                $config,
                fn ($key): bool => preg_match('/\Aunused\d+\z/', $key) !== 1,
                ARRAY_FILTER_USE_KEY,
            ));

            if (in_array($volume, $activeReferenced, true)) {
                return true;
            }

            $unusedKey = self::unusedKey($config, $volume);

            if ($unusedKey !== null) {
                return $detachFrom !== null && self::removeThroughVm($client, $node, $volume, $config, $detachFrom, $unusedKey);
            }
        }

        try {
            if (! in_array($volume, $client->nodes()->volumes($node, $storage), true)) {
                return true;
            }

            $upid = $client->nodes()->deleteVolume($node, $storage, $volume);

            if ($upid !== null) {
                $client->taskWaiter()->wait($upid, timeoutSeconds: 120);
            }
        } catch (ProxmoxException) {
            return $detachFrom !== null && $config !== null && self::removeThroughVm($client, $node, $volume, $config, $detachFrom);
        }

        return true;
    }

    /**
     * Attach $volume to VM $vmid as its first free unusedN (or reuse an
     * existing unusedN slot from an earlier partial attempt) and delete that:
     * Proxmox then frees the volume under the VM's own privileges.
     *
     * @param  array<string, mixed>  $config
     */
    private static function removeThroughVm(ProxmoxClient $client, string $node, string $volume, array $config, int $vmid, ?string $existingKey = null): bool
    {
        // Never another VM's volume: deleting the unused disk frees whatever it names.
        if (! self::belongsTo($volume, $vmid)) {
            return false;
        }

        $key = $existingKey;
        if ($key === null) {
            for ($index = 0; $index < 256; $index++) {
                if (! array_key_exists("unused{$index}", $config)) {
                    $key = "unused{$index}";
                    break;
                }
            }
        }

        if ($key === null) {
            return false;
        }

        try {
            $qemu = $client->qemu($node);
            if ($existingKey === null) {
                $qemu->updateConfig($vmid, [$key => $volume]);
            }
            $qemu->updateConfig($vmid, [], [$key]);
        } catch (ProxmoxException) {
            return false;
        }

        return true;
    }

    /**
     * Find the unusedN config key referencing $volume, if any.
     *
     * @param  array<string, mixed>  $config
     */
    private static function unusedKey(array $config, string $volume): ?string
    {
        foreach ($config as $key => $value) {
            if (preg_match('/\Aunused\d+\z/', $key) === 1
                && is_string($value) && preg_match('/^(?:file=)?([^:,\/=\s]+:[^,\s]+)/', $value, $match) === 1
                && $match[1] === $volume) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Combine active VM configuration with pending changes without overwriting
     * active entries, so volumes referenced by either stay protected.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $pending
     * @return array<string, mixed>
     */
    public static function withPending(array $config, array $pending): array
    {
        foreach ($pending as $key => $value) {
            if (is_string($value)) {
                $config["pending:{$key}"] = $value;
            }
        }

        return $config;
    }

    /**
     * The volume ids a VM configuration names (disks, unused disks, the
     * cloud-init drive, EFI disk, TPM state).
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function referenced(array $config): array
    {
        $volumes = [];

        foreach ($config as $value) {
            if (is_string($value) && preg_match('/^(?:file=)?([^:,\/=\s]+:[^,\s]+)/', $value, $match) === 1) {
                $volumes[] = $match[1];
            }
        }

        return $volumes;
    }

    /**
     * Whether a volume id is one of VM $vmid's own volumes
     * (`vm-<vmid>-…`, `base-<vmid>-…`, or in the `<vmid>/` directory of a
     * file storage).
     */
    public static function belongsTo(string $volume, int $vmid): bool
    {
        return preg_match('/^[^:]+:(?:'.$vmid.'\/|(?:[^\/]*\/)?(?:vm|base)-'.$vmid.'-)/', $volume) === 1;
    }

    /** Remember a volume of the server's current cluster, node and VMID to delete later. */
    public static function remember(Server $server, string $volume): void
    {
        $entry = ['cluster_id' => $server->cluster_id, 'node' => $server->node->name, 'vmid' => $server->vmid, 'volume' => $volume];
        $entries = array_values(array_filter(self::entries($server), fn (array $kept) => $kept != $entry));

        $server->forceFill(['stale_volumes' => [...$entries, $entry]])->save();
    }

    /** No longer delete $volume: the VM uses it again. */
    public static function forget(Server $server, string $volume): void
    {
        $left = array_values(array_filter(self::entries($server), fn (array $entry) => $entry['volume'] !== $volume));
        $server->forceFill(['stale_volumes' => $left === [] ? null : $left])->save();
    }

    /** Drop every entry, e.g. once the VM was recreated or moved: nothing of them is deleted. */
    public static function drop(Server $server): void
    {
        if ($server->stale_volumes !== null) {
            $server->forceFill(['stale_volumes' => null])->save();
        }
    }

    /**
     * The server's entries; plain volume ids of earlier versions count as
     * left on its current cluster, node and VMID.
     *
     * @return list<array{cluster_id: int|null, node: string, vmid: int|null, volume: string}>
     */
    public static function entries(Server $server): array
    {
        $entries = [];

        foreach ($server->stale_volumes ?? [] as $entry) {
            if (is_string($entry)) {
                $entries[] = ['cluster_id' => $server->cluster_id, 'node' => $server->node->name, 'vmid' => $server->vmid, 'volume' => $entry];
            } elseif (is_string($entry['volume'] ?? null)) {
                $entries[] = [
                    'cluster_id' => is_int($entry['cluster_id'] ?? null) ? $entry['cluster_id'] : null,
                    'node' => is_string($entry['node'] ?? null) ? $entry['node'] : '',
                    'vmid' => is_int($entry['vmid'] ?? null) ? $entry['vmid'] : null,
                    'volume' => $entry['volume'],
                ];
            }
        }

        return $entries;
    }

    /**
     * Delete the volumes the server left behind, keeping those Proxmox still
     * refuses. Only entries of its current cluster, node and VMID that are
     * the VM's own volumes are ever deleted; others are dropped. A volume
     * its VM uses again is forgotten, never deleted. Unless the VM is gone
     * ($vmDeleted), nothing is deleted while its configuration cannot be
     * read on the server's node.
     */
    public function clean(Server $server, bool $vmDeleted = false): void
    {
        if (($server->stale_volumes ?? []) === []) {
            return;
        }

        $client = $this->clients->forCluster($server->cluster);
        $config = null;

        if (! $vmDeleted) {
            try {
                $qemu = $client->qemu($server->node->name);
                $config = $qemu->config($server->vmid);
            } catch (ProxmoxException) {
                return;
            }

            if ($config === null) {
                return;
            }

            // A template, another server's VM or one the panel never made under the VMID:
            // none of its volumes is the server's to delete.
            try {
                app(VmOwnership::class)->assertConfig($config, $server);
            } catch (ForeignVm) {
                return;
            }

            try {
                // Snapshots or pending config changes may still reference an old volume (especially on file storages).
                if ($qemu->snapshots($server->vmid) !== []) {
                    return;
                }

                $config = self::withPending($config, $qemu->pendingChanges($server->vmid));
            } catch (ProxmoxException) {
                return;
            }
        }

        $left = array_values(array_filter(
            self::entries($server),
            fn (array $entry) => $entry['cluster_id'] === $server->cluster_id
                && $entry['node'] === $server->node->name
                && $entry['vmid'] === $server->vmid
                && self::belongsTo($entry['volume'], $server->vmid)
                // Called once the VM was started again or deleted: its QEMU process no longer has the volume open.
                && ! self::remove($client, $server->node->name, $entry['volume'], $config, $vmDeleted ? null : $server->vmid),
        ));

        $server->forceFill(['stale_volumes' => $left === [] ? null : $left])->save();
    }
}
