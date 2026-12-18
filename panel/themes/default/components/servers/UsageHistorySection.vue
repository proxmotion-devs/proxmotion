<script setup lang="ts">
import UsageChart from '@/components/servers/UsageChart.vue';
import { useUsageHistory, type UsageHistoryProps } from '@proxmotion/theme-sdk';
const props = defineProps<UsageHistoryProps>();

const {
    RANGES,
    range,
    history,
    loading,
    failed,
    from,
    to,
    gapMs,
    gaps,
    gapTime,
    points,
    trafficBars,
    totals,
    timeFormat,
    trafficTimeFormat,
    TRAFFIC_INTERVALS,
    percent,
    traffic,
    formatBitRate,
    formatByteRate,
    formatTraffic,
} = useUsageHistory(props);
</script>

<template>
    <section class="flex flex-col gap-4" data-test="usage-history">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="font-medium">{{ $t('Usage history') }}</h2>
                <p class="text-xs text-muted-foreground">
                    {{
                        $t('Averages of what Proxmox reported every 5 minutes.')
                    }}
                </p>
            </div>
            <div
                class="inline-flex rounded-md border p-0.5"
                role="group"
                :aria-label="$t('Range')"
            >
                <button
                    v-for="item in RANGES"
                    :key="item.value"
                    type="button"
                    class="rounded px-3 py-1 text-sm"
                    :class="
                        range === item.value
                            ? 'bg-muted font-medium'
                            : 'text-muted-foreground hover:text-foreground'
                    "
                    :aria-pressed="range === item.value"
                    :data-test="`usage-range-${item.value}`"
                    @click="range = item.value"
                >
                    {{ $t(item.label) }}
                </button>
            </div>
        </div>

        <p
            v-if="failed"
            class="rounded-xl border p-4 text-sm text-destructive"
            data-test="usage-failed"
        >
            {{ $t('The usage history could not be loaded.') }}
        </p>

        <p
            v-else-if="history && history.points.length === 0 && !gaps.length"
            class="rounded-xl border p-4 text-sm text-muted-foreground"
            data-test="usage-empty"
        >
            {{ $t('Nothing was recorded for this server in this range yet.') }}
        </p>

        <div
            v-else-if="history"
            class="grid gap-4 lg:grid-cols-2"
            :class="{ 'opacity-60': loading }"
        >
            <div
                v-if="gaps.length"
                class="col-span-full flex max-h-36 flex-col gap-2 overflow-auto rounded-xl border p-3 text-xs"
                data-test="usage-gaps"
            >
                <div class="font-medium">
                    {{ $t('Collection history') }}
                </div>
                <div
                    v-for="gap in gaps"
                    :key="gap.start + gap.labels.join()"
                    class="flex flex-wrap items-center gap-2"
                >
                    <span
                        class="inline-block size-2 rounded-sm bg-status-warning-fill"
                    ></span>
                    <span class="text-muted-foreground tabular-nums"
                        >{{ gapTime(gap.start) }} – {{ gapTime(gap.end) }}</span
                    >
                    <span
                        v-for="label in gap.labels"
                        :key="label"
                        class="rounded bg-muted px-2 py-0.5"
                        >{{ $t(label) }}</span
                    >
                    <span v-if="gap.recovered" class="text-muted-foreground">{{
                        $t('Recovered from Proxmox RRD')
                    }}</span>
                    <span v-if="!gap.labels.length"
                        >{{ $t('No measurements') }} ·
                        {{ $t('No recorded operation') }}</span
                    >
                </div>
            </div>
            <div class="flex flex-col gap-2 rounded-xl border p-4">
                <div class="text-sm text-muted-foreground">
                    {{ $t('CPU') }}
                </div>
                <UsageChart
                    type="line"
                    :gaps="gaps"
                    :points="points('cpu_percent')"
                    :series="[
                        {
                            key: 'cpu_percent',
                            label: $t('CPU'),
                            color: 'series-1',
                        },
                    ]"
                    :from="from"
                    :to="to"
                    :gap-ms="gapMs"
                    :max="100"
                    :format="percent"
                    :time-format="timeFormat"
                />
            </div>

            <div class="flex flex-col gap-2 rounded-xl border p-4">
                <div class="text-sm text-muted-foreground">
                    {{ $t('Memory') }}
                </div>
                <UsageChart
                    type="line"
                    :gaps="gaps"
                    :points="points('memory_percent')"
                    :series="[
                        {
                            key: 'memory_percent',
                            label: $t('Memory'),
                            color: 'series-1',
                        },
                    ]"
                    :from="from"
                    :to="to"
                    :gap-ms="gapMs"
                    :max="100"
                    :format="percent"
                    :time-format="timeFormat"
                />
            </div>

            <div class="flex flex-col gap-2 rounded-xl border p-4">
                <div class="flex items-center gap-3 text-sm">
                    <span class="text-muted-foreground">{{
                        $t('Network')
                    }}</span>
                    <span class="flex items-center gap-1.5 text-xs">
                        <span
                            class="inline-block h-2 w-2 rounded-full bg-series-1"
                        />{{ $t('In') }}
                    </span>
                    <span class="flex items-center gap-1.5 text-xs">
                        <span
                            class="inline-block h-2 w-2 rounded-full bg-series-2"
                        />{{ $t('Out') }}
                    </span>
                </div>
                <UsageChart
                    type="line"
                    :gaps="gaps"
                    :points="points('net_in_rate', 'net_out_rate')"
                    :series="[
                        {
                            key: 'net_in_rate',
                            label: $t('In'),
                            color: 'series-1',
                        },
                        {
                            key: 'net_out_rate',
                            label: $t('Out'),
                            color: 'series-2',
                        },
                    ]"
                    :from="from"
                    :to="to"
                    :gap-ms="gapMs"
                    :format="formatBitRate"
                    :time-format="timeFormat"
                />
            </div>

            <div class="flex flex-col gap-2 rounded-xl border p-4">
                <div class="flex items-center gap-3 text-sm">
                    <span class="text-muted-foreground">{{
                        $t('Disk I/O')
                    }}</span>
                    <span class="flex items-center gap-1.5 text-xs">
                        <span
                            class="inline-block h-2 w-2 rounded-full bg-series-1"
                        />{{ $t('Read') }}
                    </span>
                    <span class="flex items-center gap-1.5 text-xs">
                        <span
                            class="inline-block h-2 w-2 rounded-full bg-series-2"
                        />{{ $t('Write') }}
                    </span>
                </div>
                <UsageChart
                    type="line"
                    :gaps="gaps"
                    :points="points('disk_read_rate', 'disk_write_rate')"
                    :series="[
                        {
                            key: 'disk_read_rate',
                            label: $t('Read'),
                            color: 'series-1',
                        },
                        {
                            key: 'disk_write_rate',
                            label: $t('Write'),
                            color: 'series-2',
                        },
                    ]"
                    :from="from"
                    :to="to"
                    :gap-ms="gapMs"
                    :format="formatByteRate"
                    :time-format="timeFormat"
                />
            </div>

            <div
                class="flex flex-col gap-2 rounded-xl border p-4 lg:col-span-2"
                data-test="usage-traffic"
            >
                <div
                    class="flex flex-wrap items-center justify-between gap-2 text-sm"
                >
                    <div class="flex items-center gap-3">
                        <span class="text-muted-foreground">{{
                            $t(TRAFFIC_INTERVALS[history.traffic.interval])
                        }}</span>
                        <span class="flex items-center gap-1.5 text-xs">
                            <span
                                class="inline-block h-2 w-2 rounded-full bg-series-1"
                            />{{ $t('In') }}
                        </span>
                        <span class="flex items-center gap-1.5 text-xs">
                            <span
                                class="inline-block h-2 w-2 rounded-full bg-series-2"
                            />{{ $t('Out') }}
                        </span>
                    </div>
                    <span
                        class="text-xs text-muted-foreground"
                        data-test="usage-traffic-total"
                    >
                        {{
                            $t('In :in · out :out', {
                                in: formatTraffic(totals.in),
                                out: formatTraffic(totals.out),
                            })
                        }}
                    </span>
                </div>
                <UsageChart
                    type="bar"
                    :points="trafficBars"
                    :series="[
                        { key: 'in', label: $t('In'), color: 'series-1' },
                        { key: 'out', label: $t('Out'), color: 'series-2' },
                    ]"
                    :from="from"
                    :to="to"
                    :gap-ms="gapMs"
                    :format="traffic"
                    :time-format="trafficTimeFormat"
                />
            </div>
        </div>

        <p v-else class="text-sm text-muted-foreground">
            {{ $t('Loading…') }}
        </p>
    </section>
</template>
