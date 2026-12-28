import { router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { percentage } from '@/lib/format';
import { compressions, poolCommand, raidLevels } from '@/lib/nodePools';
import { destroy, index } from '@/routes/admin/node-pools';
import type {
    NodeDisk,
    NodePool,
    NodePoolKind,
    Option,
    Paginated,
} from '@/types/admin';

export type PoolState = 'all' | 'attention' | 'missing' | 'unused';
type PoolNode = { uuid: string; name: string; cluster: string };
export type ListedPool = NodePool & { node: PoolNode };
export type PoolCommandProps = {
    nodes: (PoolNode & {
        disks: Pick<
            NodeDisk,
            'id' | 'devpath' | 'model' | 'serial' | 'size_bytes'
        >[];
    })[];
    node: { uuid: string; name: string } | null;
};
export type Props = {
    pools: Paginated<ListedPool>;
    counts: Record<PoolState, number>;
    filters: {
        state: PoolState;
        kind: NodePoolKind | null;
        cluster: string | null;
        node: string | null;
        search: string | null;
    };
    clusters: Option[];
    node: PoolCommandProps['node'];
    nodes: PoolCommandProps['nodes'];
};

const stateLabels: Record<PoolState, string> = {
    all: 'All',
    attention: 'Needs attention',
    missing: 'Missing',
    unused: 'Not used',
};
const kinds: Record<NodePoolKind, string> = {
    directory: 'Directory',
    lvm: 'LVM volume group',
    lvmthin: 'LVM thin pool',
    zfs: 'ZFS pool',
};

/** Resolve both choices from the same inventory. Never carry a path across nodes. */
export function usePoolCommand(props: Readonly<PoolCommandProps>) {
    const choice = reactive({
        node: props.node?.uuid ?? '',
        disk: null as number | null,
        disks: [] as number[],
        raidlevel: 'single',
        ashift: 12,
        compression: 'on',
        kind: 'directory' as NodePoolKind,
        filesystem: 'ext4',
        name: '',
    });
    watch(
        () => [choice.node, choice.kind],
        () => {
            choice.disk = null;
            choice.disks = [];
        },
        { flush: 'sync' },
    );
    const selected = computed(() =>
        props.nodes.find((node) => node.uuid === choice.node),
    );
    const disk = computed(() =>
        selected.value?.disks.find((item) => item.id === choice.disk),
    );
    const disks = computed(() => {
        if (choice.kind !== 'zfs') return disk.value ? [disk.value] : [];
        const available = new Map(
            selected.value?.disks.map((d) => [d.id, d] as const),
        );
        return choice.disks.flatMap((id) => available.get(id) ?? []);
    });
    const differentSizes = computed(
        () =>
            new Set(
                disks.value.map((d) => d.size_bytes).filter((n) => n !== null),
            ).size > 1,
    );
    const command = computed(() => {
        const zfs = choice.kind === 'zfs';
        if (zfs && disks.value.length !== choice.disks.length) return null;

        return poolCommand(
            selected.value?.name ?? '',
            zfs
                ? disks.value.map((d) => d.devpath)
                : (disk.value?.devpath ?? ''),
            choice.kind,
            choice.name,
            choice.filesystem,
            choice,
        );
    });

    return {
        choice,
        selected,
        disk,
        disks,
        differentSizes,
        command,
        kinds,
        raidLevels,
        compressions,
    };
}

/** Storage pools of the nodes in scope (docs/adr/0102). */
export function useNodePools(props: Readonly<Props>) {
    // Select values are text; an empty one is no filter.
    const form = reactive({
        state: props.filters.state as string,
        kind: props.filters.kind ?? '',
        cluster: props.filters.cluster ?? '',
        node: props.filters.node ?? '',
        search: props.filters.search ?? '',
    });
    const apply = () =>
        router.visit(
            index({
                query: Object.fromEntries(
                    Object.entries(form)
                        .map(([key, value]) => [key, value.trim()])
                        .filter(
                            ([key, value]) =>
                                value !== '' &&
                                !(key === 'state' && value === 'all'),
                        ),
                ),
            }),
            { preserveScroll: true, preserveState: true },
        );

    const rows = computed(() =>
        props.pools.data.map((pool) => ({
            ...pool,
            label: pool.volume_group
                ? pool.volume_group + '/' + pool.name
                : pool.name,
            percent: percentage(pool.used_bytes, pool.size_bytes),
            storageLabels: pool.storages?.map((name) => {
                const dataset = pool.details.datasets?.[name];
                return typeof dataset === 'string'
                    ? `${name} (${dataset})`
                    : name;
            }),
            activation: !pool.details.state
                ? 'Not reported'
                : pool.details.state === 'a'
                  ? 'Active'
                  : 'Inactive',
        })),
    );

    return {
        rows,
        kinds,
        forget: (pool: ListedPool, finish: () => void) => {
            if (pool.is_present) {
                finish();
                return;
            }
            router.visit(destroy(pool.id), {
                preserveScroll: true,
                onFinish: finish,
            });
        },
        form,
        apply,
        stateLabels,
        show: (state: PoolState) => {
            form.state = state;
            apply();
        },
        clearNode: () => {
            form.node = '';
            apply();
        },
    };
}
