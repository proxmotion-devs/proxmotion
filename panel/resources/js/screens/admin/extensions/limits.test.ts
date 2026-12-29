import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { defineComponent, reactive } from 'vue';
import { useDeviceLimits, type DeviceLimitsProps } from './limits';

const { submit } = vi.hoisted(() => ({ submit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { locale: 'en', timezone: 'UTC' } }),
    useForm: (data: Record<string, unknown>) => {
        let change = (value: unknown) => value;
        const form: Record<string, unknown> = reactive({
            ...data,
            errors: {},
            processing: false,
            isDirty: false,
            clearErrors: vi.fn(),
            defaults: vi.fn(),
            transform: (callback: typeof change) => {
                change = callback;

                return form;
            },
            submit: (route: { url: string }, options: object) =>
                submit(route.url, change(form), options),
        });

        return form;
    },
}));
vi.mock('@/lib/unsavedChanges', () => ({ useUnsavedChanges: vi.fn() }));

const props = {
    extension: 'hardware-monitor',
    manage: true,
    device: {
        uuid: 'u1',
        metrics: [
            { key: 'inlet', label: 'Inlet', value: 24, unit: 'celsius' },
            { key: 'fan', label: 'Fan', value: 4000, unit: 'rpm' },
        ],
        limits: [
            {
                key: 'inlet',
                label: 'Inlet',
                unit: 'celsius',
                low_critical: null,
                low_warning: 0,
                high_warning: 30,
                high_critical: null,
                reported: true,
                health: null,
            },
            {
                key: 'gone',
                label: 'Exhaust',
                unit: 'celsius',
                low_critical: null,
                low_warning: null,
                high_warning: 50,
                high_critical: null,
                reported: false,
                health: null,
            },
        ],
    },
} as unknown as DeviceLimitsProps;

function open() {
    let state!: ReturnType<typeof useDeviceLimits>;
    mount(
        defineComponent({
            setup() {
                state = useDeviceLimits(props);

                return () => null;
            },
        }),
    );

    return state;
}

beforeEach(() => submit.mockReset());

it('fills the form with the limits of the chosen figure', () => {
    const state = open();
    expect(state.figures.value.map((item) => item.key)).toEqual([
        'inlet',
        'fan',
        'gone',
    ]);
    state.edit('inlet');
    expect(state.editing.value).toBe(true);
    expect(state.form.low_warning).toBe(0);
    expect(state.form.high_warning).toBe(30);
    expect(state.form.high_critical).toBe('');
    state.choose('fan');
    expect(state.form.high_warning).toBe('');
    expect(state.shown(props.device.limits[0]).map(({ key }) => key)).toEqual([
        'low_warning',
        'high_warning',
    ]);
});

it('sends empty limits as null and removes all of them', () => {
    const state = open();
    state.edit('fan');
    state.form.low_critical = 500;
    state.submit();
    expect(submit.mock.calls[0][0]).toContain('/devices/u1/limits');
    expect(submit.mock.calls[0][1]).toEqual({
        metric: 'fan',
        low_critical: 500,
        low_warning: null,
        high_warning: null,
        high_critical: null,
    });
    submit.mock.calls[0][2].onSuccess();
    expect(state.editing.value).toBe(false);

    state.remove('inlet');
    expect(submit.mock.calls[1][1]).toEqual({
        metric: 'inlet',
        low_critical: null,
        low_warning: null,
        high_warning: null,
        high_critical: null,
    });
});
