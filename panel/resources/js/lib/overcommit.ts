import type { Node } from '@/types/admin';

/**
 * What a node or a whole cluster has, and what its servers booked, for the
 * over-commit preview; null where the size is not known yet.
 */
export type OvercommitCapacity = {
    cpu_cores: number | null;
    memory_mib: number | null;
    disk_mib: number | null;
    booked_cpu_cores: number | null;
    booked_memory_mib: number | null;
    booked_disk_mib: number | null;
};

export type OvercommitRow = {
    key: 'cpu' | 'memory' | 'disk';
    hardware: number | null;
    sellable: number | null;
    booked: number | null;
    free: number | null;
};

/** Ratios as stored (1 = 100 %) to the percentages of the form, and back. */
export const toPercent = (ratio: number): number => Math.round(ratio * 100);
export const toRatio = (percent: number): number =>
    Math.round(Number(percent)) / 100;

export function overcommitRows(
    capacity: OvercommitCapacity,
    percent: { cpu: number; memory: number; disk: number },
): OvercommitRow[] {
    const row = (
        key: OvercommitRow['key'],
        hardware: number | null,
        booked: number | null,
        pct: number,
    ): OvercommitRow => {
        const sellable =
            hardware === null || !Number.isFinite(Number(pct))
                ? null
                : (hardware * Number(pct)) / 100;

        return {
            key,
            hardware,
            sellable,
            booked,
            free:
                sellable === null || booked === null ? null : sellable - booked,
        };
    };

    return [
        row('cpu', capacity.cpu_cores, capacity.booked_cpu_cores, percent.cpu),
        row(
            'memory',
            capacity.memory_mib,
            capacity.booked_memory_mib,
            percent.memory,
        ),
        row('disk', capacity.disk_mib, capacity.booked_disk_mib, percent.disk),
    ];
}

const sum = (values: (number | null)[]): number | null =>
    values.some((value) => value === null)
        ? null
        : values.reduce<number>((total, value) => total + (value ?? 0), 0);

/**
 * The storages servers' disks go on: those marked for servers, else every one
 * that takes VM disks. A shared storage counts once, on the cluster level.
 */
const serverStorages = (node: Node) => {
    const marked = node.storages.filter(
        (storage) => storage.supports_vm_disks && storage.use_for_servers,
    );

    return marked.length > 0
        ? marked
        : node.storages.filter((storage) => storage.supports_vm_disks);
};

export function nodeCapacity(node: Node): OvercommitCapacity {
    const storages = serverStorages(node);

    return {
        cpu_cores: node.cpu_cores,
        memory_mib:
            node.memory_bytes === null
                ? null
                : Math.floor(node.memory_bytes / 1024 ** 2),
        disk_mib:
            storages.length === 0
                ? null
                : sum(
                      storages.map((storage) =>
                          storage.total_bytes === null
                              ? null
                              : Math.floor(storage.total_bytes / 1024 ** 2),
                      ),
                  ),
        booked_cpu_cores: node.booked.cpu_cores,
        booked_memory_mib: node.booked.memory_mib,
        booked_disk_mib:
            storages.length === 0
                ? null
                : sum(storages.map((storage) => storage.booked_mib)),
    };
}

export function clusterCapacity(nodes: Node[]): OvercommitCapacity {
    const capacities = nodes.map(nodeCapacity);
    // A shared storage appears on every node that has it: count it once.
    const seen = new Set<string>();
    const disks: { total: number | null; booked: number | null }[] = [];

    for (const node of nodes) {
        for (const storage of serverStorages(node)) {
            const key = storage.is_shared
                ? `shared:${storage.name}`
                : `${node.uuid}:${storage.name}`;

            if (!seen.has(key)) {
                seen.add(key);
                disks.push({
                    total:
                        storage.total_bytes === null
                            ? null
                            : Math.floor(storage.total_bytes / 1024 ** 2),
                    booked: storage.booked_mib,
                });
            }
        }
    }

    return {
        cpu_cores: sum(capacities.map((capacity) => capacity.cpu_cores)),
        memory_mib: sum(capacities.map((capacity) => capacity.memory_mib)),
        disk_mib:
            disks.length === 0 ? null : sum(disks.map((disk) => disk.total)),
        booked_cpu_cores: sum(
            capacities.map((capacity) => capacity.booked_cpu_cores),
        ),
        booked_memory_mib: sum(
            capacities.map((capacity) => capacity.booked_memory_mib),
        ),
        booked_disk_mib:
            disks.length === 0 ? null : sum(disks.map((disk) => disk.booked)),
    };
}
