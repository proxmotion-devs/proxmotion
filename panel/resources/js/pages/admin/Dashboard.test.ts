import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import Dashboard from '@/pages/admin/Dashboard.vue';
import type { LiveNode } from '@/types/dashboard';

const visit = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    Link: {
        props: ['href'],
        template: '<a :href="href?.url ?? href"><slot /></a>',
    },
    usePage: () => ({ props: { locale: 'en' } }),
    router: {
        post: vi.fn(),
        delete: vi.fn(),
        visit: (...args: unknown[]) => visit(...args),
        reload: vi.fn(),
    },
}));

const stats = {
    locations: 2,
    clusters: 1,
    clusters_failing: 0,
    nodes: 3,
    nodes_online: 3,
    ip_addresses: 254,
    ip_addresses_reserved: 4,
    os_templates: 5,
    packages: 6,
    drifts: 0,
    storage_problems: 0,
};

const servers = { total: 10, active: 8, suspended: 1, busy: 1, error: 0 };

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
    },
});

const thresholds = {
    memory: 85,
    iowait: 30,
    temperature_warning: 60,
    temperature_critical: 70,
};

const mountDashboard = (props: Record<string, unknown> = {}) =>
    mount(Dashboard, {
        props: {
            setup,
            stats,
            servers,
            scope: null,
            range: 'hour',
            nodeOptions: [{ uuid: 'n1', name: 'pve1', cluster: 'Main' }],
            refreshSeconds: 30,
            live: live(),
            history: [],
            recentTasks: [],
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
            thresholds,
            usageViolations: [],
            usageViolationCount: 0,
            failedTasks: [],
            failedTaskCount: 0,
            dismissedAttention: [],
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
    it('says nothing needs attention when there are no problems', () => {
        const wrapper = mountDashboard();

        expect(wrapper.find('[data-test="attention-clear"]').exists()).toBe(
            true,
        );
        expect(wrapper.findAll('[data-test^="attention-"]')).toHaveLength(1);
    });

    it('claims nothing is fine before a cluster is connected', () => {
        const wrapper = mountDashboard({
            stats: { ...stats, clusters: 0, nodes: 0, nodes_online: 0 },
        });

        expect(wrapper.find('[data-test="attention-clear"]').exists()).toBe(
            false,
        );
        expect(
            wrapper.find('[data-test="attention-unchecked"]').text(),
        ).toContain('No Proxmox cluster is connected.');
    });

    it('says the clusters have no nodes yet before their first sync', () => {
        const wrapper = mountDashboard({
            stats: { ...stats, nodes: 0, nodes_online: 0 },
        });

        expect(
            wrapper.find('[data-test="attention-unchecked"]').text(),
        ).toContain('The connected clusters have no nodes yet.');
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

    it('lists only the problems that have a count', () => {
        const wrapper = mountDashboard({
            stats: { ...stats, drifts: 2, nodes_online: 2 },
            servers: { ...servers, error: 1 },
        });

        expect(wrapper.find('[data-test="attention-clear"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-test="attention-drift"]').text()).toContain(
            '2',
        );
        expect(
            wrapper.find('[data-test="attention-nodes-offline"]').text(),
        ).toContain('1');
        expect(
            wrapper.find('[data-test="attention-servers-error"]').exists(),
        ).toBe(true);
        expect(wrapper.find('[data-test="attention-storage"]').exists()).toBe(
            false,
        );
    });

    it('moves ignored problems under a summary and calls it clear when only they are left', () => {
        const wrapper = mountDashboard({
            stats: { ...stats, storage_problems: 4 },
            dismissedAttention: ['storage'],
        });

        expect(wrapper.find('[data-test="attention-storage"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-test="attention-clear"]').text()).toContain(
            'Everything left is ignored.',
        );
        expect(
            wrapper.find('[data-test="attention-ignored"]').text(),
        ).toContain('Ignored (1)');
        expect(
            wrapper.find('[data-test="attention-show-storage"]').exists(),
        ).toBe(true);
    });

    it('offers to ignore each problem', () => {
        const wrapper = mountDashboard({
            stats: { ...stats, storage_problems: 4 },
        });

        expect(
            wrapper.find('[data-test="attention-ignore-storage"]').exists(),
        ).toBe(true);
        expect(wrapper.find('[data-test="attention-ignored"]').exists()).toBe(
            false,
        );
    });

    it('shows failed tasks with their server, type and error', () => {
        const wrapper = mountDashboard({
            failedTasks: [
                {
                    uuid: 'task-1',
                    type: 'reinstall',
                    error: 'The guest agent did not answer.',
                    finished_at: '2026-11-03T10:00:00Z',
                    server: { uuid: 'server-1', hostname: 'vps1.example.com' },
                },
            ],
            failedTaskCount: 3,
        });

        const tasks = wrapper.find('[data-test="failed-tasks"]');
        expect(tasks.text()).toContain('vps1.example.com');
        expect(tasks.text()).toContain('Reinstall');
        expect(tasks.text()).toContain('The guest agent did not answer.');
        // The rest are one click away, in the operations report.
        const more = tasks.find('[data-test="failed-tasks-more"]');
        expect(more.text()).toBe('And 2 more in the operations report.');
        expect(more.attributes('href')).toBe(
            '/admin/reports/operations?days=7',
        );
        expect(
            wrapper.find('[data-test="attention-failed-tasks"]').text(),
        ).toContain('3');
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
        expect(tasks.text()).toContain('vzdump');
        expect(tasks.text()).toContain('job errors');
        expect(tasks.text()).toContain('vps1.example.com');
    });
});
