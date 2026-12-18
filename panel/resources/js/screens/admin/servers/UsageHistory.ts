import { usePage } from '@inertiajs/vue3';
import { TASK_TYPE_LABELS } from '@/lib/taskTypes';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import {
    formatBitRate,
    formatByteRate,
    formatPercent,
    formatTraffic,
} from '@/lib/format';
import { usage as usageRoute } from '@/routes/admin/servers';
import type { UsageHistory, UsagePoint, UsageRange } from '@/types/admin';
export type ChartPoint = {
    time: number;
    end?: number;
    values: Record<string, number | null>;
};
export type UsageHistoryProps = {
    serverUuid: string;
};
/**
 * A server's usage over the last day, week, month or year (docs/adr/0050):
 * CPU, memory, network and disk I/O as lines, traffic as bars.
 */
export function useUsageHistory(props: Readonly<UsageHistoryProps>) {
    // English keys, translated in the template.
    const RANGES: { value: UsageRange; label: string }[] = [
        { value: 'day', label: '24 hours' },
        { value: 'week', label: '7 days' },
        { value: 'month', label: '30 days' },
        { value: 'year', label: '12 months' },
    ];

    const range = ref<UsageRange>('day');
    const history = ref<UsageHistory | null>(null);
    const loading = ref(false);
    const failed = ref(false);
    let request = 0;
    let controller: AbortController | undefined;

    async function load(): Promise<void> {
        const current = ++request;
        controller?.abort();
        controller = new AbortController();
        history.value = null;
        failed.value = false;
        loading.value = true;

        try {
            const response = await fetch(
                usageRoute.url(props.serverUuid, {
                    query: { range: range.value },
                }),
                {
                    signal: controller.signal,
                    headers: { Accept: 'application/json' },
                },
            );

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            const answer = (await response.json()) as UsageHistory;

            // A slower answer for a range no longer chosen is dropped.
            if (current === request) {
                history.value = answer;
                failed.value = false;
            }
        } catch {
            if (current === request) {
                failed.value = true;
            }
        } finally {
            if (current === request) {
                loading.value = false;
            }
        }
    }

    watch([range, () => props.serverUuid], load, { immediate: true });
    onBeforeUnmount(() => {
        request++;
        controller?.abort();
    });

    const page = usePage();
    const reasons = {
        paused: 'Collection paused',
        unreachable: 'Proxmox API connection lost',
        auth: 'Proxmox API authentication failed',
        tls: 'Proxmox TLS verification failed',
        api: 'Proxmox API request failed',
    };
    const gaps = computed(() => {
        const data = history.value;
        if (!data) return [];
        const incidents = (data.interruptions ?? []).map((item) => ({
            start: Date.parse(item.from),
            end: Math.min(Date.parse(item.to), Date.parse(data.to)),
            labels: item.coarse
                ? [reasons[item.reason], '30-minute RRD averages']
                : [reasons[item.reason]],
            recovered: item.recovered,
        }));
        const missing = (data.gaps ?? []).flatMap((gap) => {
            const start = Date.parse(gap.from);
            const end = Date.parse(gap.to);
            const labels = gap.operations.map((type) =>
                type === 'reinstall'
                    ? 'OS reinstall'
                    : type === 'create'
                      ? 'VM rebuild'
                      : TASK_TYPE_LABELS[type],
            );
            const matches = incidents.filter(
                (item) =>
                    !item.recovered && item.start < end && item.end > start,
            );
            if (matches.length) {
                for (const match of matches) match.labels.push(...labels);
                return [];
            }
            return [{ start, end, labels, recovered: false }];
        });
        return [...incidents, ...missing].sort((a, b) => a.start - b.start);
    });
    const gapTime = (time: number) =>
        new Intl.DateTimeFormat(page.props.locale, {
            month: 'short',
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        }).format(time);

    const from = computed(() =>
        history.value ? Date.parse(history.value.from) : 0,
    );
    const to = computed(() =>
        history.value ? Date.parse(history.value.to) : 0,
    );
    /** A longer gap than one and a half points breaks a line. */
    const gapMs = computed(
        () => (history.value?.interval_seconds ?? 300) * 1500,
    );

    type Figure = Exclude<keyof UsagePoint, 'time'>;

    const points = (...keys: Figure[]): ChartPoint[] =>
        (history.value?.points ?? []).map((point) => ({
            time: Date.parse(point.time),
            values: Object.fromEntries(keys.map((key) => [key, point[key]])),
        }));

    const trafficBars = computed<ChartPoint[]>(() =>
        (history.value?.traffic.buckets ?? []).map((bucket) => ({
            time: Date.parse(bucket.start),
            end: Date.parse(bucket.end),
            values: { in: bucket.in_bytes, out: bucket.out_bytes },
        })),
    );

    const totals = computed(() =>
        (history.value?.traffic.buckets ?? []).reduce(
            (sum, bucket) => ({
                in: sum.in + bucket.in_bytes,
                out: sum.out + bucket.out_bytes,
            }),
            { in: 0, out: 0 },
        ),
    );

    const timeFormat = computed<Intl.DateTimeFormatOptions>(() =>
        range.value === 'day'
            ? { timeStyle: 'short' }
            : range.value === 'year'
              ? { dateStyle: 'medium' }
              : { dateStyle: 'short', timeStyle: 'short' },
    );

    const trafficTimeFormat = computed<Intl.DateTimeFormatOptions>(() =>
        range.value === 'day'
            ? { timeStyle: 'short' }
            : range.value === 'year'
              ? { month: 'short', year: 'numeric' }
              : { dateStyle: 'medium' },
    );

    // English keys, translated in the template.
    const TRAFFIC_INTERVALS = {
        hour: 'Traffic per hour',
        day: 'Traffic per day',
        period: 'Traffic per period',
    } as const;

    const percent = (value: number | null) =>
        value === null ? '—' : formatPercent(value);
    const traffic = (value: number | null) => formatTraffic(value ?? 0);

    return {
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
        load,
    };
}
