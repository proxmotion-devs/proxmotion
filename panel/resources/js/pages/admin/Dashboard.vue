<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ChevronRight,
    CircleCheck,
    CircleDashed,
    CircleX,
    Gauge,
    GitCompareArrows,
    HardDrive,
    RefreshCwOff,
    ServerCrash,
    ServerOff,
    X,
} from '@lucide/vue';
import type { Component } from 'vue';
import { computed } from 'vue';
import IpPoolBar from '@/components/admin/dashboard/IpPoolBar.vue';
import LiveIndicator from '@/components/admin/dashboard/LiveIndicator.vue';
import NodeHealthTable from '@/components/admin/dashboard/NodeHealthTable.vue';
import RecentTasks from '@/components/admin/dashboard/RecentTasks.vue';
import ResourceCharts from '@/components/admin/dashboard/ResourceCharts.vue';
import ScopeBar from '@/components/admin/dashboard/ScopeBar.vue';
import TopList from '@/components/admin/dashboard/TopList.vue';
import NodeDisksTable from '@/components/admin/NodeDisksTable.vue';
import SetupSteps from '@/components/admin/SetupSteps.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { useDateTime } from '@/composables/useDateTime';
import { useLiveReload } from '@/composables/useLiveReload';
import {
    formatBytes,
    formatPercent,
    formatUsageValue,
    percentage,
} from '@/lib/format';
import { TASK_TYPE_LABELS } from '@/lib/taskTypes';
import { dashboard } from '@/routes/admin';
import {
    dismiss as dismissAttention,
    restore as restoreAttention,
} from '@/routes/admin/dashboard/attention';
import { index as clusters } from '@/routes/admin/clusters';
import { index as drifts } from '@/routes/admin/drifts';
import { index as ipPools } from '@/routes/admin/ip-pools';
import { index as locations } from '@/routes/admin/locations';
import { index as osTemplates } from '@/routes/admin/os-templates';
import { index as packages } from '@/routes/admin/packages';
import { show as showReport } from '@/routes/admin/reports';
import { index as servers, show as showServer } from '@/routes/admin/servers';
import type {
    NodeDisk,
    SetupProgress,
    TaskType,
    UsageViolation,
} from '@/types/admin';
import type {
    DashboardRange,
    DashboardThresholds,
    HistoryPoint,
    IpAddressUse,
    LiveOverview,
    RecentTask,
    ServerCounts,
    TopItem,
} from '@/types/dashboard';
import type { RouteDefinition } from '@/wayfinder';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Admin', href: dashboard() }] },
});

const props = defineProps<{
    /** The node shown, or null for all (docs/adr/0059 §4). */
    scope: string | null;
    range: DashboardRange;
    nodeOptions: { uuid: string; name: string; cluster: string }[];
    /** How often the live props are reloaded. */
    refreshSeconds: number;
    live: LiveOverview;
    history: HistoryPoint[];
    recentTasks: RecentTask[];
    /** The panel's servers on the nodes shown. */
    scopedServers: ServerCounts;
    top: { packages: TopItem[]; os_templates: TopItem[] };
    ipAddresses: IpAddressUse;
    /** The node's disks when one node is shown. */
    disks: NodeDisk[];
    thresholds: DashboardThresholds;
    /** The setup order's steps (App\Domain\Installation\SetupProgress). */
    setup: SetupProgress;
    stats: {
        locations: number;
        clusters: number;
        clusters_failing: number;
        nodes: number;
        nodes_online: number;
        ip_addresses: number;
        ip_addresses_reserved: number;
        os_templates: number;
        packages: number;
        drifts: number;
        /** Storages and disks that need attention: unhealthy, unavailable or nearly full (docs/adr/0047). */
        storage_problems: number;
    };
    /** Servers over their traffic quota or a usage limit right now (docs/adr/0039). */
    usageViolations: (UsageViolation & {
        server: { uuid: string; hostname: string };
    })[];
    usageViolationCount: number;
    /** Servers that still occupy capacity, by what they are doing. */
    servers: {
        total: number;
        active: number;
        suspended: number;
        busy: number;
        error: number;
    };
    /** Tasks that failed in the last 24 hours, newest first (at most 5). */
    failedTasks: {
        uuid: string;
        type: TaskType;
        error: string | null;
        finished_at: string | null;
        server: { uuid: string; hostname: string };
    }[];
    failedTaskCount: number;
    /** Items of "Needs attention" this administrator ignores while they count the same things. */
    dismissedAttention: string[];
}>();

