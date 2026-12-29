import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useFormatters } from '@/composables/useFormatters';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import { certificate as readCertificate } from '@/routes/admin/extensions';
import { store, update } from '@/routes/admin/extensions/devices';
import type { StatusTone, StorageHealth } from '@/types/admin';

export type DeviceStatus =
    | 'waiting'
    | 'ok'
    | 'blocked'
    | 'unreachable'
    | 'denied'
    | 'failed'
    | 'crashed';

/** A device an extension reads (docs/adr/0109 §9). */
export type ExtensionDevice = {
    uuid: string;
    name: string;
    host: string;
    port: number;
    node: { uuid: string; name: string } | null;
    location: { uuid: string; name: string } | null;
    /** The administrator who looks after it. */
    responsible: { id: string; name: string } | null;
    is_enabled: boolean;
    status: DeviceStatus;
    /** Why the last reading gave nothing. */
    error: string | null;
    health: StorageHealth;
    /** The last reading that succeeded. */
    read_at: string | null;
    attempted_at: string | null;
    /** It is read now or within a minute. */
    reading: boolean;
};

type SettingValue = string | number | boolean | null;

export type DeviceComponent = {
    kind: string;
    id: string;
    label: string;
    /** What the device itself calls it (slot, sensor or name). */
    native: string | null;
    health: StorageHealth;
    problem: string | null;
    details: { label: string; value: string | number | boolean }[];
};

export type DeviceMetric = {
    key: string;
    label: string;
    value: number;
    unit: string;
    component: string | null;
};

/** What an administrator set for one figure (docs/adr/0109 §15). */
export type DeviceLimit = {
    key: string;
    label: string;
    unit: string;
    low_critical: number | null;
    low_warning: number | null;
    high_warning: number | null;
    high_critical: number | null;
    /** False once the device no longer reports the figure. */
    reported: boolean;
    /** Null while the figure keeps within its limits. */
    health: StorageHealth | null;
};

/** An entry of the event log the device keeps itself. */
export type DeviceEvent = {
    time: string | null;
    severity: 'info' | 'warning' | 'critical';
    message: string;
};

export const eventSeverities: Record<
    DeviceEvent['severity'],
    { label: string; tone: StatusTone }
> = {
    info: { label: 'Information', tone: 'neutral' },
    warning: { label: 'Warning', tone: 'warning' },
    critical: { label: 'Critical', tone: 'danger' },
};

export type ExtensionDeviceDetails = ExtensionDevice & {
    username: string;
    has_password: boolean;
    public_key: string | null;
    settings: Record<string, SettingValue>;
    about: Partial<
        Record<'vendor' | 'model' | 'serial' | 'firmware' | 'name', string>
    >;
    components: DeviceComponent[];
    metrics: DeviceMetric[];
    limits: DeviceLimit[];
    /** The newest first; null when the extension does not read the log. */
    events: DeviceEvent[] | null;
    /** Answered readings in per cent; null without a reading. */
    availability: Record<'day' | 'week' | 'month', number | null>;
};

export type DeviceFormOptions = {
    scheme: 'http' | 'https';
    port: number;
    auth: 'none' | 'basic' | 'digest' | 'form';
    settings: {
        key: string;
        type: 'text' | 'number' | 'boolean' | 'select';
        label: string;
        required: boolean;
        default: SettingValue;
        options: string[];
    }[];
    nodes: { value: string; label: string }[];
    locations: { value: string; label: string }[];
    responsibles: { value: string; label: string }[];
};

/** The certificate a device showed when it was asked. */
export type DeviceCertificate = {
    host: string;
    port: number;
    public_key: string;
    fingerprint: string;
    subject: string;
    expires_at: string | null;
};

export const statuses: Record<
    DeviceStatus,
    { label: string; tone: StatusTone }
> = {
    waiting: { label: 'Not read yet', tone: 'neutral' },
    ok: { label: 'Answers', tone: 'success' },
    blocked: { label: 'Cannot be read', tone: 'danger' },
    unreachable: { label: 'Not reachable', tone: 'danger' },
    denied: { label: 'Sign-in refused', tone: 'danger' },
    failed: { label: 'Reading failed', tone: 'danger' },
    crashed: { label: 'Extension failed', tone: 'danger' },
};

/** Badge of a device (English key). */
export function deviceStatus(
    device: Pick<ExtensionDevice, 'is_enabled' | 'status'>,
): { label: string; tone: StatusTone } {
    return device.is_enabled
        ? statuses[device.status]
        : { label: 'Paused', tone: 'neutral' };
}

