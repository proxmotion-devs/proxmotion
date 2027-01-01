import { mount } from '@vue/test-utils';
import { router } from '@inertiajs/vue3';
import { describe, expect, it, vi } from 'vite-plus/test';
import CompassDashboard from '../../../../themes/compass/pages/admin/Dashboard.vue';
import Dashboard from '@/pages/admin/Dashboard.vue';
import type { AlertItem, LiveNode, StorageOverview } from '@/types/dashboard';

const visit = vi.fn();
const pageProps: { locale: string; alerts: AlertItem[] } = {
    locale: 'en',
    alerts: [],
};

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    Link: {
        props: ['href'],
        template: '<a :href="href?.url ?? href"><slot /></a>',
    },
    usePage: () => ({
        props: {
            ...pageProps,
            timezone: 'UTC',
            branding: { name: 'Panel' },
            availableLocales: ['en', 'tr'],
        },
    }),
    router: {
        post: vi.fn(),
        delete: vi.fn(),
        visit: (...args: unknown[]) => visit(...args),
        reload: vi.fn(),
        on: vi.fn(() => vi.fn()),
    },
}));

const stats = { locations: 2, clusters: 1 };

const alert = (overrides: Partial<AlertItem> = {}): AlertItem => ({
    key: 'failed-tasks',
    level: 'critical',
    count: 1,
    value: null,
    href: null,
    subjects: [],
    dismissed: false,
    ...overrides,
});

const servers = {
    total: 10,
    active: 8,
    suspended: 1,
    busy: 1,
    terminating: 0,
    error: 0,
};

const GIB = 1024 ** 3;

const storage: StorageOverview = {
    totals: {
        storages: 2,
        total_bytes: 1100 * GIB,
        used_bytes: 1000 * GIB,
        free_bytes: 100 * GIB,
        servers: 3,
        allocated_bytes: 60 * GIB,
        disks: 4,
        disk_bytes: 4000 * GIB,
        disk_health: 'warning',
        hottest_celsius: 52,
    },
    nodes: [
        {
            uuid: 'n1',
            name: 'pve1',
            cluster: 'dc1',
            status: 'online',
            total_bytes: 100 * GIB,
            used_bytes: 96 * GIB,
            disks: 2,
            disk_bytes: 2000 * GIB,
        },
        {
            uuid: 'n2',
            name: 'pve2',
            cluster: 'dc1',
            status: 'online',
            total_bytes: 1000 * GIB,
            used_bytes: 904 * GIB,
            disks: 2,
            disk_bytes: 2000 * GIB,
        },
    ],
    storages: [
        {
            id: 1,
            name: 'local-lvm',
            type: 'lvmthin',
            is_shared: false,
            is_available: true,
            total_bytes: 100 * GIB,
            used_bytes: 96 * GIB,
            health: 'ok',
            health_problems: [],
            metadata_used_bytes: null,
            metadata_total_bytes: null,
            node: { uuid: 'n1', name: 'pve1' },
            cluster: 'dc1',
            server_count: 3,
            allocated_bytes: 60 * GIB,
        },
    ],
};

const setup = {
    locations: true,
    clusters: true,
    ip_pools: true,
    os_templates: true,
    packages: true,
    billing_systems: true,
};

const node = (overrides: Partial<LiveNode> = {}): LiveNode => ({
    uuid: 'n1',
    name: 'pve1',
    cluster: { uuid: 'c1', name: 'Main' },
    status: 'online',
    is_maintenance: false,
    read: true,
    error: null,
    cpu: 12,
    iowait: 1,
    iowait_alert: false,
    load: 0.5,
    cpus: 16,
    cpu_mhz: 2000,
    cpu_model: 'Example CPU',
    cpu_total_mhz: 32000,
    cpu_used_mhz: 3840,
    memory_used: 40,
    memory_total: 100,
    memory_sold: 50,
    memory_overcommit: 1.5,
    vcpus_sold: 8,
    ksm_bytes: 0,
    net_in: 1000,
    net_out: 2000,
    disk_read: 0,
    disk_write: 0,
    vms_running: 3,
    vms_stopped: 1,
    ...overrides,
});