const { formatDateTime } = useDateTime();

/** One problem the panel knows about; only those with a count are shown. */
type Attention = {
    key: string;
    label: string;
    count: number;
    severity: 'danger' | 'warning';
    icon: Component;
    href?: RouteDefinition<'get'>;
};

const allAttention = computed<Attention[]>(() =>
    (
        [
            {
                key: 'failed-tasks',
                label: 'Failed tasks in the last 24 hours',
                count: props.failedTaskCount,
                severity: 'danger',
                icon: CircleX,
            },
            {
                key: 'servers-error',
                label: 'Servers in error',
                count: props.servers.error,
                severity: 'danger',
                icon: ServerCrash,
                href: servers({ query: { status: 'error' } }),
            },
            {
                key: 'clusters-failing',
                label: 'Clusters that failed to sync',
                count: props.stats.clusters_failing,
                severity: 'warning',
                icon: RefreshCwOff,
                href: clusters(),
            },
            {
                key: 'nodes-offline',
                label: 'Nodes not online',
                count: props.stats.nodes - props.stats.nodes_online,
                severity: 'warning',
                icon: ServerOff,
                href: clusters(),
            },
            {
                key: 'storage',
                label: 'Storages or disks that need attention',
                count: props.stats.storage_problems,
                severity: 'warning',
                icon: HardDrive,
                href: clusters(),
            },
            {
                key: 'drift',
                label: 'Differences between Proxmox and the panel',
                count: props.stats.drifts,
                severity: 'warning',
                icon: GitCompareArrows,
                href: drifts(),
            },
            {
                key: 'usage',
                label: 'Servers over their limits',
                count: props.usageViolationCount,
                severity: 'warning',
                icon: Gauge,
            },
        ] satisfies Attention[]
    ).filter((item) => item.count > 0),
);

// Items this administrator ignores come back once what they count changes (App\Domain\Dashboard\Attention).
const attention = computed(() =>
    allAttention.value.filter(
        (item) => !props.dismissedAttention.includes(item.key),
    ),
);
const ignored = computed(() =>
    allAttention.value.filter((item) =>
        props.dismissedAttention.includes(item.key),
    ),
);

const ignore = (item: Attention) =>
    router.post(dismissAttention(item.key).url, {}, { preserveScroll: true });
const showAgain = (item: Attention) =>
    router.delete(restoreAttention(item.key).url, { preserveScroll: true });

// Only connected clusters with nodes are checked; before that, "all clear" would claim too much.
const checkable = computed(
    () => props.stats.clusters > 0 && props.stats.nodes > 0,
);

const setupTotal = computed(() => Object.keys(props.setup).length);
const setupDone = computed(
    () => Object.values(props.setup).filter(Boolean).length,
);

const hasDanger = computed(() =>
    attention.value.some((item) => item.severity === 'danger'),
);

/** The props read again while the page is open (docs/adr/0059 §4). */
const LIVE_PROPS = [
    'live',
    'history',
    'recentTasks',
    'scopedServers',
    'disks',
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
            only: ['scope', 'range', 'top', ...LIVE_PROPS],
            preserveState: true,
            preserveScroll: true,
            replace: true,
        },
    );

const scopedNode = computed(() =>
    props.scope === null
        ? null
        : (props.live.nodes.find((node) => node.uuid === props.scope) ?? null),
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
    { label: 'In progress', value: props.scopedServers.busy, href: servers() },
    {
        label: 'Error',
        value: props.scopedServers.error,
        href: servers({ query: { status: 'error' } }),
        danger: props.scopedServers.error > 0,
    },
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
    percentage(props.live.totals.memory_used, props.live.totals.memory_total),
);

