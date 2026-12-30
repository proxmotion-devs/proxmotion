import { useForm, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, reactive, ref, watch } from 'vue';
import { actionErrors } from '@/lib/actionErrors';
import { usePendingVisit } from '@/lib/pendingVisit';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import { destroy, index, source, store, update } from '@/routes/admin/energy';
import type { Option, Paginated } from '@/types/admin';

type Amount = {
    currency: string | null;
    kwh: string;
    net: string | null;
    vat: string | null;
    gross: string | null;
};

export type EnergySummary = {
    kwh: string | null;
    amounts: Amount[];
    coverage: number | null;
    seconds: number;
    methods: ('measured' | 'estimated')[];
    last: string | null;
    projection: string | null;
    gap: boolean;
    reset: boolean;
    uncertain: boolean;
};

type Device = EnergySummary & {
    uuid: string;
    device: string;
    node: string | null;
    location: string | null;
    source: string;
    figure: string | null;
    from: string;
    choices: Option[];
};

type Tariff = {
    uuid: string;
    name: string;
    target: string;
    valid_from: string;
    timezone: string;
    currency: string;
    price: string;
    vat: string;
    inclusive: boolean;
    billing_day: number;
    applied: boolean;
};

export type Props = {
    filters: { period: string; from: string; to: string };
    timezone: string;
    today: string;
    daily: { date: string; kwh: string | null }[];
    devices: Paginated<Device>;
    summary: EnergySummary;
    editor: { targets: Option[]; tariffs: Paginated<Tariff> } | null;
};

export function useEnergyFormat() {
    const page = usePage();
    function decimal(value: string | null, places = 2) {
        if (value === null) return '—';

        return new Intl.NumberFormat(page.props.locale, {
            minimumFractionDigits: places,
            maximumFractionDigits: places || 6,
        }).format(Number(value));
    }
    const quality = (row: EnergySummary) =>
        [
            row.methods.includes('measured') && trans('Measured'),
            row.methods.includes('estimated') && trans('Estimated'),
            row.gap && trans('Gap'),
            row.reset && trans('Counter reset'),
            row.uncertain && trans('Uncertain allocation'),
        ]
            .filter(Boolean)
            .join(' · ');

    const costs = (row: EnergySummary) =>
        row.amounts
            .map((amount) =>
                amount.currency === null
                    ? trans(':energy kWh unpriced', {
                          energy: decimal(amount.kwh),
                      })
                    : decimal(amount.gross) + ' ' + amount.currency,
            )
            .join(' · ');

    return { decimal, quality, costs };
}

export function useEnergy(props: Readonly<Props>) {
    const { visit, busy, pending } = usePendingVisit();
    const { decimal, quality, costs } = useEnergyFormat();
    const error = ref('');
    const errors = actionErrors((message) => (error.value = message));
    const range = reactive({ ...props.filters });
    const periods = computed(() => [
        { value: 'today', label: trans('Today') },
        { value: 'month', label: trans('This month') },
        { value: 'cycle', label: trans('This billing cycle') },
        { value: 'last', label: trans('Last month') },
        { value: 'custom', label: trans('Custom range') },
    ]);
    function apply() {
        error.value = '';
        const query =
            range.period === 'custom' ? { ...range } : { period: range.period };
        visit('period', index({ query }), {
            ...errors,
            preserveState: 'errors',
        });
    }

    const bars = computed(() => {
        const max = Math.max(0, ...props.daily.map((day) => Number(day.kwh)));
        return props.daily.map((day) => ({
            ...day,
            height: max ? (Number(day.kwh) * 100) / max : 0,
            text:
                day.date +
                ' · ' +
                (day.kwh === null
                    ? trans('No data')
                    : decimal(day.kwh) + ' kWh'),
        }));
    });
    const choices = (device: Device) => [
        { value: 'auto', label: trans('Automatic') },
        { value: 'none', label: trans('None') },
        ...device.choices,
    ];
    const selected = reactive<Record<string, string>>(
        Object.fromEntries(props.devices.data.map((d) => [d.uuid, d.source])),
    );
    // Devices that report energy for the first time, and sources saved by others, but never over an edit.
    watch(
        () => props.devices.data,
        (now, before) => {
            for (const device of now) {
                const known = before.find((d) => d.uuid === device.uuid);
                if (!known || selected[device.uuid] === known.source) {
                    selected[device.uuid] = device.source;
                }
            }
        },
    );
    function saveSource(device: Device) {
        error.value = '';
        visit(device.uuid, source(device.uuid), {
            data: { source: selected[device.uuid] },
            ...errors,
        });
    }

    const editing = ref<Tariff | null>(null);
    const mode = ref<'add' | 'edit' | 'delete' | null>(null);
    const form = useForm({
        target: '',
        valid_from: props.today,
        currency: '',
        price: '',
        vat: '0',
        billing_day: 1,
        inclusive: false,
        confirm: false,
    });
    useUnsavedChanges(
        () =>
            (mode.value !== null && form.isDirty) ||
            props.devices.data.some(
                (device) => selected[device.uuid] !== device.source,
            ),
    );

    function open(action: 'add' | 'edit' | 'delete', tariff?: Tariff) {
        error.value = '';
        editing.value = tariff ?? null;
        form.defaults({
            target: tariff?.target ?? props.editor?.targets[0]?.value ?? '',
            valid_from: tariff?.valid_from ?? props.today,
            price: tariff?.price ?? '',
            currency: tariff?.currency ?? '',
            vat: tariff?.vat ?? '0',
            billing_day: tariff?.billing_day ?? 1,
            inclusive: tariff?.inclusive ?? false,
            confirm: false,
        });
        form.reset();
        mode.value = action;
    }

    const confirm = computed(
        () =>
            editing.value !== null &&
            (editing.value.applied || form.valid_from <= props.today),
    );
    function close() {
        mode.value = null;
        editing.value = null;
        error.value = '';
    }
    function submit() {
        const tariff = editing.value;
        const deleting = mode.value === 'delete';
        const route =
            tariff === null
                ? store()
                : deleting
                  ? destroy(tariff.uuid)
                  : update(tariff.uuid);
        error.value = '';
        visit('tariff', route, {
            data: deleting ? { confirm: form.confirm } : form.data(),
            ...errors,
            onSuccess: close,
        });
    }

    return {
        periods,
        range,
        apply,
        bars,
        selected,
        choices,
        saveSource,
        pending,
        busy,
        error,
        editing,
        form,
        mode,
        confirm,
        open,
        submit,
        close,
        decimal,
        quality,
        costs,
    };
}
