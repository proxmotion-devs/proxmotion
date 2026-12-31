import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { defineComponent, reactive } from 'vue';
import { useExtensionDevice, type Props } from './Device';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({
    router: { visit },
    setLayoutProps: vi.fn(),
    usePage: () => ({ props: { locale: 'en', timezone: 'UTC' } }),
}));
vi.mock('@/composables/useLiveReload', () => ({ useLiveReload: vi.fn() }));

const page = (device = {}, more = {}) =>
    reactive({
        extension: { key: 'ups', name: 'UPS', state: 'ready', interval: 300 },
        device: {
            uuid: 'u1',
            name: 'Rack UPS',
            is_enabled: true,
            reading: false,
            read_at: '2026-12-28T10:00:00Z',
            about: { model: 'X1' },
            components: [],
            metrics: [
                { key: 'load', label: 'Load', value: 40, unit: 'percent' },
                { key: 'power', label: 'Power', value: 350, unit: 'watt' },
            ],
            ...device,
        },
        manage: true,
        confirmed: true,
        ...more,
    }) as unknown as Props;

const points = [
    { time: '2026-12-28T09:00:00Z', value: 40, low: 10, high: 60 },
    { time: '2026-12-28T10:00:00Z', value: 50, low: 45, high: 55 },
];
const request = vi.fn();

function open(props: Props) {
    let state!: ReturnType<typeof useExtensionDevice>;
    const wrapper = mount(
        defineComponent({
            setup() {
                state = useExtensionDevice(props);
                return () => null;
            },
        }),
    );

    return { state, wrapper };
}

beforeEach(() => {
    visit.mockReset();
    request.mockReset().mockResolvedValue({
        ok: true,
        json: async () => ({ points }),
    });
    vi.stubGlobal('fetch', request);
});
afterEach(() => vi.unstubAllGlobals());

it('shows the history of the chosen figure', async () => {
    const { state } = open(page());
    await flushPromises();
    expect(request.mock.calls[0][0]).toContain('metric=load&range=day');
    expect(state.points.value).toHaveLength(2);
    expect(state.extremes.value).toEqual({ low: 10, high: 60 });
    expect(state.scale.value).toEqual({ low: 40, high: 50 });
    expect(state.gapMs.value).toBe(750_000);
    state.range.value = 'week';
    // Two hours apart: the hour between them is missing.
    expect(state.gapMs.value).toBeLessThan(7_200_000);
    state.range.value = 'day';
    expect(state.about.value).toEqual([{ label: 'Model', value: 'X1' }]);

    state.metric.value = 'power';
    await Promise.resolve();
    expect(state.points.value).toEqual([]);
    await flushPromises();
    expect(request.mock.calls[1][0]).toContain('metric=power');
    expect(state.points.value).toHaveLength(2);
});

it('marks the missing readings around a drop in uptime without filling them', async () => {
    const { state } = open(page());
    await flushPromises();
    const end = state.to.value;
    const start = end - 893_000;
    request.mockResolvedValue({
        ok: true,
        json: async () => ({
            points: [start, end].map((time, i) => ({
                time: new Date(time).toISOString(),
                value: i ? 554 : 2173587,
            })),
        }),
    });
    await state.load();
    expect(state.gaps.value).toEqual([
        { start: state.from.value, end: start, labels: [] },
        { start, end, labels: [] },
    ]);
    expect(state.scale.value).toEqual({ low: 554, high: 2173587 });
});

it('loads again after a new reading and says when that failed', async () => {
    const props = page();
    const { state } = open(props);
    await flushPromises();
    request.mockResolvedValue({ ok: false, status: 500 });
    props.device.read_at = '2026-12-28T10:05:00Z';
    await flushPromises();
    expect(state.failed.value).toBe(true);
    expect(state.points.value).toEqual([]);
});

it('starts with the first figure once the device was read', async () => {
    const props = page({ metrics: [], read_at: null });
    const { state } = open(props);
    await flushPromises();
    expect(request).not.toHaveBeenCalled();
    props.device.metrics = [
        { key: 'load', label: 'Load', value: 1, unit: 'percent' },
    ] as never;
    await flushPromises();
    expect(state.metric.value).toBe('load');
    expect(request).toHaveBeenCalledOnce();
});

it('formats figures in their unit', () => {
    const { state } = open(page());
    const format = state.formatMetric;
    expect(format(41.26, 'celsius')).toBe('41.3 °C');
    expect(format(45, 'percent')).toBe('45%');
    expect(format(1024, 'bytes')).toBe('1 KiB');
    expect(format(1500, 'bytes_per_second')).toBe('1.5 KB/s');
    expect(format(90, 'seconds')).toBe('90 seconds');
    expect(format(864_000, 'seconds')).toBe('10 days');
    expect(format(7, 'count')).toBe('7');
    expect(format(null, 'watt')).toBe('—');
});

it.each([
    [{}, { state: 'disabled' }],
    [{ is_enabled: false }, {}],
    [{ reading: true }, {}],
])(
    'cannot read a device that is not read or is read already',
    (device, ext) => {
        const props = page(device);
        Object.assign(props.extension, ext);
        expect(open(props).state.readable.value).toBe(false);
    },
);

it('asks for the password before the device is changed or deleted', () => {
    const { state } = open(page({}, { confirmed: false }));
    state.edit();
    state.askRemove();
    expect(state.editing.value).toBe(false);
    expect(state.removing.value).toBe(false);
    expect(visit.mock.calls[0][0].url).toContain(
        'unlock-extensions?extension=ups',
    );
});