const live = (nodes: LiveNode[] = [node()]) => ({
    collected_at: '2026-12-13T10:00:00+00:00',
    errors: [],
    nodes,
    totals: {
        nodes: nodes.length,
        nodes_online: nodes.length,
        vms_running: 3,
        vms_stopped: 1,
        memory_used: 40,
        memory_total: 100,
        memory_sold: 50,
        ksm_bytes: 0,
        cpus: 16,
        vcpus_sold: 8,
        cpu_total_mhz: 32000,
        cpu_used_mhz: 3840,
        net_in: 1000,
        net_out: 2000,
        guest_net_in: 250,
        guest_net_out: 0,
    },
});

const thresholds = {
    memory: 85,
    iowait: 30,
    temperature_warning: 60,
    temperature_critical: 70,
};

const mountDashboard = (
    props: Record<string, unknown> = {},
    component = Dashboard,
) =>
    mount(component, {
        props: {
            setup,
            stats,
            scope: null,
            range: 'hour',
            nodeOptions: [
                { uuid: 'n1', name: 'pve1', cluster: 'Main', status: 'online' },
                {
                    uuid: 'n2',
                    name: 'pve2',
                    cluster: 'Main',
                    status: 'offline',
                },
            ],
            refreshSeconds: 30,
            live: live(),
            history: [],
            recentTasks: [],
            tasksQuery: { limit: 15, source: null, status: null },
            guestTraffic: [],
            scopedServers: servers,
            top: { packages: [], os_templates: [] },
            ipAddresses: {
                total: 100,
                used: 50,
                reserved: 2,
                percent: 52,
                warning: 80,
                critical: 90,
            },
            disks: [],
            storage,
            storageThresholds: { warning: 85, critical: 95 },
            thresholds,
            ...props,
        },
        global: {
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    replace
                        ? Object.entries(replace).reduce(
                              (text, [name, value]) =>
                                  text.replace(`:${name}`, value),
                              key,
                          )
                        : key,
            },
        },
    });

