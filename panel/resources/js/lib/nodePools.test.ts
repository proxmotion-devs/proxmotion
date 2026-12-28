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

describe('ZFS commands', () => {
    const paths = ['a', 'b', 'c', 'd', 'e', 'f'].map((x) => `/dev/sd${x}`);
    const build = (
        raidlevel: string,
        disks: string[],
        name = 'tank',
        ashift = 12,
        compression = 'on',
    ) =>
        poolCommand('pve1', disks, 'zfs', name, 'ext4', {
            raidlevel,
            ashift,
            compression,
        });

    it('checks disk counts for every level', () => {
        const minimum = {
            single: 1,
            mirror: 2,
            raid10: 4,
            raidz: 3,
            raidz2: 4,
            raidz3: 5,
        };
        for (const [level, n] of Object.entries(minimum)) {
            expect(build(level, paths.slice(0, n - 1))).toBeNull();
            expect(build(level, paths.slice(0, n))).not.toBeNull();
        }
        expect(build('single', paths)).toBeNull();
        expect(build('raid10', paths.slice(0, 5))).toBeNull();
        expect(build('raid10', paths)).not.toBeNull();
        expect(build('mirror', paths.slice(0, 2))).toBe(
            'pvesh create /nodes/pve1/disks/zfs --name tank --raidlevel mirror --devices /dev/sda,/dev/sdb --ashift 12 --compression on --add_storage 1',
        );
    });

    it('rejects reserved names, repeated disks and unsafe words', () => {
        const disks = paths.slice(0, 2);
        for (const name of ['mirror0', 'raidz', 'draid1', 'Spare', 'log'])
            expect(build('mirror', disks, name)).toBeNull();
        expect(build('mirror', disks, 'logs')).not.toBeNull();
        for (const path of ['/dev/sda', '/dev/sdc3', '/dev/sdc;id', 'sdb'])
            expect(build('mirror', ['/dev/sda', path])).toBeNull();
        for (const level of ['raid1', 'mirror;id', 'constructor'])
            expect(build(level, disks)).toBeNull();
        expect(build('mirror', disks, 'data', 9, 'on;id')).toBeNull();
        for (const shift of [8, 9.5, 17, NaN])
            expect(build('mirror', disks, 'data', shift)).toBeNull();
    });

    it('allows both ashift bounds and the supported compression modes', () => {
        for (const c of ['on', 'off', 'gzip', 'lz4', 'lzjb', 'zle', 'zstd'])
            for (const n of [9, 16])
                expect(build('raidz3', paths, 'data', n, c)).toContain(
                    `--ashift ${n} --compression ${c}`,
                );
    });
});
