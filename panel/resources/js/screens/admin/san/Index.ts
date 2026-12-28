import { router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { destroy, index } from '@/routes/admin/san';
import type {
    HealthProblem,
    Option,
    Paginated,
    StorageHealth,
} from '@/types/admin';

type State = 'all' | 'attention' | 'unused' | 'missing';
type SessionState =
    | 'logged-in'
    | 'recovering'
    | 'failed'
    | 'not-connected'
    | 'unknown';

export type SanPath = {
    device?: string;
    address?: string;
    'host-wwpn'?: string;
    'target-wwpn'?: string;
    state?: string;
    'checker-state'?: string;
    'ana-state'?: string;
};

export type SanLunNode = {
    id: number;
    uuid: string;
    name: string;
    state: 'read' | 'stale' | 'offline' | 'missing';
    devpath: string | null;
    active: number | null;
    wanted: number | null;
    paths: SanPath[];
    missing_since: string | null;
    forgettable: boolean;
};

export type SanLun = {
    id: number;
    wwid: string;
    alias: string | null;
    transport: string | null;
    vendor: string | null;
    model: string | null;
    serial: string | null;
    size_bytes: number | null;
    usage: string | null;
    in_use: boolean;
    detail: string | null;
    volume_group: string | null;
    target: string | null;
    unit: number | null;
    multipath: string | null;
    cluster: { uuid: string; name: string };
    storages: string[];
    nodes: SanLunNode[];
    single_path: boolean;
    health: StorageHealth;
    health_problems: HealthProblem[];
};

export type Props = {
    luns: Paginated<SanLun>;
    counts: Record<State, number>;
    summary: { single_path: number; size_bytes: number };
    sessions: {
        key: string;
        cluster: string;
        target: string;
        portal: string;
        storage: string | null;
        nodes: {
            uuid: string;
            name: string;
            state: SessionState;
            luns: number | null;
        }[];
    }[];
    supported: boolean;
    transports: string[];
    filters: {
        state: State;
        transport: string | null;
        cluster: string | null;
        search: string | null;
    };
    clusters: Option[];
};

const stateLabels: Record<State, string> = {
    all: 'All',
    attention: 'Needs attention',
    unused: 'Unused',
    missing: 'Missing',
};
const sessionLabels: Record<SessionState, string> = {
    'logged-in': 'Logged in',
    recovering: 'Reconnecting',
    failed: 'Connection lost',
    'not-connected': 'Not connected',
    unknown: 'Not reported',
};
const transportNames: Record<string, string> = {
    iscsi: 'iSCSI',
    fc: 'Fibre Channel',
    sas: 'SAS',
    nvme: 'NVMe-oF',
    'nvme-tcp': 'NVMe/TCP',
    'nvme-rdma': 'NVMe/RDMA',
    'nvme-fc': 'NVMe/FC',
};

/** What names a path and what Proxmox says about it. */
export const pathText = (path: SanPath): string =>
    [
        path.address ?? path['target-wwpn'],
        path.device,
        [path.state, path['checker-state'] ?? path['ana-state']]
            .filter(Boolean)
            .join('/'),
    ]
        .filter(Boolean)
        .join(' · ');

export function useSan(props: Readonly<Props>) {
    const form = reactive({
        state: props.filters.state as string,
        transport: props.filters.transport ?? '',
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

    return {
        rows: computed(() =>
            props.luns.data.map((lun) => ({
                ...lun,
                title: lun.alias ?? lun.wwid,
                hardware: [lun.vendor, lun.model].filter(Boolean).join(' '),
                nodes: lun.nodes.map((node) => ({
                    ...node,
                    // Fewer working paths than there should be.
                    short:
                        node.active !== null &&
                        node.wanted !== null &&
                        node.active < node.wanted,
                    paths: node.paths.map(pathText),
                })),
            })),
        ),
        transportName: (transport: string) =>
            transportNames[transport] ?? transport,
        sessionLabels,
        stateLabels,
        form,
        apply,
        show: (state: State) => {
            form.state = state;
            apply();
        },
        forget: (
            node: Pick<SanLunNode, 'id' | 'forgettable'>,
            finish: () => void,
        ) => {
            if (!node.forgettable) {
                finish();
                return;
            }
            router.visit(destroy(node.id), {
                preserveScroll: true,
                onFinish: finish,
            });
        },
    };
}