export const metricSuffixes: Record<string, string> = {
    celsius: '°C',
    rpm: 'rpm',
    watt: 'W',
    kwh: 'kWh',
    volt: 'V',
    ampere: 'A',
};

/** A figure of a device in its unit and the page's language. */
export function useMetricFormat() {
    const { formatNumber, formatPercent, formatBytes, formatByteRate } =
        useFormatters();
    const page = usePage();

    function duration(seconds: number): string {
        const [unit, size] =
            seconds >= 172800
                ? (['day', 86400] as const)
                : seconds >= 7200
                  ? (['hour', 3600] as const)
                  : seconds >= 120
                    ? (['minute', 60] as const)
                    : (['second', 1] as const);

        return new Intl.NumberFormat(page.props.locale, {
            style: 'unit',
            unit,
            unitDisplay: 'long',
            maximumFractionDigits: 1,
        }).format(seconds / size);
    }

    return (value: number | null, unit: string): string => {
        if (value === null) return '—';
        switch (unit) {
            case 'percent':
                return formatPercent(value);
            case 'bytes':
                return formatBytes(value);
            case 'bytes_per_second':
                return formatByteRate(value);
            case 'seconds':
                return duration(value);
            default:
                return metricSuffixes[unit]
                    ? `${formatNumber(value)} ${metricSuffixes[unit]}`
                    : formatNumber(value);
        }
    };
}

export type DeviceFormProps = {
    /** Key of the extension. */
    extension: string;
    options: DeviceFormOptions;
    certificate: DeviceCertificate | null;
    /** Leave it out to add a device. */
    device?: ExtensionDeviceDetails;
};

/** The form that adds or changes a device. */
export function useDeviceForm(
    props: Readonly<DeviceFormProps>,
    done: () => void,
) {
    const device = props.device;
    const form = useForm({
        name: device?.name ?? '',
        host: device?.host ?? '',
        port: device?.port ?? props.options.port,
        username: device?.username ?? '',
        // Never sent to the browser: empty keeps the saved one.
        password: '',
        public_key: device?.public_key ?? '',
        node: device?.node?.uuid ?? '',
        location: device?.location?.uuid ?? '',
        responsible: device?.responsible?.id ?? '',
        is_enabled: device?.is_enabled ?? true,
        settings: Object.fromEntries(
            props.options.settings.map((field) => [
                field.key,
                device?.settings[field.key] ??
                    field.default ??
                    (field.type === 'boolean' ? false : ''),
            ]),
        ) as Record<string, string | number | boolean>,
    });
    useUnsavedChanges(() => form.isDirty);

    /** Also whoever is saved and cannot sign in any more. */
    const responsibles = computed(() => {
        const current = device?.responsible;
        const listed = props.options.responsibles;

        return current && !listed.some((item) => item.value === current.id)
            ? [...listed, { value: current.id, label: current.name }]
            : listed;
    });

    const signsIn = computed(() => props.options.auth !== 'none');
    /** What the device showed, while the address is still the one asked. */
    const found = computed(() =>
        props.certificate !== null &&
        props.certificate.host === form.host.trim().toLowerCase() &&
        props.certificate.port === Number(form.port)
            ? props.certificate
            : null,
    );
    const pinned = computed(
        () =>
            found.value !== null && found.value.public_key === form.public_key,
    );

    function askCertificate() {
        if (form.processing || form.host.trim() === '') return;
        form.clearErrors('public_key', 'host', 'port');
        form.processing = true;
        router.post(
            readCertificate(props.extension).url,
            { host: form.host, port: form.port },
            {
                preserveScroll: true,
                preserveState: true,
                onError: (errors) => form.setError(errors as never),
                onFinish: () => {
                    form.processing = false;
                },
            },
        );
    }

    function trust() {
        if (found.value) form.public_key = found.value.public_key;
    }

    function submit() {
        if (form.processing) return;
        form.submit(
            device
                ? update([props.extension, device.uuid])
                : store(props.extension),
            {
                preserveScroll: true,
                onSuccess: () => {
                    form.defaults();
                    done();
                },
            },
        );
    }

    /** The error of a field the extension declares. */
    const settingError = (key: string): string | undefined =>
        (form.errors as Record<string, string | undefined>)[`settings.${key}`];

    return {
        form,
        signsIn,
        responsibles,
        found,
        pinned,
        askCertificate,
        trust,
        submit,
        settingError,
    };
}
