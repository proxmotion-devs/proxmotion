<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import NodeStorages from '@/components/admin/dashboard/NodeStorages.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { formatBytes, formatPercent, percentage } from '@/lib/format';
import { healthLabel, healthTone } from '@/lib/storageHealth';
import { show as showNode } from '@/routes/admin/nodes';
import type { StorageOverview } from '@/types/dashboard';

/**
 * The space of the storages shown: totals, the room left on each node and
 * each storage with the panel's servers on it, fullest first.
 */
const props = defineProps<{
    storage: StorageOverview;
    thresholds: { warning: number; critical: number };
    /** Whether the dashboard shows all nodes: then each node gets a row. */
    perNode: boolean;
}>();

const usedPercent = computed(
    () =>
        percentage(
            props.storage.totals.used_bytes,
            props.storage.totals.total_bytes,
        ) ?? 0,
);

const barTone = (value: number) =>
    value >= props.thresholds.critical
        ? 'bg-destructive'
        : value >= props.thresholds.warning
          ? 'bg-status-warning-fill'
          : 'bg-series-1';

const nodePercent = (node: StorageOverview['nodes'][number]) =>
    percentage(node.used_bytes, node.total_bytes) ?? 0;
</script>

<template>
    <div class="flex flex-col gap-4" data-test="storage-overview">
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div class="flex flex-col gap-1 rounded-xl border p-4">
                <p class="text-sm text-muted-foreground">
                    {{ $t('Storage capacity') }}
                </p>
                <p
                    class="text-2xl font-semibold tabular-nums"
                    data-test="storage-total"
                >
                    {{ formatBytes(storage.totals.total_bytes) }}
                </p>
                <p class="text-xs text-muted-foreground">
                    {{
                        $t(
                            ':count storages; shared ones and those of one file system counted once',
                            {
                                count: String(storage.totals.storages),
                            },
                        )
                    }}
                </p>
            </div>
            <div class="flex flex-col gap-2 rounded-xl border p-4">
                <p class="text-sm text-muted-foreground">{{ $t('Used') }}</p>
                <p
                    class="text-2xl font-semibold tabular-nums"
                    data-test="storage-used"
                >
                    {{ formatBytes(storage.totals.used_bytes) }}
                    <span class="text-sm font-normal text-muted-foreground">{{
                        formatPercent(usedPercent)
                    }}</span>
                </p>
                <div class="h-1.5 overflow-hidden rounded-full bg-muted">
                    <div
                        class="h-full rounded-full"
                        :class="barTone(usedPercent)"
                        :style="{ width: `${Math.min(100, usedPercent)}%` }"
                    />
                </div>
            </div>
            <div class="flex flex-col gap-1 rounded-xl border p-4">
                <p class="text-sm text-muted-foreground">{{ $t('Free') }}</p>
                <p
                    class="text-2xl font-semibold tabular-nums"
                    data-test="storage-free"
                >
                    {{ formatBytes(storage.totals.free_bytes) }}
                </p>
                <p class="text-xs text-muted-foreground">
                    {{
                        $t(':count servers · :size allocated', {
                            count: String(storage.totals.servers),
                            size: formatBytes(storage.totals.allocated_bytes),
                        })
                    }}
                </p>
            </div>
            <div class="flex flex-col gap-1 rounded-xl border p-4">
                <div class="flex items-start justify-between gap-2">
                    <p class="text-sm text-muted-foreground">
                        {{ $t('Physical disks') }}
                    </p>
                    <StatusBadge
                        v-if="storage.totals.disks > 0"
                        :tone="healthTone[storage.totals.disk_health]"
                        :label="healthLabel[storage.totals.disk_health]"
                    />
                </div>
                <p
                    class="text-2xl font-semibold tabular-nums"
                    data-test="storage-disks"
                >
                    {{ storage.totals.disks }}
                    <span class="text-sm font-normal text-muted-foreground"
                        >·
                        {{
                            $t(':size raw', {
                                size: formatBytes(storage.totals.disk_bytes),
                            })
                        }}</span
                    >
                </p>
                <p class="text-xs text-muted-foreground">
                    {{
                        storage.totals.hottest_celsius === null
                            ? $t('Raw size, before RAID or ZFS redundancy.')
                            : $t(
                                  'Hottest :temperature °C; raw size, before RAID or ZFS redundancy.',
                                  {
                                      temperature: String(
                                          storage.totals.hottest_celsius,
                                      ),
                                  },
                              )
                    }}
                </p>
            </div>
        </div>

        <div
            v-if="perNode && storage.nodes.length > 1"
            class="overflow-x-auto rounded-xl border"
            data-test="storage-nodes"
        >
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-4 py-3 font-medium">{{ $t('Node') }}</th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('Local storages') }}
                        </th>
                        <th class="px-4 py-3 text-right font-medium">
                            {{ $t('Free') }}
                        </th>
                        <th class="px-4 py-3 text-right font-medium">
                            {{ $t('Physical disks') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="node in storage.nodes"
                        :key="node.uuid"
                        class="border-t"
                        :data-test="`storage-node-${node.name}`"
                    >
                        <td class="px-4 py-3">
                            <Link
                                :href="showNode(node.uuid)"
                                class="font-medium hover:underline"
                                >{{ node.name }}</Link
                            >
                            <p class="text-xs text-muted-foreground">
                                {{ node.cluster }}
                            </p>
                        </td>
                        <td class="min-w-48 px-4 py-3">
                            <div
                                class="h-1.5 overflow-hidden rounded-full bg-muted"
                            >
                                <div
                                    class="h-full rounded-full"
                                    :class="barTone(nodePercent(node))"
                                    :style="{
                                        width: `${Math.min(100, nodePercent(node))}%`,
                                    }"
                                />
                            </div>
                            <p
                                class="mt-1 text-xs text-muted-foreground tabular-nums"
                            >
                                {{ formatBytes(node.used_bytes) }} /
                                {{ formatBytes(node.total_bytes) }}
                                ({{ formatPercent(nodePercent(node)) }})
                            </p>
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums">
                            {{
                                formatBytes(
                                    Math.max(
                                        0,
                                        node.total_bytes - node.used_bytes,
                                    ),
                                )
                            }}
                        </td>
                        <td
                            class="px-4 py-3 text-right text-muted-foreground tabular-nums"
                        >
                            {{ node.disks }} ·
                            {{ formatBytes(node.disk_bytes) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <NodeStorages :storages="storage.storages" :thresholds="thresholds" />
    </div>
</template>
