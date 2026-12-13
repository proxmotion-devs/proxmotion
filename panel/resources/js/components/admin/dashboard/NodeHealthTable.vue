<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import StatusBadge from '@/components/admin/StatusBadge.vue';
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
import { show as showCluster } from '@/routes/admin/clusters';
import type { DashboardThresholds, LiveNode } from '@/types/dashboard';

/**
 * The nodes' live health side by side (docs/adr/0059 §4): a table on wide
 * screens, a card per node on narrow ones.
 */
const props = defineProps<{
    nodes: LiveNode[];
    thresholds: DashboardThresholds;
    /** Where a node's name leads; its cluster's page by default. */
    nodeHref?: (node: LiveNode) => string;
}>();

const href = (node: LiveNode) =>
    props.nodeHref ? props.nodeHref(node) : showCluster(node.cluster.uuid).url;

const value = (number: number | null, format: (value: number) => string) =>
    number === null ? '—' : format(number);

const cpuText = (node: LiveNode) =>
    value(node.cpu, (cpu) => formatPercent(Math.round(cpu)));

const memoryPercent = (node: LiveNode) =>
    percentage(node.memory_used, node.memory_total);

/** Memory of running guests against the node's memory: above 100 % is over-committed. */
const soldPercent = (node: LiveNode) =>
    percentage(node.memory_sold, node.memory_total);

const soldText = (node: LiveNode) => {
    const sold = soldPercent(node);

    if (sold === null) {
        return '';
    }

    return sold > node.memory_overcommit * 100
        ? 'text-status-danger-text'
        : sold > 100
          ? 'text-status-warning-text'
          : '';
};
</script>

