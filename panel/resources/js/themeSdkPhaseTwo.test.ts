import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { expect, it, vi, afterEach } from 'vite-plus/test';
import { nextTick, reactive, type App } from 'vue';
import { installI18n } from '@/lib/i18n';
import {
    useRecentTasks,
    forgetMissingDisk,
    dismissDashboardAlerts,
    type NodeDisk,
    type AlertItem,
    type ReportsProps,
} from '@proxmotion/theme-sdk';
import Help from '@/pages/admin/Help.vue';
import Reports from '@/pages/admin/reports/Show.vue';
import ErrorPage from '@/pages/errors/Show.vue';
import Profile from '@/pages/settings/Profile.vue';
import Appearance from '@/pages/settings/Appearance.vue';
import Notifications from '@/pages/settings/Notifications.vue';

const user = {
    name: 'Operator',
    email: 'op@example.org',
    email_verified_at: null as string | null,
};
const page = reactive({
    props: {
        locale: 'en',
        availableLocales: ['en', 'tr'],
        auth: { user: null as typeof user | null },
        mustVerifyEmail: true,
        status: '',
    },
});
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => page,
    setLayoutProps: vi.fn(),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href.url??href"><slot/></a>',
    },
}));
const global = { plugins: [(app: App) => installI18n(app, 'en')] };
afterEach(() => {
    vi.restoreAllMocks();
    page.props.auth.user = null;
    page.props.status = '';
    localStorage.clear();
    window.history.replaceState({}, '', '/');
});

it('keeps recovery links private and restricts retries to temporary errors', async () => {
    const retry = vi.spyOn(router, 'reload').mockImplementation(() => {});
    const v = mount(ErrorPage, { props: { status: 403 }, global });
    expect(v.find('a,button').exists()).toBe(false);
    await v.setProps({ status: 503 });
    await v.get('button').trigger('click');
    expect(retry).toHaveBeenCalledOnce();
    page.props.auth.user = user;
    await nextTick();
    expect(v.get('a').attributes('href')).toBe('/admin');
    await v.setProps({ status: 404 });
    expect(v.find('button').exists()).toBe(false);
    v.unmount();
});

it('renders setup, help question anchors and linked OS choices and disposes listeners', async () => {
    window.history.replaceState(
        {},
        '',
        '/admin/help#template-guide-windows-nosysprep',
    );
    const remove = vi.spyOn(window, 'removeEventListener');
    const v = mount(Help, {
        props: {
            setup: {
                locations: true,
                clusters: false,
                ip_pools: false,
                os_templates: false,
                packages: false,
                billing_systems: false,
            },
            docsUrl: null,
        },
        global,
    });
    await nextTick();
    expect(v.find('a[href="/admin/locations"]').exists()).toBe(true);
    expect(v.get('#apps-own').text()).toContain('How do I add my own app?');
    expect(v.find('#template-guide-windows-nosysprep').exists()).toBe(true);
    v.unmount();
    expect(remove).toHaveBeenCalledWith('hashchange', expect.any(Function));
});

it('uses applied filters for CSV while a new report request is pending', async () => {
    const get = vi.spyOn(router, 'get').mockImplementation(() => {});
    const props: ReportsProps = {
        report: 'capacity',
        filters: { node: 1, empty: null },
        filterOptions: {
            node: {
                label: 'Node',
                all: 'All',
                options: [
                    { value: 1, label: 'A' },
                    { value: 2, label: 'B' },
                ],
            },
        },
        tables: [
            {
                key: 'nodes',
                title: 'Nodes',
                description: null,
                columns: [{ key: 'flag', type: 'boolean', label: 'Active' }],
                rows: [{ flag: true }],
                row_count: 1,
                totals: null,
            },
        ],
    };
    const v = mount(Reports, { props, global });
    expect(v.get('tbody').text()).toContain('Yes');
    await v.get('select').setValue('2');
    expect(get.mock.calls[0][0]).toEqual({
        method: 'get',
        url: '/admin/reports/capacity?node=2',
    });
    expect(v.get('a[download]').attributes('href')).toBe(
        '/admin/reports/capacity/nodes.csv?node=1',
    );
    await v.setProps({ filters: { node: 2 } });
    expect(v.get('a[download]').attributes('href')).toContain('node=2');
    v.unmount();
});

