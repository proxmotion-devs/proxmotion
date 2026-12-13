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
     */
    public static function remove(ProxmoxClient $client, string $node, string $volume): bool
    {
        $storage = strstr($volume, ':', true);

        if ($storage === false) {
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
     * Delete the volumes the server left behind, keeping those Proxmox still refuses.
     */
    public function clean(Server $server): void
    {
        if (($server->stale_volumes ?? []) === []) {
            return;
        }

        $client = $this->clients->forCluster($server->cluster);
        $left = array_values(array_filter(
            $server->stale_volumes ?? [],
            fn (string $volume) => ! self::remove($client, $server->node->name, $volume),
        ));

        $server->forceFill(['stale_volumes' => $left === [] ? null : $left])->save();
    }
}
