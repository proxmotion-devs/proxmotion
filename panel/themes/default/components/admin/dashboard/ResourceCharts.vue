<script setup lang="ts">
import {
    serverNow,
    overview,
    useFormatters,
    type DashboardRange,
    type HistoryPoint,
} from '@proxmotion/theme-sdk';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import type { ChartPoint } from '@/components/servers/UsageChart.vue';
import UsageChart from '@/components/servers/UsageChart.vue';
const { gapFor, RANGE_MS, RANGE_TIME_FORMAT } = overview;
const { formatBitRate, formatByteRate, formatPercent } = useFormatters();

/**
 * CPU with I/O wait, memory, network and disk I/O of the nodes shown, two by
 * two (docs/adr/0059 §4). The charts keep their height while empty, so the
 * page does not jump when figures arrive.
 */
const props = defineProps<{
    history: HistoryPoint[];
    range: DashboardRange;
}>();

type Key = Exclude<keyof HistoryPoint, 'time'>;

const to = computed(() =>
    props.history.length > 0
        ? Math.max(serverNow(), props.history[props.history.length - 1].time)
        : serverNow(),
);
const from = computed(() => to.value - RANGE_MS[props.range]);
const gap = computed(() =>
    gapFor(
        props.history.map((point) => point.time),
        props.range,
    ),
);

const points = (...keys: Key[]): ChartPoint[] =>
    props.history.map((point) => ({
        time: point.time,
        values: Object.fromEntries(keys.map((key) => [key, point[key]])),
    }));

const percent = (value: number | null) =>
    value === null ? '—' : formatPercent(Math.round(value * 10) / 10);

const charts = computed(() => [
    {
        key: 'cpu',
        title: 'CPU and I/O wait',
        points: points('cpu', 'iowait'),
        series: [
            { key: 'cpu', label: trans('CPU'), color: 'series-1' as const },
            {
                key: 'iowait',
                label: trans('I/O wait'),
                color: 'series-2' as const,
            },
        ],
        max: 100,
        format: percent,
    },
    {
        key: 'memory',
        title: 'Memory',
        points: points('memory'),
        series: [
            {
                key: 'memory',
                label: trans('Memory'),
                color: 'series-1' as const,
            },
        ],
        max: 100,
        format: percent,
    },
    {
        key: 'network',
        title: 'Network',
        points: points('net_in', 'net_out'),
        series: [
            {
                key: 'net_in',
                label: trans('Received'),
                color: 'series-1' as const,
            },
            {
                key: 'net_out',
                label: trans('Sent'),
                color: 'series-2' as const,
            },
        ],
        max: null,
        format: formatBitRate,
    },
    {
        key: 'disk',
        title: 'Disk I/O of guests',
        points: points('disk_read', 'disk_write'),
        series: [
            {
                key: 'disk_read',
                label: trans('Read'),
                color: 'series-1' as const,
            },
            {
                key: 'disk_write',
                label: trans('Written'),
                color: 'series-2' as const,
            },
        ],
        max: null,
        format: formatByteRate,
    },
]);
</script>

<template>
    <div class="grid gap-4 md:grid-cols-2" data-test="resource-charts">
        <section
            v-for="chart in charts"
            :key="chart.key"
            class="flex min-w-0 flex-col gap-2 rounded-xl border p-4"
            :data-test="`chart-${chart.key}`"
        >
            <header class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-sm font-medium">{{ $t(chart.title) }}</h3>
                <ul
                    v-if="chart.series.length > 1"
                    class="flex gap-3 text-xs text-muted-foreground"
                >
                    <li
                        v-for="series in chart.series"
                        :key="series.key"
                        class="flex items-center gap-1.5"
                    >
                        <span
                            class="inline-block size-2 rounded-full"
                            :class="
                                series.color === 'series-1'
                                    ? 'bg-series-1'
                                    : 'bg-series-2'
                            "
                        />
                        {{ series.label }}
                    </li>
                </ul>
            </header>
            <div v-if="history.length === 0" class="relative">
                <!-- Same height as a chart, so nothing moves when figures arrive. -->
                <div
                    class="flex h-40 items-center justify-center rounded-md border border-dashed text-sm text-muted-foreground"
                >
                    {{ $t('No figures read yet.') }}
                </div>
                <div class="h-4" />
            </div>
            <UsageChart
                v-else
                type="line"
                :points="chart.points"
                :series="chart.series"
                :from="from"
                :to="to"
                :gap-ms="gap"
                :max="chart.max"
                :format="chart.format"
                :time-format="RANGE_TIME_FORMAT[range]"
            />
        </section>
    </div>
</template>
