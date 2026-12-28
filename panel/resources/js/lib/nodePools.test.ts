import { describe, expect, it } from 'vite-plus/test';
import { poolCommand } from './nodePools';
import type { NodePoolKind } from '@/types/admin';

describe('poolCommand', () => {
    it('adds a file system only for a directory', () => {
        for (const fs of ['ext4', 'xfs']) {
            const command = poolCommand(
                'n-1',
                '/dev/sdb',
                'directory',
                'a.B_1-',
                fs,
            );
            expect(command).toBe(
                `pvesh create /nodes/n-1/disks/directory --device /dev/sdb --name a.B_1- --filesystem ${fs} --add_storage 1`,
            );
        }
        for (const kind of ['lvm', 'lvmthin'] as const) {
            const command = poolCommand(
                'pve1',
                '/dev/nvme0n1',
                kind,
                'vg',
                'ext4',
            );
            expect(command).toBe(
                `pvesh create /nodes/pve1/disks/${kind} --device /dev/nvme0n1 --name vg --add_storage 1`,
            );
        }
    });

    it('accepts 2 to 100 characters starting with an ASCII letter', () => {
        const build = (name: string) =>
            poolCommand('n1', '/dev/vdb', 'lvm', name, 'xfs');
        expect(build('a1')).not.toBeNull();
        expect(build('A'.repeat(100))).not.toBeNull();
        for (const name of ['', 'a', '0a', '-a', '.a', 'ağ', 'a'.repeat(101)])
            expect(build(name)).toBeNull();
    });

    it('checks every word, including those reported by Proxmox', () => {
        const values: [string, string, NodePoolKind, string, string] = [
            'n1',
            '/dev/sdb',
            'directory',
            'data',
            'ext4',
        ];
        for (const suffix of [';id', ' $(id)', '\n', '`id`', '&&id', '|id']) {
            for (let i = 0; i < values.length; i++) {
                const attempt = [...values] as typeof values;
                attempt[i] = values[i] + suffix;
                expect(poolCommand(...attempt)).toBeNull();
            }
        }
        for (const path of ['/dev/sda1', '/dev/../sda', '/tmp/sda', 'sda'])
            expect(poolCommand('n1', path, 'lvm', 'a1', 'ext4')).toBeNull();
        expect(poolCommand('n1', '/dev/sda', 'lvm', 'a1', 'zfs')).toBeNull();
    });
});
