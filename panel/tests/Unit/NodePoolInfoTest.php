<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Proxmox\Data\DirectoryMount;
use App\Proxmox\Data\ThinPoolInfo;
use App\Proxmox\Data\VolumeGroupInfo;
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
}
