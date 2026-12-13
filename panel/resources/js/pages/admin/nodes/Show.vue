<script setup lang="ts">
import { Head, Link, router, setLayoutProps } from '@inertiajs/vue3';
import { computed } from 'vue';
import LiveIndicator from '@/components/admin/dashboard/LiveIndicator.vue';
import NodeStorages from '@/components/admin/dashboard/NodeStorages.vue';
import RecentTasks from '@/components/admin/dashboard/RecentTasks.vue';
import ResourceCharts from '@/components/admin/dashboard/ResourceCharts.vue';
import ScopeBar from '@/components/admin/dashboard/ScopeBar.vue';
import NodeDisksTable from '@/components/admin/NodeDisksTable.vue';
import NodeEvacuationDialog from '@/components/admin/NodeEvacuationDialog.vue';
import type {
    EvacuationServer,
    EvacuationTarget,
} from '@/components/admin/NodeEvacuationDialog.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { useLiveReload } from '@/composables/useLiveReload';
import {
    NODE_STATUS_LABELS,
    NODE_STATUS_TONES,
    thresholdText,
} from '@/lib/dashboard';
import {
    formatBitRate,
    formatBytes,
    formatPercent,
    percentage,
} from '@/lib/format';
import {
    index as clusters,
    show as showCluster,
} from '@/routes/admin/clusters';
import { show as showNode } from '@/routes/admin/nodes';
import { index as serversIndex } from '@/routes/admin/servers';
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

/** One node's live figures, history, storages, disks and tasks (docs/adr/0059 §6). */
const props = defineProps<{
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
}>();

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
</script>

<template>
    <Head :title="node.name" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <div
            class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between"
        >
            <div class="flex flex-col gap-1">
                <div class="flex flex-wrap items-center gap-2">
                    <Heading :title="node.name" />
                    <StatusBadge
                        :tone="NODE_STATUS_TONES[node.status]"
                        :label="NODE_STATUS_LABELS[node.status]"
                    />
                    <StatusBadge
                        v-if="node.is_maintenance"
                        tone="warning"
                        label="Maintenance"
                    />
                </div>
                <p class="text-sm text-muted-foreground">
                    <Link
                        :href="showCluster(node.cluster.uuid)"
                        class="hover:underline"
                        >{{ node.cluster.name }}</Link
                    >
                    <template v-if="node.location.name">
                        · {{ node.location.name }}</template
                    >
                    <template v-if="node.address">
                        · <span class="font-mono">{{ node.address }}</span>
                    </template>
                </p>
                <NodeEvacuationDialog
                    :node="node"
                    :servers="evacuation.servers"
                    :targets="evacuation.targets"
                />
            </div>
            <LiveIndicator
                :collected-at="live.collected_at"
                :interval-seconds="refreshSeconds"
                :reloading="reloading"
                @refresh="reload"
            />
        </div>

        <p
            v-if="figures?.error"
            class="rounded-xl border border-destructive/40 p-3 text-sm text-status-danger-text"
            data-test="node-error"
        >
            {{ figures.error }}
        </p>

        <section
            class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4"
            data-test="node-summary"
        >
            <div class="flex flex-col gap-1 rounded-xl border p-4">
                <p class="text-sm text-muted-foreground">CPU</p>
                <p class="text-2xl font-semibold tabular-nums">
                    {{
                        show(figures?.cpu ?? null, (cpu) =>
                            formatPercent(Math.round(cpu)),
                        )
                    }}
                </p>
                <p class="text-xs text-muted-foreground tabular-nums">
                    {{
                        $t('load :load / :cpus', {
                            load: show(figures?.load ?? null, (load) =>
                                load.toFixed(2),
                            ),
                            cpus: String(
                                figures?.cpus ?? node.cpu_cores ?? '—',
                            ),
                        })
                    }}
                    ·
                    <span
                        :class="
                            thresholdText(
                                figures?.iowait ?? null,
                                thresholds.iowait,
                                thresholds.iowait,
                            )
                        "
                        data-test="node-iowait"
                    >
                        {{ $t('I/O wait') }}
                        {{
                            show(figures?.iowait ?? null, (iowait) =>
                                formatPercent(Math.round(iowait)),
                            )
                        }}
                    </span>
                </p>
            </div>
            <div class="flex flex-col gap-1 rounded-xl border p-4">
                <p class="text-sm text-muted-foreground">{{ $t('Memory') }}</p>
                <p
                    class="text-2xl font-semibold tabular-nums"
                    :class="thresholdText(memoryPercent, thresholds.memory, 95)"
                    data-test="node-memory"
                >
                    {{ show(memoryPercent, formatPercent) }}
                </p>
                <p class="text-xs text-muted-foreground tabular-nums">
                    {{ show(figures?.memory_used ?? null, formatBytes) }} /
                    {{
                        show(
                            figures?.memory_total ?? node.memory_bytes,
                            formatBytes,
                        )
                    }}
                    <template v-if="figures?.ksm_bytes">
                        · KSM {{ formatBytes(figures.ksm_bytes) }}</template
                    >
                </p>
            </div>
            <div class="flex flex-col gap-1 rounded-xl border p-4">
                <p class="text-sm text-muted-foreground">{{ $t('Network') }}</p>
                <p class="text-sm tabular-nums">
                    ↓ {{ show(figures?.net_in ?? null, formatBitRate) }}
                </p>
                <p class="text-sm tabular-nums">
                    ↑ {{ show(figures?.net_out ?? null, formatBitRate) }}
                </p>
            </div>
            <div class="flex flex-col gap-1 rounded-xl border p-4">
                <Link
                    :href="serversIndex()"
                    class="text-sm text-muted-foreground hover:underline"
                    >{{ $t('Guests') }}</Link
                >
                <p class="text-2xl font-semibold tabular-nums">
                    {{ figures?.vms_running ?? '—' }}
                    <span class="text-sm font-normal text-muted-foreground">
                        /
                        {{
                            (figures?.vms_running ?? 0) +
                            (figures?.vms_stopped ?? 0)
                        }}
                        {{ $t('Running').toLowerCase() }}
                    </span>
                </p>
                <p class="text-xs text-muted-foreground tabular-nums">
                    {{ $t('Panel servers') }}: {{ servers.total }}
                    <template v-if="servers.error > 0">
                        ·
                        <span class="text-status-danger-text"
                            >{{ $t('Error') }} {{ servers.error }}</span
                        >
                    </template>
                </p>
            </div>
        </section>

        <ScopeBar :range="range" @update:range="showRange" />
        <ResourceCharts :history="history" :range="range" />

        <section class="flex flex-col gap-3">
            <h2 class="font-medium">{{ $t('Storages') }}</h2>
            <NodeStorages
                :storages="storages"
                :thresholds="storageThresholds"
            />
        </section>

        <section class="flex flex-col gap-3">
            <h2 class="font-medium">{{ $t('Disks') }}</h2>
            <NodeDisksTable
                :disks="disks"
                :error="node.disk_health_error"
                :storages="storages"
                :temperature-warning="thresholds.temperature_warning"
                :temperature-critical="thresholds.temperature_critical"
            />
        </section>

        <section class="flex flex-col gap-3">
            <h2 class="font-medium">{{ $t('Recent tasks') }}</h2>
            <RecentTasks :tasks="recentTasks" />
        </section>
    </div>
</template>
