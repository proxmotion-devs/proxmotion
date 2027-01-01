import { router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useLiveReload } from '@/composables/useLiveReload';
import { activeAlerts } from '@/lib/alerts';
import { percentage } from '@/lib/format';
import { dashboard } from '@/routes/admin';

import { index as servers } from '@/routes/admin/servers';
import type {
    NodeDisk,
    NodeStatus,
    SetupProgress,
    StorageHealth,
} from '@/types/admin';
import type {
    AlertItem,
    DashboardRange,
    DashboardThresholds,
    HistoryPoint,
    IpAddressUse,
    LiveOverview,
    GuestTraffic,
    RecentTask,
    ServerCounts,
    TasksQuery,
    StorageOverview as StorageSpace,
    TopItem,
} from '@/types/dashboard';
import type { DeviceSummary } from './devices/Index';

export type Props = {
    /** The node shown, or null for all (docs/adr/0059 §4). */
    moduleWidgets?: { name: string; href: string; text: string }[];
    scope: string | null;
    range: DashboardRange;
    nodeOptions: {
        uuid: string;
        name: string;
        cluster: string;
        status: NodeStatus;
    }[];
    /** How often the live props are reloaded. */
    refreshSeconds: number;
    live: LiveOverview;
    history: HistoryPoint[];
    recentTasks: RecentTask[];
    tasksQuery: TasksQuery;
    guestTraffic: GuestTraffic[];
    /** The panel's servers on the nodes shown. */
    scopedServers: ServerCounts;
    top: { packages: TopItem[]; os_templates: TopItem[] };
    ipAddresses: IpAddressUse;
    /** The node's disks when one node is shown. */
    disks: NodeDisk[];
    devices?: {
        counts: Record<StorageHealth, number>;
        /** With the names of network storages on it that nodes lost. */
        attention: (DeviceSummary & { lost_storages: string[] })[];
    } | null;
    storage: StorageSpace;
    storageThresholds: { warning: number; critical: number };
    thresholds: DashboardThresholds;
    /** The setup order's steps (App\Domain\Installation\SetupProgress). */
    setup: SetupProgress;
    stats: { locations: number; clusters: number };
};

export function useDashboard(props: Readonly<Props>) {
    // The bell's alerts this administrator has not ignored, as the banner above the figures.
    const page = usePage();
    const alerts = computed(() =>
        activeAlerts(page.props.alerts as AlertItem[] | undefined),
    );

    const setupTotal = computed(() => Object.keys(props.setup).length);
    const setupDone = computed(
        () => Object.values(props.setup).filter(Boolean).length,
    );

    /** Whether the recent tasks are shown, remembered per browser. */
    const TASKS_KEY = 'proxmotion.dashboard.tasks-open';
    const tasksOpen = ref(
        typeof localStorage === 'undefined' ||
            localStorage.getItem(TASKS_KEY) !== '0',
    );
    const toggleTasks = () => {
        tasksOpen.value = !tasksOpen.value;
        localStorage.setItem(TASKS_KEY, tasksOpen.value ? '1' : '0');
    };

    /** The props read again while the page is open (docs/adr/0059 §4). */
    const LIVE_PROPS = [
        'alerts',
        'moduleWidgets',
        'live',
        'history',
        'recentTasks',
        'guestTraffic',
        'scopedServers',
        'disks',
        'devices',
        'storage',
        'ipAddresses',
    ];

    const { reloading, reload } = useLiveReload(
        () => props.refreshSeconds,
        () => LIVE_PROPS,
    );

    /** Another node or range: only the props that depend on them are read. */
    const show = (scope: string | null, range: DashboardRange) =>
        router.visit(
            dashboard({
                query: {
                    ...(scope ? { scope } : {}),
                    ...(range !== 'hour' ? { range } : {}),
                },
            }),
            {
                // The tasks' filters start again too, and their chips say so.
                only: ['scope', 'range', 'top', 'tasksQuery', ...LIVE_PROPS],
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );

    const scopedNode = computed(() =>
        props.scope === null
            ? null
            : (props.live.nodes.find((node) => node.uuid === props.scope) ??
              null),
    );

    /** Counts linking to the server list, filtered where one status fits. */
    const serverStats = computed(() => [
        {
            label: 'Active',
            value: props.scopedServers.active,
            href: servers({ query: { status: 'active' } }),
        },
        {
            label: 'Suspended',
            value: props.scopedServers.suspended,
            href: servers({ query: { status: 'suspended' } }),
        },
        {
            label: 'In progress',
            value: props.scopedServers.busy,
            href: servers(),
        },
        {
            label: 'Error',
            value: props.scopedServers.error,
            href: servers({ query: { status: 'error' } }),
            danger: props.scopedServers.error > 0,
        },
        // Servers being terminated are not counted as live; shown only while any are.
        ...(props.scopedServers.terminating > 0
            ? [
                  {
                      label: 'Being deleted',
                      value: props.scopedServers.terminating,
                      href: servers({ query: { status: 'terminating' } }),
                  },
              ]
            : []),
    ]);

    const guests = computed(() => {
        const running = props.live.totals.vms_running;
        const stopped = props.live.totals.vms_stopped;

        return {
            running,
            stopped,
            total: running === null ? null : running + (stopped ?? 0),
        };
    });

    const memoryPercent = computed(() =>
        percentage(
            props.live.totals.memory_used,
            props.live.totals.memory_total,
        ),
    );

    return {
        alerts,
        setupTotal,
        setupDone,
        tasksOpen,
        toggleTasks,
        reloading,
        reload,
        show,
        scopedNode,
        serverStats,
        guests,
        memoryPercent,
    };
}
