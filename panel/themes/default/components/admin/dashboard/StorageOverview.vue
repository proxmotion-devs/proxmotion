<script setup lang="ts">
import {
    overview,
    useFormatters,
    screenLinks,
    type NodeStorage,
    type StorageOverview,
} from '@proxmotion/theme-sdk';
import { Link } from '@inertiajs/vue3';
import { ChevronDown, ChevronRight } from '@lucide/vue';
import { computed, ref } from 'vue';
import NodeStorages from '@/components/admin/dashboard/NodeStorages.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
const { healthLabel, healthTone } = overview;
const { formatBytes, formatPercent, percentage } = useFormatters();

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

/** The storage cards stay folded: a node's open under its row, shared ones under theirs. */
const open = ref<string[]>([]);
const toggle = (key: string) =>
    (open.value = open.value.includes(key)
        ? open.value.filter((item) => item !== key)
        : [...open.value, key]);

const storagesOf = (uuid: string) =>
    props.storage.storages.filter((storage) => storage.node?.uuid === uuid);
const shared = computed(() =>
    props.storage.storages.filter((storage) => !storage.node),
);

/** Storages that are unhealthy, unavailable or over the warning threshold. */
const troubled = (storages: NodeStorage[]) =>
    storages.filter(
        (storage) =>
            !storage.is_available ||
            (storage.health !== 'ok' && storage.health !== 'unknown') ||
            (percentage(storage.used_bytes ?? 0, storage.total_bytes) ?? 0) >=
                props.thresholds.warning,
    ).length;

const grouped = computed(() => props.perNode && props.storage.nodes.length > 1);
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
            v-if="grouped"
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
                    <template v-for="node in storage.nodes" :key="node.uuid">
                        <tr
                            class="border-t"
                            :data-test="`storage-node-${node.name}`"
                        >
                            <td class="px-4 py-3">
                                <div class="flex items-start gap-2">
                                    <button
                                        type="button"
                                        class="mt-0.5 rounded text-muted-foreground hover:text-foreground"
                                        :aria-expanded="
                                            open.includes(node.uuid)
                                        "
                                        :aria-label="$t('Show storages')"
                                        :data-test="`storage-toggle-${node.name}`"
                                        @click="toggle(node.uuid)"
                                    >
                                        <component
                                            :is="
                                                open.includes(node.uuid)
                                                    ? ChevronDown
                                                    : ChevronRight
                                            "
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </button>
                                    <div>
                                        <Link
                                            :href="
                                                screenLinks.showNode(node.uuid)
                                            "
                                            class="font-medium hover:underline"
                                            >{{ node.name }}</Link
                                        >
                                        <p
                                            class="text-xs text-muted-foreground"
                                        >
                                            {{ node.cluster }} ·
                                            {{
                                                $t(':count storages', {
                                                    count: String(
                                                        storagesOf(node.uuid)
                                                            .length,
                                                    ),
                                                })
                                            }}
                                            <span
                                                v-if="
                                                    troubled(
                                                        storagesOf(node.uuid),
                                                    ) > 0
                                                "
                                                class="text-status-warning-text"
                                            >
                                                ·
                                                {{
                                                    $t(
                                                        ':count need attention',
                                                        {
                                                            count: String(
                                                                troubled(
                                                                    storagesOf(
                                                                        node.uuid,
                                                                    ),
                                                                ),
                                                            ),
                                                        },
                                                    )
                                                }}</span
                                            >
                                        </p>
                                    </div>
                                </div>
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
                        <tr v-if="open.includes(node.uuid)" class="bg-muted/20">
                            <td colspan="4" class="p-3">
                                <NodeStorages
                                    :storages="storagesOf(node.uuid)"
                                    :thresholds="thresholds"
                                />
                            </td>
                        </tr>
                    </template>
                    <template v-if="shared.length > 0">
                        <tr class="border-t" data-test="storage-shared">
                            <td colspan="4" class="px-4 py-3">
                                <button
                                    type="button"
                                    class="flex items-center gap-2 text-left"
                                    :aria-expanded="open.includes('shared')"
                                    data-test="storage-toggle-shared"
                                    @click="toggle('shared')"
                                >
                                    <component
                                        :is="
                                            open.includes('shared')
                                                ? ChevronDown
                                                : ChevronRight
                                        "
                                        class="size-4 text-muted-foreground"
                                        aria-hidden="true"
                                    />
                                    <span class="font-medium">{{
                                        $t('Shared storages')
                                    }}</span>
                                    <span class="text-xs text-muted-foreground">
                                        {{
                                            $t(':count storages', {
                                                count: String(shared.length),
                                            })
                                        }}
                                        <span
                                            v-if="troubled(shared) > 0"
                                            class="text-status-warning-text"
                                        >
                                            ·
                                            {{
                                                $t(':count need attention', {
                                                    count: String(
                                                        troubled(shared),
                                                    ),
                                                })
                                            }}</span
                                        >
                                    </span>
                                </button>
                            </td>
                        </tr>
                        <tr v-if="open.includes('shared')" class="bg-muted/20">
                            <td colspan="4" class="p-3">
                                <NodeStorages
                                    :storages="shared"
                                    :thresholds="thresholds"
                                />
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <template v-if="!grouped && storage.storages.length > 0">
            <button
                type="button"
                class="flex items-center gap-2 self-start text-sm text-muted-foreground hover:text-foreground"
                :aria-expanded="open.includes('all')"
                data-test="storage-toggle-all"
                @click="toggle('all')"
            >
                <component
                    :is="open.includes('all') ? ChevronDown : ChevronRight"
                    class="size-4"
                    aria-hidden="true"
                />
                {{ $t('Show storages') }} ({{ storage.storages.length }})
                <span
                    v-if="troubled(storage.storages) > 0"
                    class="text-status-warning-text"
                >
                    ·
                    {{
                        $t(':count need attention', {
                            count: String(troubled(storage.storages)),
                        })
                    }}</span
                >
            </button>
            <NodeStorages
                v-if="open.includes('all')"
                :storages="storage.storages"
                :thresholds="thresholds"
            />
        </template>
    </div>
</template>
