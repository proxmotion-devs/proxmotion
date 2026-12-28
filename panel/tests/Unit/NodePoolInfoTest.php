<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Proxmox\Data\DirectoryMount;
use App\Proxmox\Data\ThinPoolInfo;
use App\Proxmox\Data\VolumeGroupInfo;
use App\Proxmox\Data\ZfsPoolDetails;
use App\Proxmox\Data\ZfsPoolInfo;
use App\Proxmox\Exceptions\ProxmoxException;
use PHPUnit\Framework\TestCase;

class NodePoolInfoTest extends TestCase
{
    public function test_a_group_needs_both_size_and_free_to_say_how_much_is_used(): void
    {
        $group = VolumeGroupInfo::fromArray([
            'name' => 'pve', 'size' => '536329846784', 'free' => '0', 'lvcount' => '6',
            'children' => [['name' => '/dev/sda3'], [], ['name' => '/dev/sdb']],
        ]);
        $this->assertSame(536329846784, $group->usedBytes);
        $this->assertSame(6, $group->volumes);
        $this->assertSame(['/dev/sda3', '/dev/sdb'], $group->devices);

        $partial = VolumeGroupInfo::fromArray(['name' => 'pve', 'size' => '100']);
        $this->assertNull($partial->usedBytes);
        $this->assertNull($partial->volumes);
        $this->assertNull(VolumeGroupInfo::fromArray(['free' => 0])->sizeBytes);
    }

    public function test_thin_pool_zeroes_are_different_from_missing_values(): void
    {
        $pool = ThinPoolInfo::fromArray(['vg' => 'pve', 'lv' => 'data', 'used' => '0', 'metadata_size' => '1024', 'metadata_used' => 'N/A']);
        $this->assertNull($pool->sizeBytes);
        $this->assertSame(0, $pool->usedBytes);
        $this->assertNull($pool->metadataUsedBytes);
        $this->assertSame(1024, $pool->metadataTotalBytes);
        $this->assertNull($pool->state);
    }

    public function test_a_directory_need_not_report_a_device_or_file_system(): void
    {
        $mount = DirectoryMount::fromArray(['path' => '/mnt/data/']);
        $this->assertSame('/mnt/data', $mount->path);
        $this->assertNull($mount->device);
        $this->assertNull($mount->filesystem);
    }

    public function test_zfs_uses_raw_size_and_alloc_and_preserves_zeroes(): void
    {
        $pool = ZfsPoolInfo::fromArray([
            'name' => 'zfstest', 'health' => 'online', 'size' => '8053063680', 'alloc' => '121344', 'frag' => '0', 'dedup' => '1.23',
        ]);
        $this->assertSame('ONLINE', $pool->health);
        $this->assertSame(8053063680, $pool->sizeBytes);
        $this->assertSame(121344, $pool->usedBytes);
        $this->assertSame(0, $pool->fragmentation);
        $this->assertSame(1.23, $pool->deduplication);
        $this->assertNull(ZfsPoolInfo::fromArray(['name' => 'test', 'free' => 100])->usedBytes);
    }

    public function test_zfs_keeps_the_tree_order_and_counts_only_disks_with_errors(): void
    {
        $details = ZfsPoolDetails::fromArray(['children' => [
            ['name' => 'mirror-0', 'read' => 9, 'children' => [
                ['name' => 'sda', 'leaf' => '1', 'state' => 'ONLINE', 'read' => '0', 'write' => '2', 'cksum' => '-'],
                ['name' => 'sdb', 'leaf' => 1, 'read' => 1, 'cksum' => '5'],
            ]],
            ['name' => 'cache', 'children' => [['name' => 'sdc', 'leaf' => 1]]],
        ]]);
        $this->assertSame(['sda', 'sdb', 'sdc'], $details->devices);
        $this->assertSame([0, 1, 1, 0, 1], array_column($details->vdevs, 'depth'));
        $this->assertSame([
            'depth' => 1, 'name' => 'sda', 'state' => 'ONLINE', 'read' => 0, 'write' => 2, 'cksum' => null, 'disk' => true,
        ], $details->vdevs[1]);
        $this->assertSame(2, $details->faults);
        $this->assertSame('sda', $details->firstFault);
    }

    public function test_zfs_bounds_the_display_without_losing_disk_mappings_or_errors(): void
    {
        $tree = array_fill(0, 256, ['name' => 'disk', 'leaf' => 1]);
        $tree[] = ['name' => '/var/lib/zfs-test.img', 'leaf' => 1, 'cksum' => '1'];
        $details = ZfsPoolDetails::fromArray(['children' => $tree, 'scan' => str_repeat('x', 3000)]);
        $this->assertCount(256, $details->vdevs);
        $this->assertCount(257, $details->devices);
        $this->assertSame('/var/lib/zfs-test.img', $details->firstFault);
        $this->assertSame(2048, strlen((string) $details->scan));

        $this->expectException(ProxmoxException::class);
        ZfsPoolDetails::fromArray(['children' => null]);
    }
}
