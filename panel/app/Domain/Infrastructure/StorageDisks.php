<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Proxmox\Data\StorageConfig;

/**
 * Which physical disks of a node a storage lives on. Proxmox does not say so
 * itself; it is worked out from its storage configuration and the node's
 * layout: the physical volumes of each LVM volume group, the devices of each
 * ZFS pool and the directories Proxmox mounted. A directory storage on no
 * such mount (`local`) is on the root file system, which a default install
 * puts into the volume group `pve` or the ZFS pool `rpool`: that is a guess,
 * and so is a ZFS pool made of files.
 */
final class StorageDisks
{
    /** Storages whose data is on another machine. */
    private const array NETWORK = ['nfs', 'cifs', 'pbs', 'rbd', 'cephfs', 'iscsi', 'iscsidirect', 'glusterfs', 'esxi'];

    /**
     * @param  array{vgs: array<string, list<string>>, zfs: array<string, list<string>>, mounts: array<string, string>}  $layout
     *                                                                                                                            the node's volume groups with their physical volumes, ZFS pools with their devices,
     *                                                                                                                            and directories Proxmox mounted with their device
     * @param  list<array{devpath: string, serial: string|null}>  $disks  the node's physical disks
     * @return array{backing: string|null, devpaths: list<string>, guessed: bool}
     *                                                                            backing: `lvm:<vg>`, `zfs:<pool>`, `mount:<device>`, `network`, or null when unknown
     */
    public static function resolve(StorageConfig $config, array $layout, array $disks): array
    {
        if (in_array($config->type, self::NETWORK, true)) {
            return ['backing' => 'network', 'devpaths' => [], 'guessed' => false];
        }

        if (in_array($config->type, ['lvm', 'lvmthin'], true) && $config->volumeGroup !== null) {
            return self::volumeGroup($config->volumeGroup, $layout, $disks, false);
        }

        if ($config->type === 'zfspool' && $config->zpool() !== null) {
            return self::zfsPool((string) $config->zpool(), $layout, $disks, false);
        }

        if ($config->path !== null) {
            return self::path($config->path, $layout, $disks);
        }

        return ['backing' => null, 'devpaths' => [], 'guessed' => false];
    }

    /**
     * @param  array{vgs: array<string, list<string>>, zfs: array<string, list<string>>, mounts: array<string, string>}  $layout
     * @param  list<array{devpath: string, serial: string|null}>  $disks
     * @return array{backing: string|null, devpaths: list<string>, guessed: bool}
     */
    private static function volumeGroup(string $vg, array $layout, array $disks, bool $guessed): array
    {
        return [
            'backing' => "lvm:{$vg}",
            'devpaths' => self::match($layout['vgs'][$vg] ?? [], $disks),
            'guessed' => $guessed,
        ];
    }

    /**
     * @param  array{vgs: array<string, list<string>>, zfs: array<string, list<string>>, mounts: array<string, string>}  $layout
     * @param  list<array{devpath: string, serial: string|null}>  $disks
     * @param  list<string>  $visited  pools already being resolved (a pool of files on the root pool itself)
     * @return array{backing: string|null, devpaths: list<string>, guessed: bool}
     */
    private static function zfsPool(string $pool, array $layout, array $disks, bool $guessed, array $visited = []): array
    {
        if (in_array($pool, $visited, true)) {
            return ['backing' => "zfs:{$pool}", 'devpaths' => [], 'guessed' => true];
        }
        $visited[] = $pool;
        $devices = [];
        $files = false;

        foreach ($layout['zfs'][$pool] ?? [] as $device) {
            // A pool made of files lives on the file system they are in.
            if (str_starts_with($device, '/') && ! str_starts_with($device, '/dev/')) {
                $files = true;
                $devices = [...$devices, ...self::path($device, $layout, $disks, $visited)['devpaths']];

                continue;
            }
            $devices = [...$devices, ...self::match([$device], $disks)];
        }

        return [
            'backing' => "zfs:{$pool}",
            'devpaths' => array_values(array_unique($devices)),
            'guessed' => $guessed || $files,
        ];
    }

    /**
     * The longest mount the storage path is under.
     *
     * @param  list<string>  $directories
     */
    public static function mount(string $path, array $directories): ?string
    {
        $mount = null;
        foreach ($directories as $directory) {
            $directory = rtrim($directory, '/');
            if (($path === $directory || str_starts_with($path, "{$directory}/")) && ($mount === null || strlen($directory) > strlen($mount))) {
                $mount = $directory;
            }
        }

        return $mount;
    }

    /**
     * @param  array{vgs: array<string, list<string>>, zfs: array<string, list<string>>, mounts: array<string, string>}  $layout
     * @param  list<array{devpath: string, serial: string|null}>  $disks
     * @param  list<string>  $visited
     * @return array{backing: string|null, devpaths: list<string>, guessed: bool}
     */
    private static function path(string $path, array $layout, array $disks, array $visited = []): array
    {
        $mount = self::mount($path, array_keys($layout['mounts']));
        if ($mount !== null) {
            $device = $layout['mounts'][$mount] ?? $layout['mounts']["{$mount}/"];

            return ['backing' => "mount:{$device}", 'devpaths' => self::match([$device], $disks), 'guessed' => false];
        }

        // The root file system of a default install.
        if (isset($layout['vgs']['pve'])) {
            return self::volumeGroup('pve', $layout, $disks, true);
        }

        if (isset($layout['zfs']['rpool'])) {
            return self::zfsPool('rpool', $layout, $disks, true, $visited);
        }

        return ['backing' => null, 'devpaths' => [], 'guessed' => false];
    }

    /**
     * The physical disks the devices are, or are partitions of: by name
     * (/dev/sda3, nvme0n1p3) or by the serial number in a /dev/disk/by-id
     * name. Devices of RAID or encryption layers match nothing.
     *
     * @param  list<string>  $devices
     * @param  list<array{devpath: string, serial: string|null}>  $disks
     * @return list<string>
     */
    public static function match(array $devices, array $disks): array
    {
        $found = [];

        foreach ($devices as $device) {
            $name = basename($device);

            foreach ($disks as $disk) {
                $base = basename($disk['devpath']);
                $serial = $disk['serial'];
                $byName = $name === $base || preg_match('/^'.preg_quote($base, '/').'p?\d+$/', $name) === 1;
                $bySerial = $serial !== null && $serial !== '' && strtolower($serial) !== 'unknown' && str_contains($name, $serial);

                if ($byName || $bySerial) {
                    $found[] = $disk['devpath'];
                }
            }
        }

        return array_values(array_unique($found));
    }
}
