<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Models\Server;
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
     * @param  array<string, mixed>|null  $config  the VM's current configuration, when it still exists
     */
    public static function remove(ProxmoxClient $client, string $node, string $volume, ?array $config = null): bool
    {
        $storage = strstr($volume, ':', true);

        if ($storage === false || ($config !== null && in_array($volume, self::referenced($config), true))) {
            return true;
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
            return false;
        }

        return true;
    }

    /** Remember a volume to delete later. */
    public static function remember(Server $server, string $volume): void
    {
        $server->forceFill(['stale_volumes' => array_values(array_unique([...$server->stale_volumes ?? [], $volume]))])->save();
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
     * Delete the volumes the server left behind, keeping those Proxmox still
     * refuses. A volume its VM uses again is forgotten, never deleted. Unless
     * the VM is gone ($vmDeleted), nothing is deleted while its configuration
     * cannot be read on the server's node.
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
                $config = $client->qemu($server->node->name)->config($server->vmid);
            } catch (ProxmoxException) {
                return;
            }

            if ($config === null) {
                return;
            }
        }

        $left = array_values(array_filter(
            $server->stale_volumes ?? [],
            fn (string $volume) => ! self::remove($client, $server->node->name, $volume, $config),
        ));

        $server->forceFill(['stale_volumes' => $left === [] ? null : $left])->save();
    }
}
