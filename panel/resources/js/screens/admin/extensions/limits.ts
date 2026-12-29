import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { optionalNumber, type OptionalNumber } from '@/lib/forms';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import { limits as limitsRoute } from '@/routes/admin/extensions/devices';
import {
    metricSuffixes,
    useMetricFormat,
    type DeviceLimit,
    type ExtensionDeviceDetails,
} from './devices';

export type DeviceLimitsProps = {
    /** Key of the extension. */
    extension: string;
    device: ExtensionDeviceDetails;
    manage: boolean;
};

const bounds = [
    { key: 'low_critical', label: 'Critical at or below' },
    { key: 'low_warning', label: 'Warning at or below' },
    { key: 'high_warning', label: 'Warning at or above' },
    { key: 'high_critical', label: 'Critical at or above' },
] as const;

const units: Record<string, string> = {
    ...metricSuffixes,
    percent: '%',
    bytes: 'B',
    bytes_per_second: 'B/s',
    seconds: 's',
};

/** Limits administrators set for the figures of a device (docs/adr/0109 §15). */
export function useDeviceLimits(props: Readonly<DeviceLimitsProps>) {
    const formatMetric = useMetricFormat();
    const editing = ref(false);
    const form = useForm({
        metric: '',
        low_critical: '' as OptionalNumber,
        low_warning: '' as OptionalNumber,
        high_warning: '' as OptionalNumber,
        high_critical: '' as OptionalNumber,
    });
    useUnsavedChanges(() => editing.value && form.isDirty);

    /** Every figure, also one that has a limit and is no longer reported. */
    const figures = computed(() => [
        ...props.device.metrics.map(({ key, label, unit }) => ({
            key,
            label,
            unit,
        })),
        ...props.device.limits.filter(
            (limit) =>
                !props.device.metrics.some((item) => item.key === limit.key),
        ),
    ]);
    const unit = computed(() => {
        const figure = figures.value.find((item) => item.key === form.metric);

        return figure ? (units[figure.unit] ?? '') : '';
    });

    /** Fills the form with what is set for a figure. */
    function choose(metric: string) {
        const limit = props.device.limits.find((item) => item.key === metric);
        form.clearErrors();
        form.metric = metric;
        for (const { key } of bounds) form[key] = limit?.[key] ?? '';
        form.defaults();
    }

    function edit(metric: string) {
        choose(metric);
        editing.value = true;
    }

    function send(empty: boolean) {
        if (form.processing) return;
        form.transform((data) => ({
            metric: data.metric,
            ...Object.fromEntries(
                bounds.map(({ key }) => [
                    key,
                    empty ? null : optionalNumber(data[key]),
                ]),
            ),
        })).submit(limitsRoute([props.extension, props.device.uuid]), {
            preserveScroll: true,
            onSuccess: () => {
                form.defaults();
                editing.value = false;
            },
        });
    }

    return {
        bounds,
        editing,
        form,
        figures,
        unit,
        choose,
        edit,
        cancel: () => (editing.value = false),
        submit: () => send(false),
        remove: (metric: string) => {
            choose(metric);
            send(true);
        },
        /** The limits of a figure that are set, with their values. */
        shown: (limit: DeviceLimit) =>
            bounds.flatMap(({ key, label }) =>
                limit[key] === null
                    ? []
                    : [
                          {
                              key,
                              label,
                              value: formatMetric(limit[key], limit.unit),
                          },
                      ],
            ),
    };
}
