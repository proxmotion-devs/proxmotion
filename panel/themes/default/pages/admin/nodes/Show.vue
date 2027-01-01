<script setup lang="ts">
import { useModuleLinks, useFormatters, overview } from '@proxmotion/theme-sdk';
import {
    deviceStatus,
    useMetricFormat,
    useEnergyFormat,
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
const { healthLabel, healthTone } = overview;
const formatMetric = useMetricFormat();
const { decimal, costs, quality } = useEnergyFormat();
const { reloading, reload, showRange, figures, memoryPercent, show } =
    useNodeDetails(props);
const { formatBitRate, formatBytes, formatDateTime, formatPercent } =
    useFormatters();
const { NODE_STATUS_LABELS, NODE_STATUS_TONES, thresholdText } = overview;
const moduleLinks = useModuleLinks();
</script>

<template>
    <Head :title="node.name" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <nav
            v-if="moduleLinks.length"
            :aria-label="$t('Modules')"
            class="flex flex-wrap gap-2"
        >
            <Link
                v-for="link in moduleLinks"
                :key="link.href"
                :href="link.href"
                class="rounded-md border px-3 py-2 text-sm font-medium wrap-anywhere hover:bg-muted"
                >{{ link.title }}</Link
            >
        </nav>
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

        <p v-if="energy" class="text-sm tabular-nums" data-test="node-energy">
            <Link
                :href="screenLinks.energy()"
                class="font-medium hover:underline"
            >
                {{ $t('Energy') }}
            </Link>
            · {{ $t('This month') }} · {{ decimal(energy.kwh) }} kWh
            <span v-if="energy.amounts.length">
                ·
                <template
                    v-if="energy.amounts.some((amount) => amount.currency)"
                    >{{ $t('Gross') }}</template
                >
                {{ costs(energy) }}
            </span>
            <span v-if="quality(energy)"> · {{ quality(energy) }} </span>
        </p>

        <section
            v-if="hardware?.length"
            class="grid gap-3"
            data-test="hardware"
        >
            <h2 class="font-medium">{{ $t('Hardware') }}</h2>
            <article
                v-for="device in hardware"
                :key="device.uuid"
                class="grid gap-3 rounded-xl border p-4 text-sm"
            >
                <header class="flex flex-wrap items-center gap-2">
                    <h3 class="font-medium wrap-anywhere">
                        <Link
                            v-if="device.extension_key"
                            :href="
                                screenLinks.extensionDevice(
                                    device.extension_key,
                                    device.uuid,
                                )
                            "
                            class="underline-offset-4 hover:underline"
                        >
                            {{ device.name }}
                        </Link>
                        <template v-else>{{ device.name }}</template>
                    </h3>
                    <StatusBadge
                        :tone="healthTone[device.health]"
                        :label="healthLabel[device.health]"
                    />
                    <StatusBadge v-bind="deviceStatus(device)" />
                    <span class="text-xs text-muted-foreground sm:ml-auto">
                        {{
                            device.read_at
                                ? $t('Read :time', {
                                      time: formatDateTime(device.read_at),
                                  })
                                : $t('Not read yet')
                        }}
                    </span>
                </header>
                <ul v-if="device.parts.length" class="grid gap-2">
                    <li
                        v-for="(part, i) in device.parts"
                        :key="i"
                        class="flex flex-wrap items-center gap-2 wrap-anywhere"
                    >
                        <StatusBadge
                            :tone="healthTone[part.health]"
                            :label="healthLabel[part.health]"
                        />
                        {{ part.label }}
                        <span v-if="part.problem">{{ part.problem }}</span>
                    </li>
                </ul>
                <dl
                    v-if="device.metrics.length"
                    class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6"
                >
                    <div v-for="(metric, i) in device.metrics" :key="i">
                        <dt class="wrap-anywhere text-muted-foreground">
                            {{ metric.label }}
                        </dt>
                        <dd class="font-medium tabular-nums">
                            {{ formatMetric(metric.value, metric.unit) }}
                        </dd>
                    </div>
                </dl>
            </article>
        </section>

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
