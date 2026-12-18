<script setup lang="ts">
import {
    useFormatters,
    screenLinks,
    type GuestTraffic,
    type LiveOverview,
    type StorageOverview,
} from '@proxmotion/theme-sdk';
import { Link } from '@inertiajs/vue3';
import { ChevronDown, ChevronRight } from '@lucide/vue';
import { computed, ref } from 'vue';
const { formatBitRate, formatBytes, formatNumber, formatPercent, percentage } =
    useFormatters();

/**
 * What all nodes shown have together and use right now: CPU clock, memory,
 * storage space and network traffic, each with a per-node breakdown.
 */
const props = defineProps<{
    live: LiveOverview;
    storage: StorageOverview;
    /** The guests with the most network traffic, heaviest first. */
    traffic?: GuestTraffic[];
}>();

type Card = 'cpu' | 'memory' | 'storage' | 'network';

const open = ref<Card | null>(null);
const toggle = (card: Card) => (open.value = open.value === card ? null : card);

/** MHz as GHz (or THz for very large clusters). */
const clock = (mhz: number | null) =>
    mhz === null
        ? '—'
        : mhz >= 1_000_000
          ? `${formatNumber(mhz / 1_000_000)} THz`
          : `${formatNumber(mhz / 1000)} GHz`;

const totals = computed(() => props.live.totals);

const cards = computed(() => [
    {
        key: 'cpu' as Card,
        title: 'CPU',
        value: clock(totals.value.cpu_used_mhz),
        of: clock(totals.value.cpu_total_mhz),
        percent: percentage(
            totals.value.cpu_used_mhz,
            totals.value.cpu_total_mhz,
        ),
        detail: totals.value.cpus === null ? null : `${totals.value.cpus}`,
        detailKey: ':count threads',
    },
    {
        key: 'memory' as Card,
        title: 'Memory',
        value: formatBytes(totals.value.memory_used),
        of: formatBytes(totals.value.memory_total),
        percent: percentage(
            totals.value.memory_used,
            totals.value.memory_total,
        ),
        detail: null,
        detailKey: '',
    },
    {
        key: 'storage' as Card,
        title: 'Storage',
        value: formatBytes(props.storage.totals.used_bytes),
        of: formatBytes(props.storage.totals.total_bytes),
        percent: percentage(
            props.storage.totals.used_bytes,
            props.storage.totals.total_bytes,
        ),
        detail: null,
        detailKey: '',
    },
]);

const barTone = (value: number | null) =>
    (value ?? 0) >= 90
        ? 'bg-destructive'
        : (value ?? 0) >= 75
          ? 'bg-status-warning-fill'
          : 'bg-series-1';

/**
 * What the line carries besides the servers: the node's own traffic and what
 * the local network floods to its port. Guests' traffic that stays on the
 * node never reaches the line, so it is never negative.
 */
const rest = (line: number | null, guests: number | null | undefined) =>
    line === null ? null : Math.max(0, line - (guests ?? 0));

const storageOf = (uuid: string) =>
    props.storage.nodes.find((node) => node.uuid === uuid) ?? null;
</script>

