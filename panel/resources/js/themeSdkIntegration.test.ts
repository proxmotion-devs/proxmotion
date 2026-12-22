import { mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { reactive, type App } from 'vue';
import type {
    AlertItem,
    DashboardProps,
    ServerDetailsProps,
} from '@proxmotion/theme-sdk';
import { installI18n } from '@/lib/i18n';
import Search from '@/components/admin/ServerQuickFind.vue';
import Bell from '@/components/admin/alerts/AlertBell.vue';

const page = reactive({
    url: '/admin/servers/demo',
    props: {
        locale: 'en',
        availableLocales: ['en', 'tr'],
        manageThemes: false,
        auth: { user: null as { permissions: string[] } | null },
        branding: { name: 'Sample panel' },
        alerts: [] as AlertItem[],
    },
});
const visit = vi.fn(),
    post = vi.fn(),
    restore = vi.fn(),
    reload = vi.fn();
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href.url??href"><slot/></a>',
    },
    router: {
        on: vi.fn(),
        visit: (...args: unknown[]) => visit(...args),
        post: (...args: unknown[]) => post(...args),
        delete: (...args: unknown[]) => restore(...args),
        reload: (...args: unknown[]) => reload(...args),
    },
    usePage: () => page,
    setLayoutProps: vi.fn(),
    usePoll: () => ({ start: vi.fn(), stop: vi.fn() }),
}));
vi.mock('@/lib/echo', () => ({ echo: () => null }));
const compass = import.meta.env.PANEL_THEME === 'compass';
const plugins = [(app: App) => installI18n(app, page.props.locale)];
afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.clearAllMocks();
    page.props.locale = 'en';
    page.props.alerts = [];
    page.props.auth.user = null;
});

it('resolves the selected search view and opens a keyboard selection', async () => {
    vi.useFakeTimers();
    vi.stubGlobal(
        'fetch',
        vi.fn().mockResolvedValue(
            Response.json({
                groups: [
                    {
                        type: 'page',
                        items: [{ key: 'settings.backups', label: 'Backups' }],
                    },
                ],
            }),
        ),
    );
    const view = mount(Search, { global: { plugins } });
    expect(view.find('[data-compass="search"]').exists()).toBe(compass);
    const input = view.get('input');
    await input.setValue('back');
    await vi.advanceTimersByTimeAsync(250);
    await input.trigger('keydown', { key: 'ArrowDown' });
    expect(view.get('[aria-selected=true]').text()).toContain('Backups');
    await view.get('form').trigger('submit');
    expect(visit.mock.calls[0][0].url).toBe('/admin/settings/backups');
    view.unmount();
});

it('uses the selected alert view to dismiss and restore in Turkish', async () => {
    page.props.locale = 'tr';
    page.props.alerts = [
        {
            key: 'failed-tasks',
            level: 'critical',
            count: 1,
            value: null,
            href: null,
            subjects: [],
            dismissed: false,
        },
    ];
    const open = { template: '<div><slot/></div>' };
    const view = mount(Bell, {
        global: {
            plugins,
            stubs: {
                DropdownMenu: open,
                DropdownMenuTrigger: open,
                DropdownMenuContent: open,
            },
        },
    });
    expect(view.find('[data-compass="alerts"]').exists()).toBe(compass);
    const click = (label: string) =>
        view
            .findAll('button')
            .find((b) => b.text() === label)!
            .trigger('click');
    await click('Yok say');
    expect(post.mock.calls[0][0]).toBe(
        '/admin/dashboard/attention/failed-tasks',
    );
    await view.vm.$nextTick();
    page.props.alerts[0].dismissed = true;
    await view.vm.$nextTick();
    await click('Tekrar göster');
    expect(restore.mock.calls[0][0]).toBe(post.mock.calls[0][0]);
    view.unmount();
});

it.runIf(compass)(
    'renders branding, filtered links, permissions and refresh through the independent dashboard',
    async () => {
        const Dashboard = (await import('@/pages/admin/Dashboard.vue')).default;
        const view = mount(Dashboard, {
            props: {
                nodeOptions: [],
                setup: {},
                live: { nodes: [] },
                disks: [],
                recentTasks: [],
                tasksQuery: { limit: 15, status: null, source: null },
                scope: null,
                range: 'hour',
                refreshSeconds: 60,
                scopedServers: {
                    active: 3,
                    suspended: 0,
                    busy: 1,
                    terminating: 0,
                    error: 0,
                },
            } as unknown as DashboardProps,
            global: { plugins },
        });
        expect(view.get('[data-compass=dashboard]').text()).toContain(
            'Sample panel',
        );
        expect(
            view.get('a[href="/admin/servers?status=active"]').text(),
        ).toContain('3');
        expect(view.find('a[href="/admin/updates"]').exists()).toBe(false);
        page.props.auth.user = { permissions: ['updates.manage'] };
        await view.vm.$nextTick();
        expect(view.find('a[href="/admin/updates"]').exists()).toBe(true);
        await view.get('button').trigger('click');
        expect(reload).toHaveBeenCalledOnce();
        view.unmount();
    },
);

it.runIf(compass)(
    'binds the independent confirmation dialog to the current VM',
    async () => {
        vi.stubGlobal(
            'fetch',
            vi
                .fn()
                .mockResolvedValue(Response.json({ stats: null, history: [] })),
        );
        const Details = (await import('@/pages/admin/servers/Show.vue'))
            .default;
        const server = {
            uuid: 'demo',
            hostname: 'demo.example',
            status: 'active',
            network_model: 'nat',
            cluster: { uuid: 'east', name: 'East' },
            addresses: [],
            billing_system: null,
        };
        const props = {
            server,
            power: 'running',
            scripts: [],
            scriptRuns: [],
            drifts: [],
            resourceOptions: { current: { package: '' }, packages: [] },
            addressPools: [],
            reinstallOptions: { osTemplates: [], apps: [] },
            reinstallLimit: {},
            moveOptions: { moves: [], refusal: null },
            diskMove: { targets: [], unavailable: null },
            tasks: [],
            apps: [],
            firewall: { rules: [] },
            sshKeys: { keys: [] },
            backups: { items: [] },
            snapshots: { items: [] },
        } as unknown as ServerDetailsProps;
        const view = mount(Details, {
            props,
            global: { plugins },
            attachTo: document.body,
        });
        const choose = () =>
            view
                .findAll('button')
                .find((b) => b.text() === 'Reboot')!
                .trigger('click');
        await choose();
        expect(view.get('dialog').text()).toContain('demo.example');
        await view.setProps({
            server: { ...props.server, uuid: 'next', hostname: 'next.example' },
        });
        expect(view.get('dialog').text()).toBe('');
        expect(visit).not.toHaveBeenCalled();
        await choose();
        await view.get('dialog button:last-child').trigger('click');
        expect(visit.mock.calls[0][0].url).toBe(
            '/admin/servers/next/power/reboot',
        );
        view.unmount();
    },
);
