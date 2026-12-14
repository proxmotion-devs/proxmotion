<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronDown, ChevronRight } from '@lucide/vue';
import AlertBanner from '@/components/admin/alerts/AlertBanner.vue';
import CapacitySummary from '@/components/admin/dashboard/CapacitySummary.vue';
import IpPoolBar from '@/components/admin/dashboard/IpPoolBar.vue';
import LiveIndicator from '@/components/admin/dashboard/LiveIndicator.vue';
import NodeHealthTable from '@/components/admin/dashboard/NodeHealthTable.vue';
import RecentTasks from '@/components/admin/dashboard/RecentTasks.vue';
import ResourceCharts from '@/components/admin/dashboard/ResourceCharts.vue';
import ScopeBar from '@/components/admin/dashboard/ScopeBar.vue';
import TopList from '@/components/admin/dashboard/TopList.vue';
import StorageOverview from '@/components/admin/dashboard/StorageOverview.vue';
import NodeDisksTable from '@/components/admin/NodeDisksTable.vue';
import SetupSteps from '@/components/admin/SetupSteps.vue';
import Heading from '@/components/Heading.vue';
import { formatBytes, formatPercent } from '@/lib/format';
import { dashboard } from '@/routes/admin';
import { index as clusters } from '@/routes/admin/clusters';
import { index as ipPools } from '@/routes/admin/ip-pools';
import { index as drifts } from '@/routes/admin/drifts';
import { adopt, index as servers } from '@/routes/admin/servers';
import type { Props } from '@/screens/admin/Dashboard';
import { useDashboard } from '@/screens/admin/Dashboard';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Admin', href: dashboard() }] },
});

const props = defineProps<Props>();
const {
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
} = useDashboard(props);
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

        <AlertBanner :alerts="alerts" />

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
                <Link
                    :href="adopt()"
                    class="flex items-baseline justify-between gap-2 text-sm text-muted-foreground hover:text-foreground"
                    data-test="guest-stats-link"
                >
                    {{ $t('VMs on Proxmox') }}
                    <ChevronRight class="size-4" aria-hidden="true" />
                </Link>
                <span class="text-2xl font-semibold tabular-nums">
                    {{ guests.running ?? '—' }}
                    <span
                        class="text-sm font-normal text-muted-foreground"
                        data-test="guest-running"
                        >{{
                            $t('/ :total running', {
                                total: String(guests.total ?? '—'),
                            })
                        }}</span
                    >
                </span>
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
                <p class="mt-auto text-xs text-muted-foreground">
                    {{
                        $t(
                            "The panel's resource pool, without VMs ignored in the drift report; templates excluded.",
                        )
                    }}
                </p>
                <div class="flex flex-wrap gap-x-3 text-xs">
                    <Link
                        :href="adopt()"
                        class="text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                        >{{ $t('VMs the panel does not manage') }}</Link
                    >
                    <Link
                        :href="drifts()"
                        class="text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                        >{{ $t('Drift report') }}</Link
                    >
                </div>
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

        <CapacitySummary
            :live="live"
            :storage="storage"
            :traffic="guestTraffic"
        />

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
                :storages="storage.storages"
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

        <section class="flex flex-col gap-3">
            <h2 class="font-medium">{{ $t('Storage space') }}</h2>
            <StorageOverview
                :storage="storage"
                :thresholds="storageThresholds"
                :per-node="scope === null"
            />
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
            <button
                type="button"
                class="flex items-center gap-1.5 self-start font-medium hover:underline"
                :aria-expanded="tasksOpen"
                data-test="tasks-toggle"
                @click="toggleTasks"
            >
                <component
                    :is="tasksOpen ? ChevronDown : ChevronRight"
                    class="size-4 text-muted-foreground"
                    aria-hidden="true"
                />
                {{ $t('Recent tasks') }}
            </button>
            <RecentTasks
                v-if="tasksOpen"
                :tasks="recentTasks"
                :query="tasksQuery"
            />
        </section>
    </div>
</template>
