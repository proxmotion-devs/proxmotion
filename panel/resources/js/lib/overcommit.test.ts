import { describe, expect, it } from 'vite-plus/test';
import {
    clusterCapacity,
    overcommitRows,
    toPercent,
    toRatio,
} from '@/lib/overcommit';
import type { Node, Storage } from '@/types/admin';

const storage = (overrides: Partial<Storage>): Storage =>
    ({
        id: 1,
        name: 'local-lvm',
        is_shared: false,
        supports_vm_disks: true,
        use_for_servers: true,
        total_bytes: 100 * 1024 ** 3,
        booked_mib: 10 * 1024,
        ...overrides,
    }) as Storage;

const node = (uuid: string, storages: Storage[]): Node =>
    ({
        uuid,
        cpu_cores: 8,
        memory_bytes: 16 * 1024 ** 3,
        booked: { cpu_cores: 6, memory_mib: 4096 },
        storages,
    }) as Node;

describe('over-commit', () => {
    it('converts ratios and per cent', () => {
        expect(toPercent(4)).toBe(400);
        expect(toPercent(0.9)).toBe(90);
        expect(toRatio(150)).toBe(1.5);
    });

    it('shows what can still be sold, also when more is booked', () => {
        const [cpu, memory] = overcommitRows(
            {
                cpu_cores: 8,
                memory_mib: 16384,
                disk_mib: null,
                booked_cpu_cores: 20,
                booked_memory_mib: 4096,
                booked_disk_mib: null,
            },
            { cpu: 200, memory: 100, disk: 100 },
        );

        expect(cpu).toMatchObject({ sellable: 16, booked: 20, free: -4 });
        expect(memory).toMatchObject({ sellable: 16384, free: 12288 });
    });

    it('counts a shared storage once for the cluster', () => {
        const shared = storage({ id: 2, name: 'ceph', is_shared: true });
        const capacity = clusterCapacity([
            node('a', [storage({}), shared]),
            node('b', [storage({ id: 3 }), { ...shared, id: 4 }]),
        ]);

        expect(capacity.cpu_cores).toBe(16);
        expect(capacity.booked_cpu_cores).toBe(12);
        // Two local storages and the shared one: 300 GiB, 30 GiB booked.
        expect(capacity.disk_mib).toBe(300 * 1024);
        expect(capacity.booked_disk_mib).toBe(30 * 1024);
    });
});
