<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useFormatters,
    useLocale,
    useStorageCenter,
    type StorageCenterProps,
} from '@proxmotion/theme-sdk';
import StatusBadge from '../../../components/admin/StatusBadge.vue';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Storage', href: screenLinks.storage() }],
    },
});
const props = defineProps<StorageCenterProps>();
const {
    rows,
    totalPercent,
    sections: parts,
    troubles: wrong,
    chart,
    healthLabel,
    healthTone,
    problemText,
    showCluster,
} = useStorageCenter(props);
const { t } = useLocale();
const { formatBytes, formatDate, formatPercent } = useFormatters();
const formatDay = (day: string) =>
    formatDate(`${day}T12:00:00Z`, { day: 'numeric', month: 'short' });
const chosen = (event: Event) =>
    showCluster((event.target as HTMLSelectElement).value);
</script>

<template>
    <Head :title="$t('Storage')" />
    <section data-compass="storage/Index" class="compass-panel grid gap-4">
        <h1>{{ $t('Storage') }}</h1>
        <p>
            {{
                $t(
                    'Every storage of the Proxmox nodes, how full it is, and what needs attention in the disks, pools, networks and backups below it.',
                )
            }}
        </p>

        <p v-if="node" class="flex flex-wrap items-center gap-2 text-sm">
            {{ $t('Node: :name', { name: node.name }) }}
            <Link :href="screenLinks.storage()" class="underline">{{
                $t('Show all')
            }}</Link>
        </p>
        <label
            v-else-if="clusters.length > 1"
            class="grid max-w-xs gap-1 text-sm"
        >
            {{ $t('Cluster') }}
            <select
                data-test="cluster"
                :value="filters.cluster ?? ''"
                @change="chosen"
            >
                <option value="">{{ $t('Any') }}</option>
                <option
                    v-for="cluster in clusters"
                    :key="cluster.value"
                    :value="cluster.value"
                >
                    {{ cluster.label }}
                </option>
            </select>
        </label>

        <section class="grid gap-4 rounded-lg border p-4 lg:grid-cols-2">
            <div class="grid content-start gap-2 text-sm">
                <h2 class="font-medium">{{ $t('Space') }}</h2>
                <p class="text-2xl font-semibold tabular-nums">
                    {{
                        $t(':size free', {
                            size: formatBytes(totals.free_bytes),
                        })
                    }}
                </p>
                <div
                    v-if="totalPercent !== null"
                    class="h-1.5 overflow-hidden rounded-full bg-muted"
                >
                    <div
                        class="h-full rounded-full bg-primary"
                        :style="{ width: Math.min(100, totalPercent) + '%' }"
                    />
                </div>
                <p v-if="totalPercent !== null" class="tabular-nums">
                    {{ formatBytes(totals.used_bytes) }} /
                    {{ formatBytes(totals.total_bytes) }} ({{
                        formatPercent(totalPercent)
                    }})
                </p>
                <p class="text-muted-foreground tabular-nums">
                    {{
                        $t('Disks of :count servers: :size', {
                            count: String(totals.servers),
                            size: formatBytes(totals.allocated_bytes),
                        })
                    }}
                </p>
                <p class="text-muted-foreground tabular-nums">
                    {{
                        $t('Physical disks: :count (:size raw)', {
                            count: String(totals.disks),
                            size: formatBytes(totals.disk_bytes),
                        })
                    }}
                </p>
            </div>
            <div class="grid content-start gap-2 text-sm">
                <h2 class="font-medium">{{ $t('Last 90 days') }}</h2>
                <template v-if="chart">
                    <svg
                        :viewBox="`0 0 ${chart.width} ${chart.height}`"
                        preserveAspectRatio="none"
                        class="h-28 w-full"
                        role="img"
                        :aria-label="$t('Used and total space by day')"
                        data-test="history"
                    >
                        <path :d="chart.area" class="fill-primary/15" />
                        <path
                            :d="chart.used"
                            class="fill-none stroke-primary"
                            stroke-width="2"
                            vector-effect="non-scaling-stroke"
                        />
                        <path
                            :d="chart.total"
                            class="fill-none stroke-muted-foreground"
                            stroke-width="1"
                            stroke-dasharray="4 4"
                            vector-effect="non-scaling-stroke"
                        />
                    </svg>
                    <p
                        class="flex flex-wrap justify-between gap-x-4 text-xs text-muted-foreground tabular-nums"
                    >
                        <span
                            v-for="point in [chart.first, chart.last]"
                            :key="point.day"
                            >{{ formatDay(point.day) }}:
                            {{ formatBytes(point.used_bytes) }} /
                            {{ formatBytes(point.total_bytes) }}</span
                        >
                    </p>
                </template>
                <p v-else class="text-muted-foreground">
                    {{ $t('Not enough data yet') }}
                </p>
            </div>
        </section>

        <section class="grid gap-3">
            <h2 class="font-medium">{{ $t('Parts') }}</h2>
            <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                <li v-for="part in parts" :key="part.key">
                    <Link
                        :href="part.href"
                        class="flex h-full items-center justify-between gap-3 rounded-lg border p-3 text-sm hover:bg-muted/50"
                        :data-test="`part-${part.key}`"
                    >
                        <span class="font-medium"
                            >{{ $t(part.label) }} ({{ part.count }})</span
                        >
                        <span
                            v-if="part.attention"
                            class="text-xs text-destructive"
                            >{{
                                $t(':count with a problem', {
                                    count: String(part.attention),
                                })
                            }}</span
                        >
                    </Link>
                </li>
            </ul>
        </section>

        <section class="grid gap-3">
            <h2 class="font-medium">{{ $t('Needs attention') }}</h2>
            <p v-if="!wrong.length" class="text-sm text-muted-foreground">
                {{ $t('Nothing the panel reads reports a problem.') }}
            </p>
            <ul v-else class="divide-y rounded-lg border text-sm">
                <li
                    v-for="(trouble, i) in wrong"
                    :key="i"
                    class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 p-3"
                    data-test="trouble"
                >
                    <div class="min-w-0">
                        <Link
                            :href="trouble.href"
                            class="font-medium break-words underline-offset-4 hover:underline"
                            >{{ $t(trouble.name) }}</Link
                        >
                        <p class="text-xs text-muted-foreground">
                            {{ $t(trouble.label) }} · {{ trouble.place }}
                        </p>
                        <p
                            v-for="(problem, n) in trouble.problems"
                            :key="n"
                            class="break-words"
                        >
                            {{ problemText(problem) }}
                        </p>
                    </div>
                    <StatusBadge
                        :tone="healthTone[trouble.health]"
                        :label="healthLabel[trouble.health]"
                    />
                </li>
            </ul>
            <p
                v-if="trouble_count > wrong.length"
                class="text-sm text-muted-foreground"
            >
                {{
                    $t('And :count more.', {
                        count: String(trouble_count - wrong.length),
                    })
                }}
            </p>
        </section>

        <section class="grid gap-3">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="font-medium">
                    {{ $t('Storages') }} ({{ rows.length }})
                </h2>
                <Link
                    :href="screenLinks.storageCapabilities()"
                    class="text-sm underline"
                    >{{ $t('Storage capabilities') }}</Link
                >
            </div>
            <p
                v-if="!rows.length"
                class="rounded-lg border border-dashed p-6 text-center text-sm"
            >
                {{ $t('No storages found yet.') }}
            </p>
            <div v-else class="overflow-x-auto rounded-lg border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th class="p-3 font-medium">{{ $t('Storage') }}</th>
                            <th class="p-3 font-medium">{{ $t('Used') }}</th>
                            <th class="p-3 font-medium">{{ $t('Servers') }}</th>
                            <th class="p-3 font-medium">{{ $t('Outlook') }}</th>
                            <th class="p-3 font-medium">{{ $t('State') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in rows"
                            :key="row.id"
                            class="border-t align-top"
                            data-test="storage-row"
                        >
                            <td class="p-3 break-words">
                                <Link
                                    :href="row.href"
                                    class="font-medium underline-offset-4 hover:underline"
                                    >{{ row.name }}</Link
                                >
                                <p class="text-xs text-muted-foreground">
                                    {{ row.type }} · {{ row.cluster.name
                                    }}<template v-if="row.node">
                                        · {{ row.node.name }}</template
                                    ><template v-else>
                                        · {{ $t('Shared') }}</template
                                    >
                                </p>
                            </td>
                            <td class="p-3 whitespace-nowrap tabular-nums">
                                <template v-if="row.percent !== null">
                                    {{ formatBytes(row.used_bytes ?? 0) }} /
                                    {{ formatBytes(row.total_bytes ?? 0) }}
                                    <div
                                        class="mt-1 h-1.5 w-36 overflow-hidden rounded-full bg-muted"
                                    >
                                        <div
                                            class="h-full rounded-full bg-primary"
                                            :style="{
                                                width:
                                                    Math.min(100, row.percent) +
                                                    '%',
                                            }"
                                        />
                                    </div>
                                    <p
                                        class="mt-1 text-xs text-muted-foreground"
                                    >
                                        {{ formatPercent(row.percent)
                                        }}<template v-if="row.same_as">
                                            ·
                                            {{
                                                t('Same space as :name', {
                                                    name: row.same_as,
                                                })
                                            }}</template
                                        >
                                    </p>
                                </template>
                                <template v-else>—</template>
                            </td>
                            <td class="p-3 whitespace-nowrap tabular-nums">
                                {{ row.servers }}
                                <p
                                    v-if="row.servers"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{ formatBytes(row.allocated_bytes) }}
                                </p>
                            </td>
                            <td class="p-3 text-muted-foreground">
                                {{ row.outlook ?? '—' }}
                            </td>
                            <td class="p-3">
                                <span
                                    v-if="!row.available"
                                    class="text-muted-foreground"
                                    >{{ $t('Not available') }}</span
                                >
                                <StatusBadge
                                    v-else
                                    :tone="healthTone[row.health]"
                                    :label="healthLabel[row.health]"
                                />
                                <p
                                    v-if="!row.current"
                                    class="mt-1 text-xs text-muted-foreground"
                                >
                                    {{
                                        $t(
                                            'No node that reaches it is online; these figures are old.',
                                        )
                                    }}
                                </p>
                                <p
                                    v-for="(problem, n) in row.health_problems"
                                    :key="n"
                                    class="mt-1 text-xs break-words"
                                >
                                    {{ problemText(problem) }}
                                </p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </section>
</template>
