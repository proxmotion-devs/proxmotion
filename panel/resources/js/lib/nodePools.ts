import type { NodePoolKind } from '@/types/admin';

const minimumDisks: Record<string, number> = {
    single: 1,
    mirror: 2,
    raid10: 4,
    raidz: 3,
    raidz2: 4,
    raidz3: 5,
};
export const raidLevels = Object.keys(minimumDisks);
export const compressions = ['on', 'off', 'gzip', 'lz4', 'lzjb', 'zle', 'zstd'];

type ZfsOptions = {
    raidlevel: string;
    ashift: number;
    compression: string;
};

function wholeDisk(path: string): boolean {
    return (
        typeof path === 'string' &&
        /^\/dev\/(?:(?:sd|vd|xvd|hd)[a-z]+|nvme\d+n\d+|mmcblk\d+)$/.test(path)
    );
}

/** Only whole disks and literal shell words. The browser never runs this. */
export function poolCommand(
    node: string,
    device: string | string[],
    kind: NodePoolKind,
    name: string,
    filesystem: string,
    zfs?: ZfsOptions,
): string | null {
    if (
        typeof node !== 'string' ||
        !/^[a-zA-Z0-9][a-zA-Z0-9.-]{0,62}$/.test(node) ||
        typeof name !== 'string' ||
        !/^[a-zA-Z][a-zA-Z0-9_.-]{1,99}$/.test(name)
    ) {
        return null;
    }

    if (kind === 'zfs') {
        if (!zfs || !Array.isArray(device)) return null;
        const { raidlevel, ashift, compression } = zfs;
        const count = device.length;
        if (
            /^(?:mirror|raidz|draid|spare|log$)/i.test(name) ||
            !raidLevels.includes(raidlevel) ||
            count < minimumDisks[raidlevel] ||
            (raidlevel === 'single' && count !== 1) ||
            (raidlevel === 'raid10' && count % 2 !== 0) ||
            !Number.isInteger(ashift) ||
            ashift < 9 ||
            ashift > 16 ||
            !compressions.includes(compression) ||
            new Set(device).size !== count ||
            !device.every(wholeDisk)
        ) {
            return null;
        }

        return `pvesh create /nodes/${node}/disks/zfs --name ${name} --raidlevel ${raidlevel} --devices ${device.join(',')} --ashift ${ashift} --compression ${compression} --add_storage 1`;
    }

    if (
        typeof device !== 'string' ||
        !wholeDisk(device) ||
        !['directory', 'lvm', 'lvmthin'].includes(kind) ||
        !['ext4', 'xfs'].includes(filesystem)
    ) {
        return null;
    }

    const fs = kind === 'directory' ? ` --filesystem ${filesystem}` : '';
    return `pvesh create /nodes/${node}/disks/${kind} --device ${device} --name ${name}${fs} --add_storage 1`;
}
