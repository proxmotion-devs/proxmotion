import { mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { defineComponent, nextTick, reactive } from 'vue';
import {
    useMaintenanceBanner,
    useMaintenanceControl,
} from './CustomerMaintenance';

const { submit, visit } = vi.hoisted(() => ({
    submit: vi.fn(),
    visit: vi.fn(),
}));
const props = reactive({
    locale: 'en',
    timezone: 'Europe/Istanbul',
    auth: { user: { permissions: [] as string[] } },
    customerMaintenance: {
        active: false,
        until: null as string | null,
        message: null,
    },
});

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props }),
    router: { visit },
    useForm: (fields: object) => ({ ...fields, submit }),
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, values?: { time: string }) => values?.time ?? key,
}));

afterEach(() => {
    vi.useRealTimers();
    vi.clearAllMocks();
    props.auth.user.permissions = [];
    props.customerMaintenance = { active: false, until: null, message: null };
});

it('shows the banner to staff in panel time and removes it at expiry on an open page', async () => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-12-22T12:00:00Z'));
    props.customerMaintenance = {
        active: true,
        until: '2026-12-22T12:01:00Z',
        message: null,
    };
    const view = mount(
        defineComponent({
            setup: useMaintenanceBanner,
            template:
                '<aside v-if="active">{{ duration }}<button v-if="canManage" @click="end" /></aside>',
        }),
    );
    expect(view.text()).toContain('3:01');
    expect(view.find('button').exists()).toBe(false);
    props.auth.user.permissions = ['maintenance.manage'];
    await nextTick();
    await view.get('button').trigger('click');
    expect(visit).toHaveBeenCalledWith(
        expect.objectContaining({ method: 'put' }),
        expect.objectContaining({ data: { active: false } }),
    );
    vi.advanceTimersByTime(60000);
    await nextTick();
    expect(view.find('aside').exists()).toBe(false);
    view.unmount();
});

it('only submits a start for a manager while inactive', () => {
    const view = mount(
        defineComponent({
            setup: useMaintenanceControl,
            template: '<div />',
        }),
    );
    view.vm.start();
    expect(submit).not.toHaveBeenCalled();
    props.auth.user.permissions = ['maintenance.manage'];
    view.vm.start();
    expect(submit).toHaveBeenCalledOnce();
    props.customerMaintenance.active = true;
    view.vm.start();
    expect(submit).toHaveBeenCalledOnce();
    view.unmount();
});
