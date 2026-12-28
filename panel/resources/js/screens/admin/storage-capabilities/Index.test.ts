import { expect, it } from 'vite-plus/test';
import { useStorageCapabilities, type StorageCapability } from './Index';

const storage = (
    type: string,
    capabilities: Partial<StorageCapability['capabilities']>,
) =>
    ({
        type,
        name: type,
        nodes: ['pve1'],
        cluster: { uuid: 'dc1', name: 'dc1' },
        capabilities: { disks: true, linked_clones: 'no', ...capabilities },
    }) as unknown as StorageCapability;

it('says in short lines what a storage can do', () => {
    const { rows } = useStorageCapabilities({
        storages: [
            storage('lvm', { snapshots: 'no' }),
            storage('lvm', {
                snapshots: 'qcow2',
                rollback: 'newest',
                grows_with_snapshots: true,
            }),
            storage('pbs', { disks: false, backups: true }),
        ],
    });

    expect(rows.value[0].snapshots[0]).toBe('No snapshots');
    expect(rows.value[0].snapshots).toHaveLength(2);
    expect(rows.value[1].snapshots).toEqual([
        'Snapshots of qcow2 disks',
        'Only the newest can be rolled back to',
        'Disks can grow while there are any',
        'Every snapshot takes as much room as the whole disk',
    ]);
    expect(rows.value[2]).toMatchObject({
        disks: [],
        snapshots: [],
        holds: ['Backups'],
    });
});

it('says that it does not know a storage plugin', () => {
    const { rows } = useStorageCapabilities({
        storages: [storage('vendorsan', { plugin: true, snapshots: 'no' })],
    });

    expect(rows.value[0].disks).toHaveLength(1);
    expect(rows.value[0].disks[0]).toContain('storage plugin');
    expect(rows.value[0].snapshots).toEqual(['No snapshots']);
});
