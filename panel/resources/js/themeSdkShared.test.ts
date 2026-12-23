import { enableAutoUnmount, mount } from '@vue/test-utils';
import { reactive, nextTick, type App } from 'vue';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { router } from '@inertiajs/vue3';
import { installI18n } from '@/lib/i18n';
import Staff from '../../themes/compass/layouts/AppLayout.vue';
import Guest from '../../themes/compass/layouts/AuthLayout.vue';
import Confirm from '../../themes/compass/components/admin/TypedConfirmDialog.vue';
import {
    useAccountMenu,
    useUnsavedChangesGuard,
    useUnsavedChanges,
} from '@proxmotion/theme-sdk';
const page = reactive({
    url: '/admin',
    props: {
        locale: 'en',
        availableLocales: ['en', 'tr'],
        auth: {
            user: { name: 'Staff', email: 'staff@example.test' } as {
                name: string;
                email: string;
                permissions?: string[];
            } | null,
        },
        branding: { name: 'Sample' },
        manageThemes: false,
        alerts: [],
    },
});
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => page,
    Link: {
        props: ['href'],
        template: '<a :href="href.url??href"><slot/></a>',
    },
}));
enableAutoUnmount(afterEach);
afterEach(() => {
    vi.restoreAllMocks();
    page.props.locale = 'en';
    page.props.auth.user = { name: 'Staff', email: 'staff@example.test' };
});
const global = {
    stubs: { ServerQuickFind: true, AlertBell: true },
    plugins: [(app: App) => installI18n(app, page.props.locale)],
};
it('restricts staff links and exposes skip navigation and logout', async () => {
    const flush = vi.spyOn(router, 'flushAll').mockImplementation(() => {});
    const view = mount(Staff, {
        global,
        props: { breadcrumbs: [{ href: '/admin', title: 'Dashboard' }] },
    });
    expect(view.get('a').attributes('href')).toBe('#main-content');
    expect(view.get('main').attributes('tabindex')).toBe('-1');
    expect(view.find('a[href="/admin/updates"]').exists()).toBe(false);
    page.props.auth.user!.permissions = ['updates.manage'];
    await nextTick();
    expect(view.find('a[href="/admin/updates"]').exists()).toBe(true);
    const menu = useAccountMenu();
    expect(menu.logout.method).toBe('post');
    await view.get('a[href="' + menu.logout.url + '"]').trigger('click');
    expect(flush).toHaveBeenCalledOnce();
    page.props.auth.user = null;
    await nextTick();
    expect(view.find('nav').exists()).toBe(false);
});
it.each(['en', 'tr'])(
    'renders the guest layout in %s without staff subscriptions',
    (locale) => {
        page.props.auth.user = null;
        page.props.locale = locale;
        const listen = vi.spyOn(router, 'on');
        const view = mount(Guest, { global, props: { title: 'Log in' } });
        expect(view.text()).toContain('Sample');
        expect(view.get('h1').text()).toBe(
            locale === 'tr' ? 'Giriş yap' : 'Log in',
        );
        expect(
            view
                .get('button[lang="' + locale + '"]')
                .attributes('aria-pressed'),
        ).toBe('true');
        expect(listen).not.toHaveBeenCalled();
    },
);
it('invalidates an open confirmation on an operation change', async () => {
    const view = mount(Confirm, {
        global,
        props: {
            server: 'a',
            hostname: 'vm',
            operation: 'terminate',
            description: 'Delete',
            title: 'Delete',
            label: 'Delete',
            submitLabel: 'Delete',
        },
    });
    await view.get('button').trigger('click');
    await view.get('input').setValue('VM');
    expect(
        view.findAll('button').at(-1)?.attributes('disabled'),
    ).toBeUndefined();
    await view.setProps({ operation: 'rebuild' });
    expect(view.get('input').element.value).toBe('');
    expect(view.get('dialog').attributes('open')).toBeUndefined();
});
it('cancels a pending destination and unsubscribes when the layout leaves', () => {
    const stop = vi.fn();
    const listen = vi.spyOn(router, 'on').mockReturnValue(stop);
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    let controls!: ReturnType<typeof useUnsavedChangesGuard>;
    const wrapper = mount({
        setup() {
            useUnsavedChanges(() => true);
            controls = useUnsavedChangesGuard();
            return {};
        },
        template: '<div/>',
    });
    const before = listen.mock.calls[0][1] as (event: CustomEvent) => void;
    const event = new CustomEvent('inertia:before', {
        cancelable: true,
        detail: {
            visit: {
                method: 'get',
                url: new URL('/other', window.location.href),
                only: [],
                except: [],
            },
        },
    });
    before(event);
    expect(event.defaultPrevented).toBe(true);
    controls.cancel();
    controls.leave();
    expect(visit).not.toHaveBeenCalled();
    wrapper.unmount();
    expect(stop).toHaveBeenCalledOnce();
});
