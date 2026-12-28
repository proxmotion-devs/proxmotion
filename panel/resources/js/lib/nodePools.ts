import type { NodePoolKind } from '@/types/admin';

/** Only whole disks and literal shell words. The browser never runs this. */
export function poolCommand(
    node: string,
    device: string,
    kind: NodePoolKind,
    name: string,
    filesystem: string,
): string | null {
    if (
        typeof node !== 'string' ||
        !/^[a-zA-Z0-9][a-zA-Z0-9.-]{0,62}$/.test(node) ||
        typeof device !== 'string' ||
        !/^\/dev\/(?:(?:sd|vd|xvd|hd)[a-z]+|nvme\d+n\d+|mmcblk\d+)$/.test(
            device,
        ) ||
        !['directory', 'lvm', 'lvmthin'].includes(kind) ||
        typeof name !== 'string' ||
        !/^[a-zA-Z][a-zA-Z0-9_.-]{1,99}$/.test(name) ||
        !['ext4', 'xfs'].includes(filesystem)
    ) {
        return null;
    }

    const fs = kind === 'directory' ? ` --filesystem ${filesystem}` : '';
    return `pvesh create /nodes/${node}/disks/${kind} --device ${device} --name ${name}${fs} --add_storage 1`;
}
