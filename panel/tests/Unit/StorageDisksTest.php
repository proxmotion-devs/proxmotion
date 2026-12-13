<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Infrastructure\StorageDisks;
use App\Proxmox\Data\StorageConfig;
use PHPUnit\Framework\TestCase;

class StorageDisksTest extends TestCase
{
    private const array DISKS = [
        ['devpath' => '/dev/sda', 'serial' => 'SERIAL-A'],
        ['devpath' => '/dev/sdb', 'serial' => 'unknown'],
        ['devpath' => '/dev/nvme0n1', 'serial' => 'NVME-1'],
    ];

    /**
     * @param  array<string, mixed>  $config
     * @param  array{vgs?: array<string, list<string>>, zfs?: array<string, list<string>>, mounts?: array<string, string>}  $layout
     * @return array{backing: string|null, devpaths: list<string>, guessed: bool}
     */
    private function resolve(array $config, array $layout): array
    {
        return StorageDisks::resolve(
            StorageConfig::fromArray(['storage' => 'test', ...$config]),
            ['vgs' => $layout['vgs'] ?? [], 'zfs' => $layout['zfs'] ?? [], 'mounts' => $layout['mounts'] ?? []],
            self::DISKS,
        );
    }

    public function test_an_lvm_storage_is_on_the_disks_of_its_volume_group(): void
    {
        $this->assertSame(
            ['backing' => 'lvm:vmdata', 'devpaths' => ['/dev/sda', '/dev/nvme0n1'], 'guessed' => false],
            $this->resolve(['type' => 'lvmthin', 'vgname' => 'vmdata', 'thinpool' => 'data'], ['vgs' => ['vmdata' => ['/dev/sda1', '/dev/nvme0n1p2']]]),
        );
    }

    public function test_a_zfs_storage_is_on_its_pools_devices_named_or_by_id(): void
    {
        $this->assertSame(
            ['backing' => 'zfs:tank', 'devpaths' => ['/dev/sda', '/dev/sdb'], 'guessed' => false],
            $this->resolve(['type' => 'zfspool', 'pool' => 'tank/vm'], ['zfs' => ['tank' => ['ata-Model_SERIAL-A-part1', '/dev/sdb']]]),
        );
    }

    public function test_a_pool_of_files_lives_where_its_files_are(): void
    {
        $this->assertSame(
            ['backing' => 'zfs:tank', 'devpaths' => ['/dev/sda'], 'guessed' => true],
            $this->resolve(['type' => 'zfspool', 'pool' => 'tank'], ['vgs' => ['pve' => ['/dev/sda3']], 'zfs' => ['tank' => ['/var/lib/vz/tank.img']]]),
        );
    }

    public function test_a_pool_of_files_on_the_root_pool_itself_ends(): void
    {
        // rpool's file vdev is guessed on rpool again: resolved once, not forever.
        $this->assertSame(
            ['backing' => 'zfs:rpool', 'devpaths' => ['/dev/sda'], 'guessed' => true],
            $this->resolve(['type' => 'zfspool', 'pool' => 'rpool'], ['zfs' => ['rpool' => ['/dev/sda3', '/var/lib/vz/extra.img']]]),
        );
    }

    public function test_a_directory_storage_is_on_its_mount_or_guessed_on_the_root_file_system(): void
    {
        $this->assertSame(
            ['backing' => 'mount:/dev/sdb1', 'devpaths' => ['/dev/sdb'], 'guessed' => false],
            $this->resolve(['type' => 'dir', 'path' => '/mnt/pve/data/images'], ['mounts' => ['/mnt/pve/data' => '/dev/sdb1']]),
        );
        $this->assertSame(
            ['backing' => 'lvm:pve', 'devpaths' => ['/dev/nvme0n1'], 'guessed' => true],
            $this->resolve(['type' => 'dir', 'path' => '/var/lib/vz'], ['vgs' => ['pve' => ['/dev/nvme0n1p3']]]),
        );
        $this->assertSame(
            ['backing' => 'zfs:rpool', 'devpaths' => ['/dev/sda'], 'guessed' => true],
            $this->resolve(['type' => 'dir', 'path' => '/var/lib/vz'], ['zfs' => ['rpool' => ['/dev/sda3']]]),
        );
    }

    public function test_network_and_unknown_storages_have_no_disk(): void
    {
        $this->assertSame(['backing' => 'network', 'devpaths' => [], 'guessed' => false], $this->resolve(['type' => 'nfs', 'path' => '/mnt/pve/nfs'], []));
        $this->assertSame(['backing' => null, 'devpaths' => [], 'guessed' => false], $this->resolve(['type' => 'dir', 'path' => '/srv'], []));
        // RAID and encryption layers match no disk.
        $this->assertSame([], StorageDisks::match(['/dev/md0', '/dev/mapper/crypt'], self::DISKS));
    }
}
