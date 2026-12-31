import { router, setLayoutProps } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useLiveReload } from '@/composables/useLiveReload';
import { usePendingVisit } from '@/lib/pendingVisit';
import { serverNow } from '@/lib/serverClock';
import {
    index as extensions,
    show as extension,
    unlock,
} from '@/routes/admin/extensions';
import {
    destroy,
    read,
    readings as readingsRoute,
    show,
} from '@/routes/admin/extensions/devices';
import {
    useMetricFormat,
    type DeviceCertificate,
    type DeviceFormOptions,
    type ExtensionDeviceDetails,
} from './devices';
import { groupParts } from './parts';
import type { NoticeSeverity } from '../notices/Index';
import type { DeviceStorage, DeviceStorageChoice } from './storages';

export type DeviceTrouble = {
    uuid: string;
    /** Translated by the server. */
    subject: string;
    severity: NoticeSeverity;
    first_at: string | null;
    resolved_at: string | null;
};

export type Props = {
    extension: {
        key: string;
        name: string;
        state: 'ready' | 'disabled' | 'uninstalled';
        /** Seconds between two readings. */
        interval: number;
    };
    device: ExtensionDeviceDetails;
    /** Storages of Proxmox on it; null for whoever may not see nodes. */
    storages: DeviceStorage[] | null;
    /** Its latest notifications, with what else belonged to the same outage. */
    troubles: (DeviceTrouble & {
        incident: string | null;
        related: DeviceTrouble[];
    })[];
    storage_choices: DeviceStorageChoice[] | null;
    form: DeviceFormOptions | null;
    certificate: DeviceCertificate | null;
    manage: boolean;
    confirmed: boolean;
};

export type DeviceRange = 'day' | 'week' | 'month' | 'year';

/** A reading, or the average of an hour or day with its lowest and highest. */
export type DeviceReading = {
    time: string;
    value: number;
    low: number;
    high: number;
};

const ranges: { value: DeviceRange; label: string }[] = [
    { value: 'day', label: '24 hours' },
    { value: 'week', label: '7 days' },
    { value: 'month', label: '30 days' },
    { value: 'year', label: '12 months' },
];
const days: Record<DeviceRange, number> = {
    day: 1,
    week: 7,
    month: 30,
    year: 365,
};
const kinds: Record<string, string> = {
    cpu: 'Processor',
    memory: 'Memory',
    temperature: 'Temperature',
    fan: 'Fan',
    psu: 'Power supply',
    disk: 'Disk',
    raid: 'RAID',
    volume: 'Volume',
    network: 'Network',
    battery: 'Battery',
    system: 'System',
    other: 'Other',
};
const facts = [
    { key: 'vendor', label: 'Manufacturer' },
    { key: 'model', label: 'Model' },
    { key: 'serial', label: 'Serial number' },
    { key: 'firmware', label: 'Firmware' },
    { key: 'name', label: 'Name on the device' },
] as const;