describe('Dashboard', () => {
    it.each([
        ['default', Dashboard],
        ['compass', CompassDashboard],
    ] as const)(
        '%s shows module status as plain text on the overview only',
        (_, component) => {
            const moduleWidgets = [
                {
                    name: 'Summary',
                    href: '/admin/modules/summary',
                    text: '<b>Ready</b>',
                },
            ];
            const wrapper = mountDashboard({ moduleWidgets }, component);
            const card = wrapper.get('[data-test="module-widgets"]');
            expect(card.text()).toContain('<b>Ready</b>');
            expect(card.find('b').exists()).toBe(false);
            expect(card.get('a').attributes('href')).toBe(
                '/admin/modules/summary',
            );
            const scoped = mountDashboard(
                { moduleWidgets, scope: 'n1' },
                component,
            );
            expect(scoped.find('[data-test="module-widgets"]').exists()).toBe(
                false,
            );
        },
    );

    it.each([
        ['default', Dashboard],
        ['compass', CompassDashboard],
    ] as const)('%s shows devices needing attention', (_, component) => {
        const wrapper = mountDashboard(
            {
                devices: {
                    counts: { ok: 20, warning: 1, critical: 0, unknown: 0 },
                    attention: [
                        {
                            uuid: 'u1',
                            name: 'Rack UPS',
                            extension_key: 'ups',
                            is_enabled: true,
                            status: 'denied',
                            health: 'warning',
                            read_at: '2026-12-28T10:00:00Z',
                            lost_storages: ['nas'],
                        },
                    ],
                },
            },
            component,
        );
        const card = wrapper.get('[data-test="device-summary"]');
        expect(card.text()).toContain('Healthy');
        expect(card.text()).toContain('20');
        expect(card.text()).toContain('Warning');
        expect(card.text()).toContain('Sign-in refused');
        expect(
            card.get('a[href="/admin/extensions/ups/devices/u1"]').text(),
        ).toContain('Rack UPS');
        wrapper.unmount();
    });

    it('omits the card without devices', () => {
        expect(
            mountDashboard().find('[data-test="device-summary"]').exists(),
        ).toBe(false);
    });

    it('shows no banner while nothing needs attention', () => {
        pageProps.alerts = [];

        expect(mountDashboard().find('[role="alert"]').exists()).toBe(false);
    });

    it('turns the banner red for a critical alert and leaves ignored ones out', () => {
        pageProps.alerts = [
            alert({ key: 'memory', level: 'warning' }),
            alert({ key: 'nodes-offline', level: 'critical', count: 2 }),
            alert({ key: 'drift', level: 'warning', dismissed: true }),
        ];
        const banner = mountDashboard().find(
            '[data-test="alert-banner-critical"]',
        );

        expect(banner.text()).toContain('Nodes not online');
        expect(banner.text()).toContain('Nodes short of memory');
        expect(banner.text()).not.toContain(
            'Differences between Proxmox and the panel',
        );
        pageProps.alerts = [];
    });

    it('is amber with warnings only', () => {
        pageProps.alerts = [
            alert({ key: 'ip-pool', level: 'warning', value: 93 }),
        ];
        const wrapper = mountDashboard();

        expect(
            wrapper.find('[data-test="alert-banner-warning"]').text(),
        ).toContain('93% of IPv4 addresses are in use');
        pageProps.alerts = [];
    });

    it('shows the setup steps until every one is done', () => {
        expect(mountDashboard().find('[data-test="setup"]').exists()).toBe(
            false,
        );

        const wrapper = mountDashboard({
            setup: { ...setup, ip_pools: false, billing_systems: false },
        });
        const section = wrapper.find('[data-test="setup"]');

        expect(section.text()).toContain('4 of 6 steps done.');
        // The first open step is the next one.
        expect(
            section
                .find('[data-test="setup-step-3"]')
                .attributes('aria-current'),
        ).toBe('step');
        expect(
            section
                .find('[data-test="setup-step-6"]')
                .attributes('aria-current'),
        ).toBeUndefined();
    });

    it('links the server counts to the filtered server list', () => {
        const wrapper = mountDashboard();
        const links = wrapper
            .find('[data-test="server-stats"]')
            .findAll('a')
            .map((link) => link.attributes('href'));

        expect(links).toContain('/admin/servers?status=suspended');
        expect(links).toContain('/admin/servers?status=error');
    });

    it('shows the nodes with memory over its threshold in red', () => {
        const wrapper = mountDashboard({
            live: live([
                node(),
                node({ uuid: 'n2', name: 'pve2', memory_used: 90 }),
            ]),
        });

        const memory = wrapper
            .find('[data-test="node-row-pve2"]')
            .find('[data-test="node-memory"]');
        expect(memory.classes()).toContain('text-status-danger-text');
        expect(
            wrapper
                .find('[data-test="node-row-pve1"]')
                .find('[data-test="node-memory"]')
                .classes(),
        ).not.toContain('text-status-danger-text');
    });

    it('marks sustained I/O wait', () => {
        const wrapper = mountDashboard({
            live: live([node({ iowait: 35, iowait_alert: true })]),
        });

        expect(wrapper.find('[data-test="node-iowait"]').classes()).toContain(
            'text-status-danger-text',
        );
    });

    it('adds up the storages and shows the room left on each node', async () => {
        const wrapper = mountDashboard();
        const section = wrapper.get('[data-test="storage-overview"]');

        expect(section.get('[data-test="storage-total"]').text()).toBe(
            '1.1 TiB',
        );
        expect(section.get('[data-test="storage-free"]').text()).toBe(
            '100 GiB',
        );
        expect(section.get('[data-test="storage-disks"]').text()).toContain(
            '3.9 TiB raw',
        );
        expect(section.get('[data-test="storage-node-pve1"]').text()).toContain(
            '4 GiB',
        );
        await section.get('[data-test="storage-toggle-pve1"]').trigger('click');
        expect(section.get('[data-test="storage-servers"]').text()).toBe(
            '3 servers · 60 GiB allocated',
        );
    });

    it('shows no node rows when one node is shown', () => {
        const wrapper = mountDashboard({ scope: 'n1' });

        expect(wrapper.find('[data-test="storage-nodes"]').exists()).toBe(
            false,
        );
    });

    it('turns the IP pool bar red at its alert level', () => {
        const wrapper = mountDashboard({
            ipAddresses: {
                total: 100,
                used: 90,
                reserved: 1,
                percent: 91,
                warning: 80,
                critical: 90,
            },
        });

        expect(
            wrapper.find('[data-test="ip-pool-percent"]').classes(),
        ).toContain('text-status-danger-text');
    });

    it('reads only the scoped props when another node is chosen', async () => {
        const wrapper = mountDashboard();

        await wrapper.find('[data-test="scope-pve1"]').trigger('click');

        expect(visit).toHaveBeenCalledWith(
            expect.objectContaining({ url: '/admin?scope=n1' }),
            expect.objectContaining({
                only: expect.arrayContaining(['live', 'history', 'disks']),
                preserveScroll: true,
            }),
        );
    });

    it('colours the chosen scope and each node by its status', () => {
        const wrapper = mountDashboard();

        expect(wrapper.find('[data-test="scope-all"]').classes()).toContain(
            'bg-primary',
        );
        expect(
            wrapper.find('[data-test="scope-status-pve1"]').classes(),
        ).toContain('bg-status-success-fill');
        expect(
            wrapper.find('[data-test="scope-status-pve2"]').classes(),
        ).toContain('bg-destructive');
    });

    it('counts the running VMs on Proxmox out of all of them', () => {
        const text = mountDashboard().find('[data-test="guest-stats"]').text();

        expect(text).toContain('VMs on Proxmox');
        expect(text).toContain('3 / 4 running');
        expect(text).toContain('ignored in the drift report');
    });

    it('shows the disks of the node shown instead of the nodes', () => {
        const wrapper = mountDashboard({ scope: 'n1' });

        expect(wrapper.find('[data-test="node-health"]').exists()).toBe(false);
        expect(wrapper.text()).toContain(
            'Disks of :node'.replace(':node', 'pve1'),
        );
    });

    it('lists panel and Proxmox tasks together', () => {
        const wrapper = mountDashboard({
            recentTasks: [
                {
                    source: 'proxmox',
                    id: 'UPID:1',
                    type: 'vzdump',
                    target: '101',
                    server: null,
                    node: 'pve1',
                    user: 'root@pam',
                    status: 'failed',
                    error: 'job errors',
                    started_at: '2026-12-13T09:00:00+00:00',
                    finished_at: '2026-12-13T09:01:00+00:00',
                },
                {
                    source: 'panel',
                    id: 't1',
                    type: 'create',
                    target: null,
                    server: { uuid: 's1', hostname: 'vps1.example.com' },
                    node: 'pve1',
                    user: null,
                    status: 'succeeded',
                    error: null,
                    started_at: '2026-12-13T08:00:00+00:00',
                    finished_at: '2026-12-13T08:03:00+00:00',
                },
            ],
        });

        const tasks = wrapper.find('[data-test="recent-tasks"]');
        expect(tasks.text()).toContain('Backup');
        expect(tasks.text()).toContain('job errors');
        expect(tasks.text()).toContain('vps1.example.com');
    });

    it('opens a task to show its details', async () => {
        const wrapper = mountDashboard({
            recentTasks: [
                {
                    source: 'proxmox',
                    id: 'UPID:pve1:1:vncshell',
                    type: 'vncshell',
                    target: null,
                    server: null,
                    node: 'pve1',
                    user: 'root@pam',
                    status: 'running',
                    error: null,
                    started_at: '2026-12-13T09:00:00+00:00',
                    finished_at: null,
                },
            ],
        });

        expect(
            wrapper
                .find('[data-test="task-details-UPID:pve1:1:vncshell"]')
                .exists(),
        ).toBe(false);
        await wrapper
            .get('[data-test="task-toggle-UPID:pve1:1:vncshell"]')
            .trigger('click');

        const details = wrapper.get(
            '[data-test="task-details-UPID:pve1:1:vncshell"]',
        );
        expect(details.text()).toContain('root@pam');
        expect(details.text()).toContain('UPID:pve1:1:vncshell');
        expect(details.text()).toContain('Running for');
        expect(details.text()).toContain('as long as its window stays open');
    });

    it('adds up the CPU clock, memory, storage and traffic of all nodes', async () => {
        const wrapper = mountDashboard();

        expect(wrapper.get('[data-test="capacity-cpu"]').text()).toContain(
            '3.8 GHz',
        );
        expect(wrapper.get('[data-test="capacity-cpu"]').text()).toContain(
            '32 GHz',
        );
        // The line, the servers' part and the rest.
        expect(wrapper.get('[data-test="guest-traffic-in"]').text()).toContain(
            '2 Kbps',
        );
        expect(wrapper.get('[data-test="interface-traffic"]').text()).toContain(
            '8 Kbps',
        );
        expect(wrapper.get('[data-test="other-traffic"]').text()).toContain(
            '6 Kbps',
        );
        expect(wrapper.find('[data-test="capacity-breakdown"]').exists()).toBe(
            false,
        );

        await wrapper.get('[data-test="capacity-cpu"]').trigger('click');

        expect(
            wrapper.get('[data-test="capacity-breakdown"]').text(),
        ).toContain('Example CPU');
    });

    it('lists the guests with the most traffic under the network card', async () => {
        const wrapper = mountDashboard({
            guestTraffic: [
                {
                    vmid: 120,
                    name: 'vps1',
                    node: 'pve1',
                    cluster: 'Main',
                    in: 125000,
                    out: 1000,
                    server: { uuid: 's1', hostname: 'vps1.example.com' },
                },
            ],
        });

        await wrapper.get('[data-test="capacity-network"]').trigger('click');

        const guests = wrapper.get('[data-test="guest-traffic"]');
        expect(guests.text()).toContain('vps1.example.com');
        expect(guests.text()).toContain('VMID 120');
        expect(guests.text()).toContain('1 Mbps');
    });

    it('says why the guest list is empty', async () => {
        const measuring = mountDashboard();
        await measuring.get('[data-test="capacity-network"]').trigger('click');
        expect(
            measuring.get('[data-test="guest-traffic-empty"]').text(),
        ).toContain('No guest traffic measured yet');

        const idle = live();
        idle.totals.vms_running = 0;
        const stopped = mountDashboard({ live: idle });
        await stopped.get('[data-test="capacity-network"]').trigger('click');
        expect(stopped.get('[data-test="guest-traffic-empty"]').text()).toBe(
            'No guest is running, so there is no guest traffic.',
        );
    });

    it('reads the tasks again with a filter or more of them', async () => {
        // oxlint-disable-next-line typescript/unbound-method -- a mocked function
        const reload = vi.mocked(router.reload);
        const tasks = Array.from({ length: 15 }, (_, index) => ({
            source: 'panel' as const,
            id: `t${index}`,
            type: 'create',
            target: null,
            server: null,
            node: 'pve1',
            user: null,
            status: 'succeeded' as const,
            error: null,
            started_at: '2026-12-13T08:00:00+00:00',
            finished_at: '2026-12-13T08:03:00+00:00',
        }));
        const wrapper = mountDashboard({ recentTasks: tasks });

        await wrapper.get('[data-test="task-status-failed"]').trigger('click');
        expect(reload).toHaveBeenLastCalledWith(
            expect.objectContaining({
                only: ['recentTasks', 'tasksQuery'],
                data: {
                    tasks_source: '',
                    tasks_status: 'failed',
                    tasks_limit: 15,
                },
            }),
        );

        await wrapper.get('[data-test="task-more"]').trigger('click');
        expect(reload).toHaveBeenLastCalledWith(
            expect.objectContaining({
                data: { tasks_source: '', tasks_status: '', tasks_limit: 30 },
            }),
        );
    });

    it('folds the recent tasks away', async () => {
        const wrapper = mountDashboard();

        expect(wrapper.find('[data-test="recent-tasks"]').exists()).toBe(true);
        await wrapper.get('[data-test="tasks-toggle"]').trigger('click');
        expect(wrapper.find('[data-test="recent-tasks"]').exists()).toBe(false);
        await wrapper.get('[data-test="tasks-toggle"]').trigger('click');
    });

    it('keeps the storage cards folded until a node is opened', async () => {
        const wrapper = mountDashboard();

        expect(wrapper.text()).not.toContain('local-lvm');
        await wrapper.get('[data-test="storage-toggle-pve1"]').trigger('click');
        expect(wrapper.text()).toContain('local-lvm');
    });
});
