import { router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { percentage } from '@/lib/format';
import { destroy, index } from '@/routes/admin/network-storages';
import type { DeviceSummary } from '../devices/Index';
import type {
    HealthProblem,
    Option,
    Paginated,
    StorageHealth,
} from '@/types/admin';

type State = 'all' | 'attention' | 'disabled' | 'missing';
type Protocol = 'nfs' | 'cifs';
type Place = { uuid: string; name: string };

const nodeLabels = {
    reachable: 'Reachable',
    unreachable: 'Not reachable since :time',
    offline: 'Node offline',
    restricted: 'Not allowed on this node',
    unknown: 'Not reported',
    disabled: 'Disabled',
};

export type NetworkStorage = {
    id: number;
    name: string;
    cluster: Place;
    type: Protocol;
    version: string | null;
    server: string | null;
    target: string | null;
    content: string[];
    aliases: string[];
    /** Devices of extensions it lies on; empty without the permission. */
    devices: DeviceSummary[];
    disabled: boolean;
    is_present: boolean;
    missing_since: string | null;
    nodes: (Place & {
        state: keyof typeof nodeLabels;
        since: string | null;
    })[];
    total_bytes: number | null;
    used_bytes: number | null;
    servers: number;
    backups: number;
    server_uuid: string | null;
    backup_server_uuid: string | null;
    health: StorageHealth;
    health_problems: HealthProblem[];
};

export type Props = {
    storages: Paginated<NetworkStorage>;
    counts: Record<State, number>;
    summary: { unreachable: number; total_bytes: number; used_bytes: number };
    filters: {
        state: State;
        type: Protocol | null;
        cluster: string | null;
        search: string | null;
    };
    clusters: Option[];
};

const stateLabels: Record<State, string> = {
    all: 'All',
    attention: 'Needs attention',
    disabled: 'Disabled',
    missing: 'Missing',
};
const protocols = { nfs: 'NFS', cifs: 'SMB/CIFS' };

export function useNetworkStorages(props: Readonly<Props>) {
    const form = reactive({
        state: props.filters.state as string,
        type: props.filters.type ?? '',
        cluster: props.filters.cluster ?? '',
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
        props.storages.data.map((storage) => ({
            ...storage,
            percent: percentage(storage.used_bytes, storage.total_bytes),
            nodes: storage.nodes.map((node) => ({
                ...node,
                label: nodeLabels[node.state],
            })),
        })),
    );

    return {
        rows,
        protocols,
        forget: (storage: NetworkStorage, finish: () => void) => {
            if (storage.is_present) {
                finish();
                return;
            }
            router.visit(destroy(storage.id), {
                preserveScroll: true,
                onFinish: finish,
            });
        },
        form,
        apply,
        stateLabels,
        show: (state: State) => {
            form.state = state;
            apply();
        },
    };
}