/** One device: what it reported last and the history of each figure. */
export function useExtensionDevice(props: Readonly<Props>) {
    setLayoutProps({
        breadcrumbs: [
            { title: 'Extensions', href: extensions() },
            {
                title: props.extension.name,
                href: extension(props.extension.key),
            },
            {
                title: props.device.name,
                href: show([props.extension.key, props.device.uuid]),
            },
        ],
    });

    const { pending, busy, visit } = usePendingVisit();
    const formatMetric = useMetricFormat();
    const editing = ref(false);
    const removing = ref(false);
    const parts = computed(() =>
        groupParts(props.device.components, props.device.metrics),
    );
    /** The device as a whole before its single parts. */
    const firstMetric = () =>
        (parts.value.figures[0] ?? props.device.metrics[0])?.key ?? '';
    const metric = ref(firstMetric());
    const range = ref<DeviceRange>('day');
    const readings = ref<DeviceReading[]>([]);
    const loading = ref(false);
    const failed = ref(false);
    /** The end of the chart: when its readings were asked for (ms). */
    const to = ref(serverNow());
    let controller: AbortController | undefined;

    const shown = computed(() =>
        props.device.metrics.find((item) => item.key === metric.value),
    );

    async function load(): Promise<void> {
        controller?.abort();
        if (metric.value === '') {
            readings.value = [];
            return;
        }
        const current = new AbortController();
        controller = current;
        loading.value = true;
        try {
            const response = await fetch(
                readingsRoute.url([props.extension.key, props.device.uuid], {
                    query: { metric: metric.value, range: range.value },
                }),
                {
                    signal: current.signal,
                    headers: { Accept: 'application/json' },
                },
            );
            if (!response.ok) throw new Error(String(response.status));
            const { points } = (await response.json()) as {
                points: DeviceReading[];
            };
            if (controller !== current) return;
            to.value = serverNow();
            readings.value = points;
            failed.value = false;
        } catch {
            // An aborted request was replaced by a newer one.
            if (controller === current) {
                readings.value = [];
                failed.value = true;
            }
        } finally {
            if (controller === current) loading.value = false;
        }
    }

    // Another figure must not be drawn with the readings of the last one.
    watch([metric, range], () => {
        readings.value = [];
        void load();
    });
    watch(() => props.device.read_at, load, { immediate: true });
    // The first reading brings the figures; an update may rename them.
    watch(
        () => props.device.metrics,
        (metrics) => {
            if (!metrics.some((item) => item.key === metric.value))
                metric.value = firstMetric();
        },
    );
    onBeforeUnmount(() => {
        controller?.abort();
        controller = undefined;
    });

    useLiveReload(
        () => (props.device.reading ? 5 : 60),
        () => ['device', 'storages', 'troubles'],
    );

    const from = computed(() => to.value - days[range.value] * 86_400_000);
    const gapMs = computed(
        () =>
            1000 *
            (range.value === 'day'
                ? 2.5 * props.extension.interval
                : // One missing hour or day is a gap; a day may have 25 hours.
                  1.5 * (range.value === 'year' ? 86_400 : 3600)),
    );
    const timeFormat = computed<Intl.DateTimeFormatOptions>(() =>
        range.value === 'day'
            ? { timeStyle: 'short' }
            : range.value === 'year'
              ? { dateStyle: 'medium' }
              : { dateStyle: 'short', timeStyle: 'short' },
    );
    const points = computed(() =>
        readings.value.map((reading) => ({
            time: Date.parse(reading.time),
            values: { value: reading.value },
        })),
    );
    // Scale the line to the values actually plotted. A rollup's low and high
    // describe the whole bucket, while the line shows its average.
    const scale = computed(() => {
        const values = readings.value.map((reading) => reading.value);
        return values.length
            ? { low: Math.min(...values), high: Math.max(...values) }
            : undefined;
    });
    const gaps = computed(() => {
        const result: { start: number; end: number; labels: string[] }[] = [];
        if (!points.value.length) return result;
        let start = from.value;
        for (const end of [
            ...points.value.map((point) => point.time),
            to.value,
        ]) {
            if (end - start > gapMs.value) {
                result.push({ start, end, labels: [] });
            }
            start = end;
        }
        return result;
    });
    /** Lowest and highest of the range. */
    const extremes = computed(() =>
        readings.value.length === 0
            ? null
            : readings.value.reduce(
                  (sum, reading) => ({
                      low: Math.min(sum.low, reading.low),
                      high: Math.max(sum.high, reading.high),
                  }),
                  { low: Infinity, high: -Infinity },
              ),
    );
    const availability = computed(() =>
        ranges.flatMap(({ value, label }) => {
            const share =
                value === 'year' ? null : props.device.availability[value];

            return share === null ? [] : [{ label, value: share }];
        }),
    );
    const about = computed(() =>
        facts.flatMap(({ key, label }) => {
            const value = props.device.about[key];

            return value ? [{ label, value }] : [];
        }),
    );

    function whenConfirmed(action: () => void) {
        if (props.confirmed) action();
        else
            router.visit(unlock({ query: { extension: props.extension.key } }));
    }
    const route = () =>
        [props.extension.key, props.device.uuid] as [string, string];

    return {
        pending,
        busy,
        editing,
        removing,
        metric,
        range,
        ranges,
        shown,
        loading,
        failed,
        load,
        from,
        to,
        gapMs,
        gaps,
        scale,
        timeFormat,
        points,
        extremes,
        about,
        availability,
        kinds,
        parts,
        formatMetric,
        /** Only an extension that runs reads its devices. */
        readable: computed(
            () =>
                props.extension.state === 'ready' &&
                props.device.is_enabled &&
                !props.device.reading,
        ),
        readNow: () => visit('read', read(route())),
        edit: () => whenConfirmed(() => (editing.value = true)),
        askRemove: () => whenConfirmed(() => (removing.value = true)),
        remove: () => {
            removing.value = false;
            visit('remove', destroy(route()));
        },
    };
}
