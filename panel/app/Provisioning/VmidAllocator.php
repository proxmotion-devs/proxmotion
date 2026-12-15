<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Domain\Settings\PanelSettings;
use App\Models\Cluster;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\TemplateCopy;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Proxmox\Data\VmResource;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;

/**
 * Finds a VMID that is free both on Proxmox and in the panel. Terminated
 * servers keep their VMID only as history, and moves into a cluster
 * hold their target VMID until they are recorded (docs/adr/0037 §4). Callers
 * hold the location's provisioning lock for discovery and recheck the
 * reservation under a database lock before they write it.
 */
final readonly class VmidAllocator
{
    public function __construct(private ProxmoxClientFactory $clients) {}

    /**
     * Run in the reservation transaction before writing a newly selected VMID.
     * One cluster lock covers servers, incoming moves and template copies.
     */
    public function assertAvailableForReservation(Cluster $cluster, int $vmid): void
    {
        Cluster::query()->whereKey($cluster->id)->lockForUpdate()->firstOrFail();

        if (Server::query()->occupying()->where('cluster_id', $cluster->id)->where('vmid', $vmid)->exists()
            || in_array($vmid, [...ServerMove::heldVmids($cluster), ...TemplateCopy::heldVmids($cluster)], true)) {
            throw new ProvisioningException('Another order took the same service id or VMID at the same time. Try again.');
        }
    }

    /**
     * All VMIDs currently present on Proxmox in the cluster (single API call).
     *
     * @return array<int, int> flipped map of vmid => index
     *
     * @throws ProxmoxException
     */
    public function occupiedOnCluster(Cluster $cluster): array
    {
        return array_flip(array_map(
            fn (VmResource $guest): int => $guest->vmid,
            $this->clients->forCluster($cluster)->cluster()->guests(),
        ));
    }

    /**
     * $preferred when it is free, else the first free VMID from Proxmox's
     * next free one (and PROXMOTION_MIN_VMID) upwards.
     *
     * @param  array<int, int>|null  $occupiedOnCluster  pre-fetched Proxmox guests map (vmid => index)
     *
     * @throws ProvisioningException
     */
    public function firstFree(Cluster $cluster, ?int $preferred = null, ?array $occupiedOnCluster = null): int
    {
        $proxmox = $this->clients->forCluster($cluster)->cluster();
        $occupiedOnCluster ??= $this->occupiedOnCluster($cluster);
        $minimum = (int) PanelSettings::get('min_vmid');
        // Moves into the cluster and copies of templates hold theirs until they finish.
        $held = array_flip([...ServerMove::heldVmids($cluster), ...TemplateCopy::heldVmids($cluster)]);

        if (
            $preferred !== null
            && $preferred >= $minimum
            && ! isset($held[$preferred])
            && ! isset($occupiedOnCluster[$preferred])
            && ! Server::query()->occupying()->where('cluster_id', $cluster->id)->where('vmid', $preferred)->exists()
            && $proxmox->isVmidFree($preferred)
        ) {
            return $preferred;
        }

        // Optionally keep the panel's VMs in their own range, apart from VMs managed by hand.
        $candidate = max($proxmox->nextVmid(), $minimum);
        $takenInPanel = array_flip(array_map(
            'intval',
            Server::query()->occupying()->where('cluster_id', $cluster->id)->where('vmid', '>=', $candidate)->pluck('vmid')->all(),
        ));

        for ($proxmoxChecks = 0; $proxmoxChecks < 50; $candidate++) {
            if (isset($held[$candidate]) || isset($takenInPanel[$candidate]) || isset($occupiedOnCluster[$candidate])) {
                continue;
            }

            $proxmoxChecks++;

            if ($proxmox->isVmidFree($candidate)) {
                return $candidate;
            }
        }

        throw new ProvisioningException('No free VMID found on the cluster.');
    }
}
