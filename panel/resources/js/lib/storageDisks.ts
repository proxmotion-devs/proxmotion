import { trans } from 'laravel-vue-i18n';
import type { NodeStorage } from '@/types/dashboard';

/**
 * Where a storage lives, as App\Domain\Infrastructure\StorageDisks worked it
 * out: "LVM pve", "ZFS tank", the mounted device, or network storage.
 */
export function backingLabel(storage: NodeStorage): string | null {
    const backing = storage.disk_backing ?? null;

    return backing === null ? null : backingName(backing);
}

/** "lvm:pve" as "LVM pve", "zfs:tank" as "ZFS tank", a mount as its device. */
export function backingName(backing: string): string {
    if (backing === 'network') {
        return trans('Network storage');
    }

    const [kind, name] = [
        backing.slice(0, backing.indexOf(':')),
        backing.slice(backing.indexOf(':') + 1),
    ];

    return kind === 'lvm'
        ? `LVM ${name}`
        : kind === 'zfs'
          ? `ZFS ${name}`
          : name;
}

/** The storages on one physical disk. */
export function storagesOn(
    devpath: string,
    storages: NodeStorage[],
): NodeStorage[] {
    return storages.filter((storage) =>
        (storage.disk_devpaths ?? []).includes(devpath),
    );
}

/** How many of the panel's servers a storage holds, from either list. */
export function serverCount(storage: NodeStorage): number {
    return storage.servers?.length ?? storage.server_count ?? 0;
}
