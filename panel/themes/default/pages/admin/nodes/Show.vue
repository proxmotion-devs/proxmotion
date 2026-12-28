<script setup lang="ts">
import { useFormatters, overview } from '@proxmotion/theme-sdk';
import {
    screenLinks,
    type NodeDetailsProps,
    useNodeDetails,
} from '@proxmotion/theme-sdk';

import { Head, Link } from '@inertiajs/vue3';
import LiveIndicator from '@/components/admin/dashboard/LiveIndicator.vue';
import NodeStorages from '@/components/admin/dashboard/NodeStorages.vue';
import RecentTasks from '@/components/admin/dashboard/RecentTasks.vue';
import ResourceCharts from '@/components/admin/dashboard/ResourceCharts.vue';
import ScopeBar from '@/components/admin/dashboard/ScopeBar.vue';
import InternalNotes from '@/components/admin/InternalNotes.vue';
import NodeDisksTable from '@/components/admin/NodeDisksTable.vue';
import NodeEvacuationLinks from '@/components/admin/NodeEvacuationLinks.vue';
import NodeSystemCard from '@/components/admin/NodeSystemCard.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';

/** One node's live figures, history, storages, disks and tasks (docs/adr/0059 §6). */
const props = defineProps<NodeDetailsProps>();
const { reloading, reload, showRange, figures, memoryPercent, show } =
    useNodeDetails(props);
const { formatBitRate, formatBytes, formatPercent } = useFormatters();
const { NODE_STATUS_LABELS, NODE_STATUS_TONES, thresholdText } = overview;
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
                        :href="screenLinks.showCluster(node.cluster.uuid)"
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
                <NodeEvacuationLinks
                    :node="node"
                    :servers="evacuation.servers.length"
                    :storages="storages"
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
                    :href="screenLinks.servers()"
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

        <NodeSystemCard v-if="system" :system="system" :node-uuid="node.uuid" />

        <section class="flex flex-col gap-3">
            <div class="flex items-baseline justify-between gap-2">
                <h2 class="font-medium">{{ $t('Storages') }}</h2>
                <Link
                    :href="screenLinks.storage({ node: node.uuid })"
                    class="text-sm underline"
                    >{{ $t('Storage') }}</Link
                >
            </div>
            <NodeStorages
                :storages="storages"
                :thresholds="storageThresholds"
            />
        </section>

        <section class="flex flex-col gap-3">
            <div class="flex items-baseline justify-between gap-2">
                <h2 class="font-medium">{{ $t('Disks') }}</h2>
                <Link :href="screenLinks.disks()" class="text-sm underline">{{
                    $t('Disks of all nodes')
                }}</Link>
            </div>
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

        <InternalNotes
            v-if="notes"
            :key="node.uuid"
            subject="node"
            :uuid="node.uuid"
            :notes="notes"
        />
    </div>
</template>
