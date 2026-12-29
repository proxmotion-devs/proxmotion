<?php

namespace Tests\Concerns;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/**
 * Fakes the Proxmox API with the JSON fixtures in tests/Fixtures/proxmox.
 */
trait FakesProxmox
{
    /**
     * @param  array<string, mixed>  $overrides  extra or replacement URL patterns (matched first)
     */
    protected function fakeProxmox(array $overrides = []): Factory
    {
        // Array union: overrides win on identical patterns and are matched first otherwise.
        return Http::preventStrayRequests()->fake($overrides + [
            '*/api2/json/version' => $this->proxmoxFixture('version'),
            '*/api2/json/cluster/status' => $this->proxmoxFixture('cluster-status'),
            '*/api2/json/nodes' => $this->proxmoxFixture('nodes'),
            '*/api2/json/cluster/resources?type=storage' => $this->proxmoxFixture('cluster-resources-storage'),
            '*/api2/json/cluster/resources?type=vm' => $this->proxmoxFixture('cluster-resources-vm'),
            '*/api2/json/nodes/*/network?type=any_bridge' => $this->proxmoxFixture('node-network-bridges'),
            '*/api2/json/cluster/firewall/options' => $this->proxmoxFixture('cluster-firewall-options'),
            // Where templates' disks are (docs/adr/0058).
            '*/api2/json/nodes/*/qemu/*/config' => Http::response(['data' => [
                'scsi0' => 'local-lvm:base-9000-disk-0,size=10G',
                'ide2' => 'local-lvm:vm-9000-cloudinit,media=cdrom',
                'ide0' => 'local:iso/installer.iso,media=cdrom',
                'template' => 1,
            ]]),
            '*/api2/json/cluster/ha/status/current' => Http::response(['data' => []]),
            '*/api2/json/cluster/ha/resources' => Http::response(['data' => []]),
            // Storage health (docs/adr/0047).
            '*/api2/json/storage' => $this->proxmoxFixture('storage'),
            '*/api2/json/cluster/ceph/status' => $this->proxmoxFixture('cluster-ceph-status'),
            '*/api2/json/cluster/ceph/flags' => Http::response(['data' => []]),
            '*/api2/json/nodes/*/ceph/osd' => Http::response(['data' => ['root' => ['leaf' => 0, 'children' => []]]]),
            '*/api2/json/nodes/*/ceph/*' => Http::response(['data' => []]),
            '*/api2/json/nodes/*/disks/list' => $this->proxmoxFixture('node-disks'),
            '*/api2/json/nodes/*/disks/zfs' => $this->proxmoxFixture('node-zfs'),
            '*/api2/json/nodes/*/disks/lvmthin' => $this->proxmoxFixture('node-lvmthin'),
            '*/api2/json/nodes/*/san/luns' => Http::response(['data' => []]),
            '*/api2/json/nodes/*/san/iscsi/target' => Http::response(['data' => []]),
            // Which disks storages live on.
            '*/api2/json/nodes/*/disks/lvm' => $this->proxmoxFixture('node-disks-lvm'),
            '*/api2/json/nodes/*/disks/zfs/*' => $this->proxmoxFixture('node-zfs-pool'),
            '*/api2/json/nodes/*/disks/directory' => $this->proxmoxFixture('node-disks-directory'),
            // The node's own system (docs/adr/0098).
            '*/api2/json/nodes/*/status' => $this->proxmoxFixture('node-status'),
            '*/api2/json/nodes/*/apt/versions' => $this->proxmoxFixture('node-apt-versions'),
            '*/api2/json/nodes/*/apt/update' => $this->proxmoxFixture('node-apt-update'),
            // Backup and replication jobs (docs/adr/0111).
            '*/api2/json/cluster/backup' => Http::response(['data' => []]),
            '*/api2/json/nodes/*/replication' => Http::response(['data' => []]),
            '*/api2/json/nodes/*/tasks?*' => $this->proxmoxFixture('node-apt-refreshes'),
            '*/api2/json/nodes/*/apt/repositories' => $this->proxmoxFixture('node-apt-repositories'),
            // Disk temperatures (docs/adr/0059 §2).
            '*/api2/json/nodes/*/disks/smart*' => $this->proxmoxFixture('node-disk-smart-nvme'),
        ]);
    }

    protected function proxmoxFixture(string $name, int $status = 200): PromiseInterface
    {
        $json = file_get_contents(base_path("tests/Fixtures/proxmox/{$name}.json"));

        return Http::response((string) $json, $status, ['Content-Type' => 'application/json']);
    }
}
