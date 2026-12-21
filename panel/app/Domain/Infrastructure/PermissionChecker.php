<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Models\Cluster;
use App\Proxmox\ProxmoxClientFactory;

/**
 * Asks Proxmox which privileges the cluster's API token has, lists the ones the
 * panel needs but doesn't have, and flags privileges the token should NOT have
 * (least privilege: a leaked token must not be root-equivalent).
 */
final readonly class PermissionChecker
{
    private const VM_PRIVILEGES = [
        'VM.Audit', 'VM.Allocate', 'VM.Clone', 'VM.PowerMgmt', 'VM.Console',
        'VM.Config.CPU', 'VM.Config.Memory', 'VM.Config.Disk',
        'VM.Config.Network', 'VM.Config.Cloudinit', 'VM.Config.Options',
        // Moving servers to other nodes and clusters (docs/adr/0037).
        'VM.Migrate',
        // Snapshots and backups (docs/adr/0051).
        'VM.Snapshot', 'VM.Snapshot.Rollback', 'VM.Backup',
    ];

    /**
     * What the incoming move token needs on /vms: the target writes the copied
     * VM's configuration through the same update as `PUT .../config`, which
     * checks a VM.Config.* privilege per key (boot needs VM.Config.Disk, the
     * cloud-init drive VM.Config.CDROM; Proxmox's qemu-server, 2026-12-06,
     * docs/adr/0037 §5).
     */
    private const INCOMING_REQUIRED_ON_VMS = [
        'VM.Allocate',
        'VM.Config.CPU', 'VM.Config.Memory', 'VM.Config.HWType', 'VM.Config.Options',
        'VM.Config.Disk', 'VM.Config.CDROM', 'VM.Config.Network', 'VM.Config.Cloudinit',
    ];

    /**
     * What the incoming move token may not do on /vms: nothing that runs,
     * watches or reaches into the VMs (docs/adr/0037 §5).
     */
    private const INCOMING_FORBIDDEN_ON_VMS = ['VM.PowerMgmt', 'VM.Console', 'VM.Monitor', 'VM.GuestAgent.Unrestricted'];

    /**
     * Privileges that let a token take over the whole Proxmox installation.
     */
    public const DANGEROUS_PRIVILEGES = ['Permissions.Modify', 'User.Modify', 'Realm.Allocate', 'Sys.Modify', 'Sys.Console'];

    public function __construct(private ProxmoxClientFactory $clients) {}

    /**
     * @return list<array{path: string, purpose: string, missing: list<string>, excess: list<string>}>
     */
    public function check(Cluster $cluster): array
    {
        $access = $this->clients->forCluster($cluster)->access();
        $results = [];

        foreach ($this->requirements($cluster) as [$path, $purpose, $required, $forbidden]) {
            $granted = $access->privilegesOn($path);

            $results[] = [
                'path' => $path,
                'purpose' => $purpose,
                'missing' => array_values(array_diff($required, $granted)),
                'excess' => array_values(array_intersect($forbidden, $granted)),
            ];
        }

        return $results;
    }

    /**
     * The same for the cluster's incoming move token (docs/adr/0037 §5):
     * receiving a remote migration needs Sys.Incoming on / and VM.Allocate plus
     * the VM.Config.* privileges on /vms (the new VMID is in no pool yet), putting the VM into the resource
     * pool Pool.Allocate. Empty without an incoming token.
     *
     * @return list<array{path: string, purpose: string, missing: list<string>, excess: list<string>}>
     */
    public function checkIncoming(Cluster $cluster): array
    {
        $connection = $cluster->incomingConnection();

        if ($connection === null) {
            return [];
        }

        $access = $this->clients->make($connection)->access();
        $requirements = [
            ['/', 'Receive servers from other clusters', ['Sys.Incoming', 'Sys.Audit'], self::DANGEROUS_PRIVILEGES],
            ['/vms', 'Create the moved VM', self::INCOMING_REQUIRED_ON_VMS, self::INCOMING_FORBIDDEN_ON_VMS],
            ['/storage', 'Allocate the copied disks', ['Datastore.AllocateSpace'], []],
            ['/sdn/zones/localnetwork', 'Attach the moved VM to a bridge', ['SDN.Use'], []],
        ];

        if ($cluster->resource_pool !== null) {
            $requirements[] = ["/pool/{$cluster->resource_pool}", 'Put the moved VM into the resource pool', ['Pool.Allocate', 'Pool.Audit'], []];
        }

        return array_map(function (array $requirement) use ($access) {
            [$path, $purpose, $required, $forbidden] = $requirement;
            $granted = $access->privilegesOn($path);

            return [
                'path' => $path,
                'purpose' => $purpose,
                'missing' => array_values(array_diff($required, $granted)),
                'excess' => array_values(array_intersect($forbidden, $granted)),
            ];
        }, $requirements);
    }

    /**
     * Guest agent commands (exec, file-write, set-user-password) need
     * VM.GuestAgent.Unrestricted since Proxmox VE 9 (per the API viewer);
     * Proxmox VE 8 checked VM.Monitor instead (not verified on a real 8.x).
     */
    private static function guestAgentPrivilege(?string $pveVersion): string
    {
        $major = $pveVersion !== null && preg_match('/^(\d+)\./', $pveVersion, $m) === 1 ? (int) $m[1] : null;

        return $major !== null && $major < 9 ? 'VM.Monitor' : 'VM.GuestAgent.Unrestricted';
    }

    /**
     * @return list<array{string, string, list<string>, list<string>}>
     */
    private function requirements(Cluster $cluster): array
    {
        $pool = $cluster->resource_pool;
        $vmPath = $pool !== null ? "/pool/{$pool}" : '/vms';
        $vmPrivileges = [...self::VM_PRIVILEGES, self::guestAgentPrivilege($cluster->pve_version)];
        // Pool.Audit: without it Proxmox leaves `pool` out of /cluster/resources, so the
        // panel sees no VM in the pool (adoption, unmanaged VMs in drift reports;
        // verified 2026-12-09, PVE 9.3.1). An ACL on the pool replaces PVEAuditor from /.
        $poolPrivileges = $pool !== null ? [...$vmPrivileges, 'Pool.Allocate', 'Pool.Audit'] : $vmPrivileges;

        $requirements = [
            // Not VM.Audit: from / it reaches every guest of the datacenter, see /vms below (docs/adr/0071 §3).
            ['/', 'Read nodes, storages and networks', ['Sys.Audit'], self::DANGEROUS_PRIVILEGES],
            [$vmPath, 'Create and manage servers', $poolPrivileges, []],
            // Datastore.Audit again: an ACL on /storage replaces PVEAuditor from /, and
            // without it /cluster/resources lists no storage, so every storage
            // became unavailable at the next sync (verified 2026-12-11, PVE 9.3.1).
            // Never Datastore.Allocate: it reaches every volume and backup of every guest,
            // also those outside the pool on Proxmox Backup Server (docs/adr/0071 §3).
            ['/storage', 'Allocate server disks', ['Datastore.AllocateSpace', 'Datastore.Audit'], $pool !== null ? ['Datastore.Allocate'] : []],
            ['/sdn/zones/localnetwork', 'Attach servers to bridges', ['SDN.Use'], []],
        ];

        if ($pool !== null) {
            // With a pool, the token must not be able to see or touch VMs outside of it
            // (/vms is what every VM outside the pool inherits).
            $requirements[] = ['/vms', 'Must not see or manage VMs outside the resource pool', [], $vmPrivileges];
        }

        // Templates the panel clones (mapped to an OS template) must be readable and clonable:
        // in the resource pool, in a templates pool, or with an ACL of their own (docs/adr/0071 §3).
        // Other templates on the cluster are not the panel's business.
        foreach ($cluster->proxmoxTemplates()->whereHas('osTemplates')->orderBy('vmid')->pluck('vmid') as $vmid) {
            $requirements[] = ["/vms/{$vmid}", 'Clone this template (PVETemplateUser on it, or the template in a pool the token reads)', ['VM.Audit', 'VM.Clone'], []];
        }

        return $requirements;
    }
}
