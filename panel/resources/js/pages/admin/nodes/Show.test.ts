import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import CompassShow from '../../../../../themes/compass/pages/admin/nodes/Show.vue';
import type { HardwareDevice } from '@proxmotion/theme-sdk';
import Show from '@/pages/admin/nodes/Show.vue';
import type { LiveNode, NodeStorage } from '@/types/dashboard';

const visit = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    Link: {
        props: ['href'],
        template: '<a :href="href?.url ?? href"><slot /></a>',
    },
    setLayoutProps: vi.fn(),
    usePage: () => ({ props: { locale: 'en' } }),
    router: {
        visit: (...args: unknown[]) => visit(...args),
        reload: vi.fn(),
        on: vi.fn(() => vi.fn()),
    },
}));

const figures = (overrides: Partial<LiveNode> = {}): LiveNode => ({
    uuid: 'n1',
    name: 'pve1',
    cluster: { uuid: 'c1', name: 'dc1' },
    status: 'online',
    is_maintenance: false,
    read: true,
    error: null,
    cpu: 25,
    iowait: 4,
    iowait_alert: false,
    load: 2.5,
    cpus: 32,
    memory_used: 64 * 1024 ** 3,
    memory_total: 128 * 1024 ** 3,
    memory_sold: null,
    memory_overcommit: 1,
    vcpus_sold: null,
    cpu_mhz: null,
    cpu_model: null,
    cpu_total_mhz: null,
    cpu_used_mhz: null,
    ksm_bytes: null,
    net_in: 1000,
    net_out: 500,
    disk_read: null,
    disk_write: null,
    vms_running: 3,
    vms_stopped: 1,
    ...overrides,
});

const storage = (overrides: Partial<NodeStorage> = {}): NodeStorage => ({
    id: 1,
    name: 'local-lvm',
    type: 'lvmthin',
    is_shared: false,
    is_available: true,
    total_bytes: 100,
    used_bytes: 50,
    health: 'ok',
    health_problems: [],
    metadata_used_bytes: null,
    metadata_total_bytes: null,
    ...overrides,
});

const mountPage = (
    node: Partial<LiveNode> = {},
    storages = [storage()],
    component = Show,
    hardware: HardwareDevice[] = [],
) =>
    mount(component, {
        props: {
            hardware,
            node: {
                uuid: 'n1',
                name: 'pve1',
                status: 'online',
                is_maintenance: false,
                address: '192.0.2.10',
                disk_health_error: null,
                cpu_cores: 32,
                memory_bytes: 128 * 1024 ** 3,
                cluster: { uuid: 'c1', name: 'dc1' },
                location: { uuid: 'l1', name: 'Frankfurt' },
            },
            range: 'hour',
            refreshSeconds: 30,
            live: {
                collected_at: null,
                errors: [],
                nodes: [figures(node)],
                totals: {} as never,
            },
            history: [],
            recentTasks: [],
            servers: {
                total: 2,
                active: 2,
                suspended: 0,
                busy: 0,
                terminating: 0,
                error: 0,
            },
            disks: [],
            storages,
            thresholds: {
                memory: 85,
                iowait: 30,
                temperature_warning: 60,
                temperature_critical: 70,
            },
            storageThresholds: { warning: 85, critical: 95 },
            evacuation: { servers: [], targets: [] },
        },
        global: {
            stubs: { NodeEvacuationLinks: true },
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    Object.entries(replace ?? {}).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });

describe('Node page', () => {
    it.each([
        ['default', Show],
        ['compass', CompassShow],
    ] as const)(
        '%s shows parts, readings and permitted links',
        async (_, component) => {
            const device: HardwareDevice = {
                name: 'Rack UPS',
                uuid: 'u1',
                extension_key: null,
                read_at: '2026-12-28T10:00:00Z',
                status: 'ok',
                is_enabled: true,
                health: 'critical',
                parts: [
                    {
                        label: 'Inlet',
                        health: 'critical',
                        problem: 'Too warm.',
                    },
                ],
                metrics: [{ label: 'Load', value: 40, unit: 'percent' }],
            };
            const wrapper = mountPage({}, [storage()], component, [device]);
            const section = wrapper.get('[data-test="hardware"]');
            expect(section.text()).toContain('Rack UPS');
            expect(section.text()).toContain('Answers');
            expect(section.text()).toContain('Critical');
            expect(section.text()).toContain('Too warm.');
            expect(section.text()).toContain('40%');
            expect(section.find('a').exists()).toBe(false);
            await wrapper.setProps({
                hardware: [{ ...device, extension_key: 'ups' }],
            });
            expect(section.get('a').attributes('href')).toBe(
                '/admin/extensions/ups/devices/u1',
            );
            await wrapper.setProps({ hardware: [] });
            expect(wrapper.find('[data-test="hardware"]').exists()).toBe(false);
            wrapper.unmount();
        },
    );

    it('shows the node with its cluster and live figures', () => {
        const wrapper = mountPage();

        expect(wrapper.text()).toContain('dc1');
        expect(wrapper.text()).toContain('192.0.2.10');
        expect(wrapper.find('[data-test="node-memory"]').text()).toBe('50%');
        expect(
            wrapper.find('[data-test="node-memory"]').classes(),
        ).not.toContain('text-status-warning-text');
    });

    it('marks memory and I/O wait over their thresholds', () => {
        const wrapper = mountPage({
            memory_used: 110 * 1024 ** 3,
            iowait: 35,
        });

        expect(wrapper.find('[data-test="node-memory"]').classes()).toContain(
            'text-status-warning-text',
        );
        expect(wrapper.find('[data-test="node-iowait"]').classes()).toContain(
            'text-status-danger-text',
        );
    });

    it('turns a nearly full storage red with its usage', () => {
        const wrapper = mountPage({}, [storage({ used_bytes: 96 })]);
        const usage = wrapper.find('[data-test="storage-local-lvm"]');

        expect(usage.find('[data-test="storage-usage"]').classes()).toContain(
            'text-status-danger-text',
        );
        expect(usage.text()).toContain('96% of its space is used.');
    });

    it('reads only the live props for another range', async () => {
        const wrapper = mountPage();

        await wrapper.find('[data-test="range-week"]').trigger('click');

        expect(visit).toHaveBeenCalledWith(
            expect.objectContaining({ url: '/admin/nodes/n1?range=week' }),
            expect.objectContaining({
                only: expect.arrayContaining(['range', 'live', 'history']),
            }),
        );
    });
});