<template>
    <div data-test="node-health">
        <!-- Wide screens -->
        <div class="hidden overflow-x-auto rounded-xl border md:block">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-3 py-2 font-medium">{{ $t('Node') }}</th>
                        <th class="px-3 py-2 text-right font-medium">CPU</th>
                        <th class="px-3 py-2 text-right font-medium">
                            {{ $t('I/O wait') }}
                        </th>
                        <th class="px-3 py-2 text-right font-medium">
                            {{ $t('Memory') }}
                        </th>
                        <th
                            class="px-3 py-2 text-right font-medium"
                            :title="
                                $t(
                                    'Memory of running guests against the node\'s memory',
                                )
                            "
                        >
                            {{ $t('Sold') }}
                        </th>
                        <th class="px-3 py-2 text-right font-medium">KSM</th>
                        <th class="px-3 py-2 text-right font-medium">
                            {{ $t('Network') }}
                        </th>
                        <th class="px-3 py-2 text-right font-medium">
                            {{ $t('Guests') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="node in nodes"
                        :key="node.uuid"
                        class="border-t"
                        :data-test="`node-row-${node.name}`"
                    >
                        <td class="px-3 py-2">
                            <div class="flex flex-wrap items-center gap-2">
                                <Link
                                    :href="href(node)"
                                    class="font-medium underline-offset-4 hover:underline"
                                    >{{ node.name }}</Link
                                >
                                <StatusBadge
                                    :tone="NODE_STATUS_TONES[node.status]"
                                    :label="NODE_STATUS_LABELS[node.status]"
                                />
                                <StatusBadge
                                    v-if="node.is_maintenance"
                                    tone="neutral"
                                    label="Maintenance"
                                />
                            </div>
                            <div class="text-xs text-muted-foreground">
                                {{ node.cluster.name }}
                            </div>
                        </td>
                        <td class="px-3 py-2 text-right tabular-nums">
                            {{ cpuText(node) }}
                            <div
                                v-if="node.load !== null"
                                class="text-xs text-muted-foreground"
                            >
                                {{
                                    $t('load :load / :cpus', {
                                        load: node.load.toFixed(2),
                                        cpus: String(node.cpus ?? '—'),
                                    })
                                }}
                            </div>
                        </td>
                        <td
                            class="px-3 py-2 text-right tabular-nums"
                            :class="
                                node.iowait_alert
                                    ? 'font-medium text-status-danger-text'
                                    : thresholdText(
                                          node.iowait,
                                          thresholds.iowait,
                                          101,
                                      )
                            "
                            data-test="node-iowait"
                        >
                            {{
                                value(node.iowait, (io) =>
                                    formatPercent(Math.round(io * 10) / 10),
                                )
                            }}
                        </td>
                        <td
                            class="px-3 py-2 text-right tabular-nums"
                            :class="
                                thresholdText(
                                    memoryPercent(node),
                                    thresholds.memory,
                                    thresholds.memory,
                                )
                            "
                            data-test="node-memory"
                        >
                            {{ value(memoryPercent(node), formatPercent) }}
                            <div class="text-xs text-muted-foreground">
                                {{ formatBytes(node.memory_used) }} /
                                {{ formatBytes(node.memory_total) }}
                            </div>
                        </td>
                        <td
                            class="px-3 py-2 text-right tabular-nums"
                            :class="soldText(node)"
                        >
                            {{ value(soldPercent(node), formatPercent) }}
                            <div class="text-xs text-muted-foreground">
                                {{
                                    $t('up to :percent', {
                                        percent: formatPercent(
                                            Math.round(
                                                node.memory_overcommit * 100,
                                            ),
                                        ),
                                    })
                                }}
                            </div>
                        </td>
                        <td class="px-3 py-2 text-right tabular-nums">
                            {{ value(node.ksm_bytes, formatBytes) }}
                        </td>
                        <td
                            class="px-3 py-2 text-right text-xs whitespace-nowrap tabular-nums"
                        >
                            ↓ {{ formatBitRate(node.net_in) }}<br />
                            ↑ {{ formatBitRate(node.net_out) }}
                        </td>
                        <td class="px-3 py-2 text-right tabular-nums">
                            {{
                                node.vms_running === null
                                    ? '—'
                                    : `${node.vms_running} / ${(node.vms_running ?? 0) + (node.vms_stopped ?? 0)}`
                            }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Narrow screens: a card per node -->
        <ul class="flex flex-col gap-3 md:hidden">
            <li
                v-for="node in nodes"
                :key="node.uuid"
                class="flex flex-col gap-2 rounded-xl border p-3 text-sm"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <Link :href="href(node)" class="font-medium">{{
                        node.name
                    }}</Link>
                    <StatusBadge
                        :tone="NODE_STATUS_TONES[node.status]"
                        :label="NODE_STATUS_LABELS[node.status]"
                    />
                    <span class="text-xs text-muted-foreground">{{
                        node.cluster.name
                    }}</span>
                </div>
                <dl class="grid grid-cols-2 gap-x-4 gap-y-1">
                    <dt class="text-muted-foreground">CPU</dt>
                    <dd class="text-right tabular-nums">{{ cpuText(node) }}</dd>
                    <dt class="text-muted-foreground">{{ $t('I/O wait') }}</dt>
                    <dd
                        class="text-right tabular-nums"
                        :class="
                            node.iowait_alert ? 'text-status-danger-text' : ''
                        "
                    >
                        {{
                            value(node.iowait, (io) =>
                                formatPercent(Math.round(io * 10) / 10),
                            )
                        }}
                    </dd>
                    <dt class="text-muted-foreground">{{ $t('Memory') }}</dt>
                    <dd
                        class="text-right tabular-nums"
                        :class="
                            thresholdText(
                                memoryPercent(node),
                                thresholds.memory,
                                thresholds.memory,
                            )
                        "
                    >
                        {{ value(memoryPercent(node), formatPercent) }}
                    </dd>
                    <dt class="text-muted-foreground">{{ $t('Sold') }}</dt>
                    <dd class="text-right tabular-nums" :class="soldText(node)">
                        {{ value(soldPercent(node), formatPercent) }}
                    </dd>
                    <dt class="text-muted-foreground">{{ $t('Guests') }}</dt>
                    <dd class="text-right tabular-nums">
                        {{
                            node.vms_running === null
                                ? '—'
                                : `${node.vms_running} / ${(node.vms_running ?? 0) + (node.vms_stopped ?? 0)}`
                        }}
                    </dd>
                </dl>
            </li>
        </ul>
    </div>
</template>