<template>
    <section class="flex flex-col gap-3" data-test="capacity-summary">
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <button
                v-for="card in cards"
                :key="card.key"
                type="button"
                class="flex flex-col gap-2 rounded-xl border p-4 text-left hover:bg-accent/40"
                :class="{ 'ring-1 ring-ring': open === card.key }"
                :aria-expanded="open === card.key"
                :data-test="`capacity-${card.key}`"
                @click="toggle(card.key)"
            >
                <span
                    class="flex items-center justify-between text-sm text-muted-foreground"
                >
                    {{ $t('Total :resource', { resource: $t(card.title) }) }}
                    <component
                        :is="open === card.key ? ChevronDown : ChevronRight"
                        class="size-4"
                        aria-hidden="true"
                    />
                </span>
                <span class="text-2xl font-semibold tabular-nums">
                    {{ card.value }}
                    <span class="text-sm font-normal text-muted-foreground"
                        >/ {{ card.of }}</span
                    >
                </span>
                <div class="h-1.5 overflow-hidden rounded-full bg-muted">
                    <div
                        class="h-full rounded-full"
                        :class="barTone(card.percent)"
                        :style="{
                            width: `${Math.min(100, card.percent ?? 0)}%`,
                        }"
                    />
                </div>
                <span class="text-xs text-muted-foreground tabular-nums">
                    {{
                        card.percent === null
                            ? '—'
                            : $t(':percent in use', {
                                  percent: formatPercent(card.percent),
                              })
                    }}
                    <template v-if="card.detail !== null">
                        ·
                        {{ $t(card.detailKey, { count: card.detail }) }}
                    </template>
                </span>
            </button>

            <button
                type="button"
                class="flex flex-col gap-2 rounded-xl border p-4 text-left hover:bg-accent/40"
                :class="{ 'ring-1 ring-ring': open === 'network' }"
                :aria-expanded="open === 'network'"
                data-test="capacity-network"
                @click="toggle('network')"
            >
                <span
                    class="flex items-center justify-between text-sm text-muted-foreground"
                >
                    {{ $t('Network traffic') }}
                    <component
                        :is="open === 'network' ? ChevronDown : ChevronRight"
                        class="size-4"
                        aria-hidden="true"
                    />
                </span>
                <span
                    class="flex flex-wrap items-baseline gap-x-2 text-2xl font-semibold tabular-nums"
                    data-test="guest-traffic-in"
                >
                    <span class="whitespace-nowrap"
                        >↓
                        {{ formatBitRate(totals.guest_net_in ?? null) }}</span
                    >
                    <span class="text-sm font-normal whitespace-nowrap"
                        >↑
                        {{ formatBitRate(totals.guest_net_out ?? null) }}</span
                    >
                </span>
                <span class="text-xs text-muted-foreground">{{
                    $t('What the servers receive and send.')
                }}</span>
                <span
                    class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-xs tabular-nums"
                >
                    <span class="text-muted-foreground">{{ $t('Line') }}</span>
                    <span
                        class="text-right whitespace-nowrap"
                        data-test="interface-traffic"
                        >↓ {{ formatBitRate(totals.net_in) }} ↑
                        {{ formatBitRate(totals.net_out) }}</span
                    >
                    <span class="text-muted-foreground">{{
                        $t('Nodes and local network')
                    }}</span>
                    <span
                        class="text-right whitespace-nowrap text-muted-foreground"
                        data-test="other-traffic"
                        >↓
                        {{
                            formatBitRate(
                                rest(totals.net_in, totals.guest_net_in),
                            )
                        }}
                        ↑
                        {{
                            formatBitRate(
                                rest(totals.net_out, totals.guest_net_out),
                            )
                        }}</span
                    >
                </span>
            </button>
        </div>

        <div
            v-if="open !== null"
            class="overflow-x-auto rounded-xl border"
            data-test="capacity-breakdown"
        >
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-4 py-2 font-medium">{{ $t('Node') }}</th>
                        <template v-if="open === 'cpu'">
                            <th class="px-4 py-2 font-medium">
                                {{ $t('Processor') }}
                            </th>
                            <th class="px-4 py-2 text-right font-medium">
                                {{ $t('Threads') }}
                            </th>
                            <th class="px-4 py-2 text-right font-medium">
                                {{ $t('In use') }}
                            </th>
                        </template>
                        <template v-else-if="open === 'network'">
                            <th class="px-4 py-2 text-right font-medium">
                                {{ $t('Line') }}
                            </th>
                            <th class="px-4 py-2 text-right font-medium">
                                {{ $t('Servers') }}
                            </th>
                            <th class="px-4 py-2 text-right font-medium">
                                {{ $t('Nodes and local network') }}
                            </th>
                        </template>
                        <th v-else class="px-4 py-2 text-right font-medium">
                            {{ $t('In use') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="node in live.nodes"
                        :key="node.uuid"
                        class="border-t"
                    >
                        <td class="px-4 py-2">
                            <Link
                                :href="screenLinks.showNode(node.uuid)"
                                class="font-medium hover:underline"
                                >{{ node.name }}</Link
                            >
                            <span class="ml-1 text-xs text-muted-foreground">{{
                                node.cluster.name
                            }}</span>
                        </td>
                        <template v-if="open === 'cpu'">
                            <td class="px-4 py-2 text-muted-foreground">
                                {{ node.cpu_model ?? '—' }}
                                <template v-if="node.cpu_mhz !== null">
                                    · {{ clock(node.cpu_mhz) }}</template
                                >
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                {{ node.cpus ?? '—' }}
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                {{ clock(node.cpu_used_mhz) }} /
                                {{ clock(node.cpu_total_mhz) }}
                                <span class="text-muted-foreground">
                                    ({{
                                        node.cpu === null
                                            ? '—'
                                            : formatPercent(node.cpu)
                                    }})</span
                                >
                            </td>
                        </template>
                        <td
                            v-else-if="open === 'memory'"
                            class="px-4 py-2 text-right tabular-nums"
                        >
                            {{ formatBytes(node.memory_used) }} /
                            {{ formatBytes(node.memory_total) }}
                        </td>
                        <td
                            v-else-if="open === 'storage'"
                            class="px-4 py-2 text-right tabular-nums"
                        >
                            <template v-if="storageOf(node.uuid)">
                                {{
                                    formatBytes(
                                        storageOf(node.uuid)?.used_bytes,
                                    )
                                }}
                                /
                                {{
                                    formatBytes(
                                        storageOf(node.uuid)?.total_bytes,
                                    )
                                }}
                            </template>
                            <template v-else>—</template>
                        </td>
                        <template v-else>
                            <td class="px-4 py-2 text-right tabular-nums">
                                ↓ {{ formatBitRate(node.net_in) }} ↑
                                {{ formatBitRate(node.net_out) }}
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                ↓
                                {{ formatBitRate(node.guest_net_in ?? null) }} ↑
                                {{ formatBitRate(node.guest_net_out ?? null) }}
                            </td>
                            <td
                                class="px-4 py-2 text-right text-muted-foreground tabular-nums"
                            >
                                ↓
                                {{
                                    formatBitRate(
                                        rest(node.net_in, node.guest_net_in),
                                    )
                                }}
                                ↑
                                {{
                                    formatBitRate(
                                        rest(node.net_out, node.guest_net_out),
                                    )
                                }}
                            </td>
                        </template>
                    </tr>
                </tbody>
            </table>
            <template v-if="open === 'network'">
                <h3
                    class="border-t bg-muted/30 px-4 py-2 text-xs font-medium text-muted-foreground"
                >
                    {{ $t('Guests with the most traffic') }}
                </h3>
                <p
                    v-if="(traffic ?? []).length === 0"
                    class="border-t px-4 py-3 text-xs text-muted-foreground"
                    data-test="guest-traffic-empty"
                >
                    {{
                        totals.vms_running === 0
                            ? $t(
                                  'No guest is running, so there is no guest traffic.',
                              )
                            : $t(
                                  'No guest traffic measured yet: it is counted from the second reading of the live figures.',
                              )
                    }}
                </p>
                <table v-else class="w-full text-sm" data-test="guest-traffic">
                    <tbody>
                        <tr
                            v-for="guest in traffic"
                            :key="`${guest.cluster}-${guest.vmid}`"
                            class="border-t"
                        >
                            <td class="px-4 py-2">
                                <Link
                                    v-if="guest.server"
                                    :href="
                                        screenLinks.showServer(
                                            guest.server.uuid,
                                        )
                                    "
                                    class="font-medium hover:underline"
                                    >{{ guest.server.hostname }}</Link
                                >
                                <span v-else class="font-medium">{{
                                    guest.name ?? guest.vmid
                                }}</span>
                                <span class="ml-1 text-xs text-muted-foreground"
                                    >VMID {{ guest.vmid }} ·
                                    {{ guest.node }}</span
                                >
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                ↓ {{ formatBitRate(guest.in) }}
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                ↑ {{ formatBitRate(guest.out) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p class="border-t px-4 py-2 text-xs text-muted-foreground">
                    {{
                        $t(
                            'Received and sent by each guest, averaged since the previous reading of the live figures.',
                        )
                    }}
                    {{
                        $t(
                            "Line: what the nodes' network cards receive and send, which is what the provider's port counts. Nodes and local network: the rest, i.e. the nodes' own traffic (cluster, storage, the panel's API calls) and what the local network sends to every port (broadcasts, traffic flooded by the switch).",
                        )
                    }}
                </p>
            </template>
            <p
                v-if="open === 'storage'"
                class="border-t px-4 py-2 text-xs text-muted-foreground"
            >
                {{
                    $t(
                        'Local storages per node; shared storages count once in the total.',
                    )
                }}
            </p>
        </div>
    </section>
</template>
