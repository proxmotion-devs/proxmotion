import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { nextTick, reactive } from 'vue';
import { useEnergy, type EnergySummary, type Props } from './Index';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({
    router: { visit },
    usePage: () => ({ props: { locale: 'en' } }),
    useForm: (data: Record<string, unknown>) => {
        let start = { ...data };
        const form = reactive({
            ...data,
            isDirty: false,
            defaults: (next: Record<string, unknown>) => (start = { ...next }),
            reset: () => Object.assign(form, start),
            data: () =>
                Object.fromEntries(
                    Object.keys(data).map((key) => [
                        key,
                        (form as Record<string, unknown>)[key],
                    ]),
                ),
        });

        return form;
    },
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, values: Record<string, string> = {}) =>
        key.replace(/:(\w+)/g, (all, name) => values[name] ?? all),
}));
vi.mock('@/lib/unsavedChanges', () => ({ useUnsavedChanges: vi.fn() }));

const summary: EnergySummary = {
    kwh: '8.40',
    amounts: [
        {
            currency: 'TRY',
            kwh: '8.40',
            net: '83.16',
            vat: '16.63',
            gross: '99.79',
        },
        { currency: null, kwh: '1.00', net: null, vat: null, gross: null },
    ],
    coverage: 100,
    seconds: 86400,
    methods: ['measured', 'estimated'],
    last: null,
    projection: null,
    gap: true,
    reset: false,
    uncertain: false,
};
const page = { links: [], total: 1, current_page: 1, last_page: 1 };
const tariff = {
    uuid: 't1',
    name: 'Node · n1',
    target: 'node:n1',
    valid_from: '2027-01-01',
    timezone: 'UTC',
    currency: 'TRY',
    price: '9.90',
    vat: '20',
    inclusive: false,
    billing_day: 5,
    applied: true,
};
const props = {
    filters: { period: 'month', from: '2027-03-01', to: '2027-03-10' },
    timezone: 'UTC',
    today: '2027-03-10',
    daily: [
        { date: '2027-03-08', kwh: '4.20' },
        { date: '2027-03-09', kwh: '8.40' },
        { date: '2027-03-10', kwh: null },
    ],
    devices: {
        ...page,
        data: [
            {
                ...summary,
                uuid: 'd1',
                device: 'BMC',
                node: 'n1',
                location: 'Example',
                source: 'auto',
                figure: 'power.input_watts',
                from: '2027-03-01',
                choices: [{ value: '@outlet.1', label: 'Outlet' }],
            },
        ],
    },
    summary,
    editor: {
        targets: [{ value: 'node:n1', label: 'n1' }],
        tariffs: { ...page, data: [tariff] },
    },
} as unknown as Props;

beforeEach(() => visit.mockReset());

it('sends dates only with a custom range', () => {
    const { range, apply } = useEnergy(props);
    range.period = 'last';
    apply();
    expect(visit.mock.calls[0][0].url).toBe('/admin/energy?period=last');
});

it('keeps the dates of a custom range', () => {
    const { range, apply } = useEnergy(props);
    range.period = 'custom';
    apply();
    expect(visit.mock.calls[0][0].url).toBe(
        '/admin/energy?period=custom&from=2027-03-01&to=2027-03-10',
    );
});

it('scales the days and tells no data from zero', () => {
    const { bars } = useEnergy(props);
    expect(bars.value.map((bar) => bar.height)).toEqual([50, 100, 0]);
    expect(bars.value[2].text).toBe('2027-03-10 · No data');
});

it('never adds currencies and names what lowers the quality', () => {
    const { costs, quality, decimal } = useEnergy(props);
    expect(costs(summary)).toBe('99.79 TRY · 1.00 kWh unpriced');
    expect(quality(summary)).toBe('Measured · Estimated · Gap');
    expect(decimal(null)).toBe('—');
});

it('saves the chosen figure of a device', () => {
    const { selected, choices, saveSource } = useEnergy(props);
    expect(choices(props.devices.data[0]).map((c) => c.value)).toEqual([
        'auto',
        'none',
        '@outlet.1',
    ]);
    selected.d1 = '@outlet.1';
    saveSource(props.devices.data[0]);
    expect(visit.mock.calls[0][0]).toMatchObject({
        url: '/admin/energy/devices/d1',
        method: 'put',
    });
    expect(visit.mock.calls[0][1].data).toEqual({ source: '@outlet.1' });
});

it('follows new devices and sources but keeps an edit', async () => {
    const live = reactive(structuredClone(props)) as Props;
    const { selected } = useEnergy(live);
    selected.d1 = '@outlet.1';
    const [device] = live.devices.data;
    live.devices.data = [
        { ...device, source: 'none' },
        { ...device, uuid: 'd2', source: 'none' },
    ];
    await nextTick();
    expect(selected).toMatchObject({ d1: '@outlet.1', d2: 'none' });
    live.devices.data = [{ ...device, uuid: 'd2', source: 'auto' }];
    await nextTick();
    expect(selected.d2).toBe('auto');
});

it('asks before past costs change and sends only the answer to delete', () => {
    const { open, confirm, form, submit, mode } = useEnergy(props);
    open('add');
    expect(confirm.value).toBe(false);
    open('delete', props.editor!.tariffs.data[0]);
    expect(confirm.value).toBe(true);
    form.confirm = true;
    submit();
    expect(visit.mock.calls[0][0]).toMatchObject({
        url: '/admin/energy/tariffs/t1',
        method: 'delete',
    });
    expect(visit.mock.calls[0][1].data).toEqual({ confirm: true });
    visit.mock.calls[0][1].onSuccess();
    expect(mode.value).toBeNull();
});
