import { router, setLayoutProps } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useLiveReload } from '@/composables/useLiveReload';
import { percentage } from '@/lib/format';
import {
    index as clusters,
    show as showCluster,
} from '@/routes/admin/clusters';
import { show as showNode } from '@/routes/admin/nodes';
import type { NodeDisk, NodeStatus } from '@/types/admin';
import type {
    DashboardRange,
    DashboardThresholds,
    HistoryPoint,
    LiveOverview,
    NodeStorage,
    RecentTask,
    ServerCounts,
} from '@/types/dashboard';
import type { EnergySummary } from '../energy/Index';
import type { HardwareDevice } from '../devices/Index';
import type { EvacuationServer, EvacuationTarget } from './Evacuation';

/** What Proxmox says about the node's own system (docs/adr/0098). */
export type NodeSystem = {
    manager: string | null;
    debian: string | null;
    kernel: string | null;
    kernels: string[];
    newer_kernel: string | null;
    architecture: string | null;
    boot_mode: 'efi' | 'legacy-bios' | null;
    secure_boot: boolean | null;
    cpu_model: string | null;
    sockets: number | null;
    cores: number | null;
    threads: number | null;
    booted_at: string | null;
    read_at: string | null;
    error: string | null;
    /** Updates waiting (docs/adr/0099); null until they were read. */
    pending_updates?: number | null;
};

export type Props = {
    /** Missing from a panel before 1.1.0. */
    system?: NodeSystem;
    hardware?: HardwareDevice[];
    energy?: EnergySummary | null;
    /** Staff notes (docs/adr/0091). */
    notes?: import('@/types/admin').InternalNote[];
    node: {
        uuid: string;
        name: string;
        status: NodeStatus;
        is_maintenance: boolean;
        address: string | null;
        disk_health_error: string | null;
        cpu_cores: number | null;
        memory_bytes: number | null;
        cluster: { uuid: string; name: string };
        location: { uuid: string; name: string };
    };
    range: DashboardRange;
    refreshSeconds: number;
    live: LiveOverview;
    history: HistoryPoint[];
    recentTasks: RecentTask[];
    servers: ServerCounts;
    disks: NodeDisk[];
    storages: NodeStorage[];
    thresholds: DashboardThresholds;
    storageThresholds: { warning: number; critical: number };
    evacuation: { servers: EvacuationServer[]; targets: EvacuationTarget[] };
};

export function useShow(props: Readonly<Props>) {
    setLayoutProps({
        breadcrumbs: [
            { title: 'Clusters', href: clusters() },
            {
                title: props.node.cluster.name,
                href: showCluster(props.node.cluster.uuid),
            },
            { title: props.node.name, href: showNode(props.node.uuid) },
        ],
    });

    const LIVE_PROPS = [
        'alerts',
        'live',
        'history',
        'recentTasks',
        'servers',
        'disks',
        'hardware',
        'energy',
    ];

    const { reloading, reload } = useLiveReload(
        () => props.refreshSeconds,
        () => LIVE_PROPS,
    );

    const showRange = (range: DashboardRange) =>
        router.visit(
            showNode(props.node.uuid, {
                query: range !== 'hour' ? { range } : {},
            }),
            {
                only: ['range', ...LIVE_PROPS],
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );

    const figures = computed(() => props.live.nodes[0] ?? null);

    const memoryPercent = computed(() =>
        figures.value === null
            ? null
            : percentage(figures.value.memory_used, figures.value.memory_total),
    );

    const show = (value: number | null, format: (value: number) => string) =>
        value === null ? '—' : format(value);
    return { reloading, reload, showRange, figures, memoryPercent, show };
}
