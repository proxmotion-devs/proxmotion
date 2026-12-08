<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\ProxmoxTemplate;
use App\Models\Storage;
use PHPUnit\Framework\TestCase;

class StorageCopiesToTest extends TestCase
{
    private function storage(string $type): Storage
    {
        return (new Storage)->forceFill(['type' => $type]);
    }

    public function test_disks_copy_between_storages_proxmox_has_a_format_in_common_for(): void
    {
        // PVE 9.3.1 (2026-12-07): the same type, and raw images between LVM-thin and file storages.
        foreach ([['zfspool', 'zfspool'], ['lvmthin', 'lvmthin'], ['dir', 'nfs'], ['dir', 'lvmthin'], ['lvmthin', 'dir'], ['nfs', 'lvmthin']] as [$source, $target]) {
            $this->assertTrue($this->storage($source)->copiesTo($this->storage($target)), "{$source} to {$target}");
        }

        // ZFS only to ZFS; storages not verified only to their own type.
        foreach ([['lvmthin', 'zfspool'], ['zfspool', 'lvmthin'], ['dir', 'zfspool'], ['zfspool', 'dir'], ['lvmthin', 'rbd'], ['rbd', 'dir']] as [$source, $target]) {
            $this->assertFalse($this->storage($source)->copiesTo($this->storage($target)), "{$source} to {$target}");
        }
    }

    public function test_images_other_than_raw_go_offline_only_to_file_storages(): void
    {
        $formats = ProxmoxTemplate::imageFormatsOf([
            'scsi0' => 'files:109/vm-109-disk-1.qcow2,discard=on,iothread=1,size=30G',
            'scsi1' => 'local-lvm:vm-109-disk-2,size=10G',
            'efidisk0' => 'files:109/vm-109-disk-3.raw,efitype=4m,format=raw,size=528K',
            'ide0' => 'files:109/vm-109-cloudinit.raw,media=cdrom,size=4M',
            'ide2' => 'local:iso/debian.iso,media=cdrom',
            'net0' => 'virtio=BC:24:11:00:00:01,bridge=vmbr0',
        ]);

        $this->assertSame(['qcow2', 'raw'], $formats);
        $this->assertSame(['vmdk'], ProxmoxTemplate::imageFormatsOf(['sata0' => 'files:100/disk.raw,format=vmdk']));
        $this->assertTrue($this->storage('dir')->takesImagesOffline($formats));
        $this->assertFalse($this->storage('lvmthin')->takesImagesOffline($formats));
        $this->assertTrue($this->storage('lvmthin')->takesImagesOffline(['raw']));
    }
}