it('edits only profile fields and hides resend after verification', async () => {
    page.props.auth.user = { ...user };
    const patch = vi.spyOn(router, 'patch').mockImplementation(() => {});
    const v = mount(Profile, { global });
    expect(v.get('a').attributes('href')).toContain('verification');
    await v.get('input[name="name"]').setValue('Alex');
    await v.get('form').trigger('submit');
    expect(patch).toHaveBeenCalledWith(
        '/settings/profile',
        { name: 'Alex', email: user.email },
        expect.any(Object),
    );
    page.props.auth.user.email_verified_at = 'verified';
    await nextTick();
    expect(v.find('a').exists()).toBe(false);
    v.unmount();
});

it('saves notification choices from the supplied defaults and displays validation failures', async () => {
    const put = vi.spyOn(router, 'put').mockImplementation(() => {});
    const v = mount(Notifications, {
        props: {
            events: [{ value: 'failed', label: 'Failures' }],
            selected: ['failed'],
            verified: false,
            enabled: false,
        },
        global,
    });
    expect(v.text()).toContain('not verified');
    if (v.find('[role="checkbox"]').exists())
        await v.get('[role="checkbox"]').trigger('click');
    else await v.get('input[type="checkbox"]').setValue(false);
    await v.get('form').trigger('submit');
    expect(put).toHaveBeenCalledWith(
        '/settings/notifications',
        { events: [] },
        expect.any(Object),
    );
    put.mock.calls[0][2]?.onError?.({ events: 'Invalid event' });
    await nextTick();
    expect(v.text()).toContain('Invalid event');
    v.unmount();
});

it('persists the appearance selected by the active theme', async () => {
    const v = mount(Appearance, { global });
    await v
        .findAll('button')
        .find((b) => b.text().includes('Dark'))!
        .trigger('click');
    expect(localStorage.getItem('appearance')).toBe('dark');
    v.unmount();
});

it('saves the own theme of a user and sends no repeat', () => {
    const put = vi.spyOn(router, 'put').mockImplementation(() => {});
    const v = mount(Appearance, {
        global,
        props: {
            themes: [
                { key: 'default', name: 'Default', version: null },
                { key: 'harbor', name: 'Harbor', version: '1.0.0' },
            ],
            theme: null,
            panelTheme: 'Default',
            themeLocked: false,
        },
    });
    const harbor = v
        .findAll('button')
        .find((b) => b.text().includes('Harbor'))!;
    void harbor.trigger('click');
    expect(put).toHaveBeenCalledTimes(1);
    expect(put.mock.calls[0]![1]).toEqual({ theme: 'harbor' });
    // The current choice is not sent again.
    void v
        .findAll('button')
        .find((b) => b.text().includes('Same as the panel'))!
        .trigger('click');
    expect(put).toHaveBeenCalledTimes(1);
    v.unmount();
    put.mockRestore();
});

it('keeps task filters on expansion, dismisses alerts in order and protects present disks', () => {
    const reload = vi.spyOn(router, 'reload').mockImplementation(() => {});
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const tasks = useRecentTasks({
        query: { limit: 15, source: 'panel', status: 'failed' },
    });
    tasks.load({ limit: 30 });
    expect(reload.mock.calls[0][0]?.data).toEqual({
        tasks_limit: 30,
        tasks_source: 'panel',
        tasks_status: 'failed',
    });
    dismissDashboardAlerts([
        { key: 'failed-tasks' },
        { key: 'ip-pool' },
    ] as AlertItem[]);
    expect(post).toHaveBeenCalledOnce();
    expect(post.mock.calls[0][0]).toContain('failed-tasks');
    const success = post.mock.calls[0][2]?.onSuccess;
    expect(success).toBeTypeOf('function');
    if (success) Reflect.apply(success, undefined, []);
    expect(post.mock.calls[1][0]).toContain('ip-pool');
    forgetMissingDisk({ id: 2, is_present: true } as NodeDisk, vi.fn());
    expect(visit).not.toHaveBeenCalled();
    forgetMissingDisk({ id: 2, is_present: false } as NodeDisk, vi.fn());
    expect(visit.mock.calls[0][0]).toMatchObject({
        method: 'delete',
        url: expect.stringContaining('/2'),
    });
});
