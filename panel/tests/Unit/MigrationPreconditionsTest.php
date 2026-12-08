<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Proxmox\Data\MigrationPreconditions;
use PHPUnit\Framework\TestCase;

/**
 * GET /nodes/{node}/qemu/{vmid}/migrate before a move inside a cluster
 * (docs/adr/0037 §2).
 */
class MigrationPreconditionsTest extends TestCase
{
    public function test_an_allowed_node_listed_without_reasons_in_not_allowed_nodes_is_allowed(): void
    {
        // What Proxmox VE 9.3.1 answered for a running VM on local LVM-thin (2026-12-06).
        $preconditions = MigrationPreconditions::fromArray([
            'running' => 1,
            'allowed_nodes' => ['pve-b'],
            'not_allowed_nodes' => ['pve-b' => []],
            'local_resources' => [],
            'local_disks' => [['volid' => 'local-lvm:vm-100-disk-0', 'shared' => 0]],
        ]);

        $this->assertNull($preconditions->refusal('pve-b'));
    }

    public function test_a_node_missing_from_allowed_nodes_is_refused_with_its_reason(): void
    {
        $preconditions = MigrationPreconditions::fromArray([
            'running' => 0,
            'allowed_nodes' => ['pve-c'],
            'not_allowed_nodes' => ['pve-b' => ['unavailable_storages' => ['local-zfs']]],
        ]);

        $this->assertSame(
            ['The node :node lacks the storage :storages the VM uses.', ['node' => 'pve-b', 'storages' => 'local-zfs']],
            $preconditions->refusal('pve-b'),
        );
        $this->assertSame(['Proxmox does not allow moving the VM to :node.', ['node' => 'pve-d']], $preconditions->refusal('pve-d'));
        $this->assertNull($preconditions->refusal('pve-c'));

        // Disks copied to a storage of the target (targetstorage) need none of the VM's storages there.
        $this->assertNull($preconditions->refusal('pve-b', disksMapped: true));
        $this->assertSame(['Proxmox does not allow moving the VM to :node.', ['node' => 'pve-d']], $preconditions->refusal('pve-d', disksMapped: true));
    }

    public function test_without_allowed_nodes_only_a_listed_reason_refuses(): void
    {
        $preconditions = MigrationPreconditions::fromArray([
            'running' => 1,
            'not_allowed_nodes' => ['pve-b' => [], 'pve-c' => ['unavailable_storages' => ['local-zfs']]],
        ]);

        $this->assertNull($preconditions->refusal('pve-b'));
        $this->assertNotNull($preconditions->refusal('pve-c'));
    }

    public function test_local_devices_keep_the_vm_on_its_node(): void
    {
        $preconditions = MigrationPreconditions::fromArray([
            'running' => 1,
            'allowed_nodes' => ['pve-b'],
            'local_resources' => ['hostpci0'],
        ]);

        $this->assertSame(['The VM uses local devices (:devices) that keep it on its node.', ['devices' => 'hostpci0']], $preconditions->refusal('pve-b'));
    }
}