const severityText = {
    danger: 'text-status-danger-text',
    warning: 'text-status-warning-text',
} as const;
</script>

<template>
    <Head title="Admin" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <div
            class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between"
        >
            <Heading
                title="Admin dashboard"
                description="Overview of the infrastructure connected to the panel."
            />
            <LiveIndicator
                :collected-at="live.collected_at"
                :interval-seconds="refreshSeconds"
                :reloading="reloading"
                @refresh="reload"
            />
        </div>

        <!-- Until the panel is set up, what to do next comes before any figure. -->
        <section
            v-if="setupDone < setupTotal"
            class="flex flex-col gap-3 rounded-xl border p-4"
            aria-labelledby="setup-heading"
            data-test="setup"
        >
            <header class="flex flex-col gap-1">
                <h2 id="setup-heading" class="font-medium">
                    {{ $t('Set up the panel') }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{
                        $t(
                            ':done of :total steps done. Each step opens its page; Help explains them.',
                            {
                                done: String(setupDone),
                                total: String(setupTotal),
                            },
                        )
                    }}
                </p>
            </header>
            <SetupSteps :setup="setup" mark-next />
        </section>

        <ScopeBar
            :nodes="nodeOptions"
            :scope="scope"
            :range="range"
            @update:scope="show($event, range)"
            @update:range="show(scope, $event)"
        />

        <ul
            v-if="live.errors.length > 0"
            class="flex flex-col gap-1 rounded-xl border border-status-warning-border p-3 text-sm"
            data-test="live-errors"
        >
            <li v-for="item in live.errors" :key="item.cluster">
                {{
                    $t(':cluster could not be read: :error', {
                        cluster: item.cluster,
                        error: item.error,
                    })
                }}
            </li>
        </ul>

        <!-- Top row: the panel's servers, Proxmox guests, infrastructure, IP pools. -->
        <div
            class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4"
            data-test="summary"
        >
            <section
                class="flex flex-col gap-2 rounded-xl border p-4"
                data-test="server-stats"
            >
                <Link
                    :href="servers()"
                    class="flex items-baseline justify-between gap-2 text-sm text-muted-foreground hover:text-foreground"
                >
                    {{ $t('Panel servers') }}
                    <ChevronRight class="size-4" aria-hidden="true" />
                </Link>
                <span class="text-2xl font-semibold tabular-nums">{{
                    scopedServers.total
                }}</span>
                <ul class="grid grid-cols-2 gap-x-3 gap-y-0.5 text-xs">
                    <li v-for="stat in serverStats" :key="stat.label">
                        <Link
                            :href="stat.href"
                            class="flex justify-between gap-2 text-muted-foreground hover:text-foreground"
                        >
                            <span>{{ $t(stat.label) }}</span>
                            <span
                                class="font-medium tabular-nums"
                                :class="
                                    stat.danger
                                        ? 'text-status-danger-text'
                                        : 'text-foreground'
                                "
                                >{{ stat.value }}</span
                            >
                        </Link>
                    </li>
                </ul>
            </section>

            <section
                class="flex flex-col gap-2 rounded-xl border p-4"
                data-test="guest-stats"
            >
                <span class="text-sm text-muted-foreground">{{
                    $t('Proxmox guests')
                }}</span>
                <span class="text-2xl font-semibold tabular-nums">{{
                    guests.total ?? '—'
                }}</span>
                <dl class="grid grid-cols-2 gap-x-3 gap-y-0.5 text-xs">
                    <dt class="text-muted-foreground">{{ $t('Running') }}</dt>
                    <dd class="text-right font-medium tabular-nums">
                        {{ guests.running ?? '—' }}
                    </dd>
                    <dt class="text-muted-foreground">{{ $t('Stopped') }}</dt>
                    <dd class="text-right font-medium tabular-nums">
                        {{ guests.stopped ?? '—' }}
                    </dd>
                </dl>
            </section>

            <section
                class="flex flex-col gap-2 rounded-xl border p-4"
                data-test="infrastructure"
            >
                <Link
                    :href="clusters()"
                    class="flex items-baseline justify-between gap-2 text-sm text-muted-foreground hover:text-foreground"
                >
                    {{ $t('Infrastructure') }}
                    <ChevronRight class="size-4" aria-hidden="true" />
                </Link>
                <span class="text-2xl font-semibold tabular-nums">
                    {{ live.totals.nodes_online }} / {{ live.totals.nodes }}
                    <span class="text-sm font-normal text-muted-foreground">{{
                        $t('nodes online')
                    }}</span>
                </span>
                <dl class="grid grid-cols-2 gap-x-3 gap-y-0.5 text-xs">
                    <dt class="text-muted-foreground">{{ $t('Memory') }}</dt>
                    <dd class="text-right font-medium tabular-nums">
                        {{
                            memoryPercent === null
                                ? '—'
                                : `${formatPercent(memoryPercent)} · ${formatBytes(live.totals.memory_total)}`
                        }}
                    </dd>
                    <dt class="text-muted-foreground">
                        {{ $t('Sold to running guests') }}
                    </dt>
                    <dd class="text-right font-medium tabular-nums">
                        {{ formatBytes(live.totals.memory_sold) }}
                    </dd>
                    <dt class="text-muted-foreground">KSM</dt>
                    <dd class="text-right font-medium tabular-nums">
                        {{ formatBytes(live.totals.ksm_bytes) }}
                    </dd>
                    <dt class="text-muted-foreground">
                        {{ $t('Clusters') }} · {{ $t('Locations') }}
                    </dt>
                    <dd class="text-right font-medium tabular-nums">
                        {{ stats.clusters }} · {{ stats.locations }}
                    </dd>
                </dl>
            </section>

            <section class="flex flex-col gap-2 rounded-xl border p-4">
                <Link
                    :href="ipPools()"
                    class="flex items-baseline justify-between gap-2 text-sm text-muted-foreground hover:text-foreground"
                >
                    {{ $t('IPv4 addresses in use') }}
                    <ChevronRight class="size-4" aria-hidden="true" />
                </Link>
                <IpPoolBar :ip="ipAddresses" />
            </section>
        </div>

        <ResourceCharts :history="history" :range="range" />

        <section class="flex flex-col gap-3">
            <h2 class="font-medium">
                {{
                    scopedNode
                        ? $t('Disks of :node', { node: scopedNode.name })
                        : $t('Nodes')
                }}
            </h2>
            <NodeDisksTable
                v-if="scope !== null"
                :disks="disks"
                :error="null"
                :temperature-warning="thresholds.temperature_warning"
                :temperature-critical="thresholds.temperature_critical"
            />
            <NodeHealthTable
                v-else
                :nodes="live.nodes"
                :thresholds="thresholds"
            />
            <p
                v-if="scope !== null && disks.length === 0"
                class="rounded-xl border p-4 text-sm text-muted-foreground"
            >
                {{ $t('No disks were read on this node yet.') }}
            </p>
        </section>

        <div class="grid gap-4 md:grid-cols-2" data-test="top">
            <TopList
                title="Most sold packages"
                :items="top.packages"
                empty="No servers with a package yet."
            />
            <TopList
                title="Most installed OS templates"
                :items="top.os_templates"
                empty="No servers yet."
            />
        </div>

        <section class="flex flex-col gap-3">
            <h2 class="font-medium">{{ $t('Recent tasks') }}</h2>
            <RecentTasks :tasks="recentTasks" />
        </section>
        <div class="grid items-start gap-6">
            <section
                class="flex flex-col overflow-hidden rounded-xl border"
                :class="{
                    'border-status-warning-border':
                        attention.length > 0 && !hasDanger,
                    'border-destructive/40': hasDanger,
                }"
                data-test="attention"
            >
                <header class="px-4 pt-4 pb-3">
                    <Heading
                        variant="small"
                        title="Needs attention"
                        description="Problems the panel found in Proxmox, in tasks and in usage."
                    />
                </header>

                <!-- Nothing connected yet: nothing was checked, so nothing is reported as fine. -->
                <div
                    v-if="attention.length === 0 && !checkable"
                    class="flex items-start gap-3 border-t px-4 py-4 text-sm"
                    data-test="attention-unchecked"
                >
                    <CircleDashed
                        class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <div>
                        <p class="font-medium">
                            {{ $t('Nothing to check yet') }}
                        </p>
                        <p class="text-muted-foreground">
                            {{
                                stats.clusters === 0
                                    ? $t(
                                          'No Proxmox cluster is connected. Once one is, its nodes, storage and tasks are checked here.',
                                      )
                                    : $t(
                                          'The connected clusters have no nodes yet. They are read at the next sync of each cluster.',
                                      )
                            }}
                        </p>
                    </div>
                </div>

                <div
                    v-else-if="attention.length === 0"
                    class="flex items-start gap-3 border-t px-4 py-4 text-sm"
                    data-test="attention-clear"
                >
                    <CircleCheck
                        class="mt-0.5 size-4 shrink-0 text-status-success-foreground"
                        aria-hidden="true"
                    />
                    <div>
                        <p class="font-medium">
                            {{ $t('Nothing needs attention') }}
                        </p>
                        <p class="text-muted-foreground">
                            {{
                                ignored.length > 0
                                    ? $t(
                                          'Everything left is ignored. It comes back when something new comes up.',
                                      )
                                    : $t(
                                          'Clusters sync, nodes are online, storage is healthy, and no task failed in the last 24 hours.',
                                      )
                            }}
                        </p>
                    </div>
                </div>

                <ul v-else class="flex flex-col divide-y border-t">
                    <li
                        v-for="item in attention"
                        :key="item.key"
                        :data-test="`attention-${item.key}`"
                    >
                        <div class="flex items-center">
                            <component
                                :is="item.href ? Link : 'div'"
                                :href="item.href"
                                class="flex flex-1 items-center gap-3 py-3 pl-4 text-sm outline-none"
                                :class="
                                    item.href
                                        ? 'transition-colors hover:bg-muted/40 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:ring-inset'
                                        : ''
                                "
                            >
                                <component
                                    :is="item.icon"
                                    class="size-4 shrink-0"
                                    :class="severityText[item.severity]"
                                    aria-hidden="true"
                                />
                                <span class="flex-1 font-medium">
                                    {{ $t(item.label) }}
                                </span>
                                <span class="font-semibold tabular-nums">
                                    {{ item.count }}
                                </span>
                                <ChevronRight
                                    v-if="item.href"
                                    class="size-4 shrink-0 text-muted-foreground"
                                    aria-hidden="true"
                                />
                            </component>
                            <button
                                type="button"
                                class="mx-2 rounded-md p-1.5 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                                :title="
                                    $t('Ignore until something new comes up')
                                "
                                :aria-label="
                                    $t('Ignore until something new comes up')
                                "
                                :data-test="`attention-ignore-${item.key}`"
                                @click="ignore(item)"
                            >
                                <X class="size-4" aria-hidden="true" />
                            </button>
                        </div>

                        <ul
                            v-if="item.key === 'failed-tasks'"
                            class="flex flex-col gap-2 pr-4 pb-3 pl-11 text-sm"
                            data-test="failed-tasks"
                        >
                            <li
                                v-for="task in failedTasks"
                                :key="task.uuid"
                                class="flex flex-col gap-0.5"
                            >
                                <div
                                    class="flex flex-wrap items-baseline gap-x-2"
                                >
                                    <Link
                                        :href="showServer(task.server.uuid)"
                                        class="font-medium underline-offset-4 hover:underline"
                                        >{{ task.server.hostname }}</Link
                                    >
                                    <span class="text-muted-foreground">
                                        {{ $t(TASK_TYPE_LABELS[task.type]) }}
                                        <template v-if="task.finished_at">
                                            ·
                                            {{
                                                formatDateTime(task.finished_at)
                                            }}
                                        </template>
                                    </span>
                                </div>
                                <p
                                    v-if="task.error"
                                    class="line-clamp-2 text-xs text-muted-foreground"
                                >
                                    {{ task.error }}
                                </p>
                            </li>
                            <li
                                v-if="failedTaskCount > failedTasks.length"
                                class="text-xs text-muted-foreground"
                            >
                                <!-- The rest are listed with their errors in the operations report. -->
                                <Link
                                    :href="
                                        showReport('operations', {
                                            query: { days: 7 },
                                        })
                                    "
                                    class="underline-offset-4 hover:text-foreground hover:underline"
                                    data-test="failed-tasks-more"
                                    >{{
                                        $t(
                                            'And :count more in the operations report.',
                                            {
                                                count: String(
                                                    failedTaskCount -
                                                        failedTasks.length,
                                                ),
                                            },
                                        )
                                    }}</Link
                                >
                            </li>
                        </ul>

                        <ul
                            v-if="item.key === 'usage'"
                            class="flex flex-col gap-2 pr-4 pb-3 pl-11 text-sm"
                            data-test="usage-violations"
                        >
                            <li
                                v-for="violation in usageViolations"
                                :key="violation.id"
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <Link
                                    :href="showServer(violation.server.uuid)"
                                    class="font-medium underline-offset-4 hover:underline"
                                    >{{ violation.server.hostname }}</Link
                                >
                                <span class="text-muted-foreground">
                                    {{ $t(violation.label) }}:
                                    {{
                                        formatUsageValue(
                                            violation.unit,
                                            violation.value,
                                        )
                                    }}
                                    /
                                    {{
                                        formatUsageValue(
                                            violation.unit,
                                            violation.threshold,
                                        )
                                    }}
                                    ·
                                    {{ formatDateTime(violation.started_at) }}
                                </span>
                                <StatusBadge
                                    v-if="
                                        violation.acted_at &&
                                        violation.action === 'suspend'
                                    "
                                    tone="warning"
                                    label="Suspended"
                                />
                                <StatusBadge
                                    v-else-if="
                                        violation.acted_at &&
                                        violation.action === 'stop'
                                    "
                                    tone="warning"
                                    label="Stopped"
                                />
                                <StatusBadge
                                    v-else
                                    tone="neutral"
                                    label="Recorded only"
                                />
                            </li>
                            <li
                                v-if="
                                    usageViolationCount > usageViolations.length
                                "
                                class="text-xs text-muted-foreground"
                            >
                                <!-- The traffic report lists the period's violations. -->
                                <Link
                                    :href="showReport('traffic')"
                                    class="underline-offset-4 hover:text-foreground hover:underline"
                                    data-test="usage-violations-more"
                                    >{{
                                        $t(
                                            'And :count more in the traffic report.',
                                            {
                                                count: String(
                                                    usageViolationCount -
                                                        usageViolations.length,
                                                ),
                                            },
                                        )
                                    }}</Link
                                >
                            </li>
                            <li class="text-xs text-muted-foreground">
                                {{
                                    $t(
                                        'What happens to them is set on Panel settings.',
                                    )
                                }}
                            </li>
                        </ul>
                    </li>
                </ul>

                <details
                    v-if="ignored.length > 0"
                    class="mt-auto border-t px-4 py-2 text-sm"
                    data-test="attention-ignored"
                >
                    <summary
                        class="cursor-pointer text-xs text-muted-foreground hover:text-foreground"
                    >
                        {{
                            $t('Ignored (:count)', {
                                count: String(ignored.length),
                            })
                        }}
                    </summary>
                    <ul class="mt-2 flex flex-col gap-1">
                        <li
                            v-for="item in ignored"
                            :key="item.key"
                            class="flex items-center gap-3 text-muted-foreground"
                        >
                            <component
                                :is="item.icon"
                                class="size-4 shrink-0"
                                aria-hidden="true"
                            />
                            <span class="flex-1">{{ $t(item.label) }}</span>
                            <span class="tabular-nums">{{ item.count }}</span>
                            <button
                                type="button"
                                class="text-xs underline-offset-4 hover:text-foreground hover:underline"
                                :data-test="`attention-show-${item.key}`"
                                @click="showAgain(item)"
                            >
                                {{ $t('Show again') }}
                            </button>
                        </li>
                    </ul>
                </details>
            </section>
        </div>
    </div>
</template>
