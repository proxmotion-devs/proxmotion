import { flushPromises, mount } from '@vue/test-utils';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import type { App } from 'vue';
import { installI18n } from '@/lib/i18n';
import Devices from '@/pages/admin/devices/Index.vue';
import Device from '@/pages/admin/extensions/Device.vue';
import Index from '@/pages/admin/extensions/Index.vue';
import Show from '@/pages/admin/extensions/Show.vue';
import Reports from '@/pages/admin/reports/Show.vue';
import Health from '@/pages/admin/SystemHealth.vue';
import CompassDevices from '../../../../../themes/compass/pages/admin/devices/Index.vue';
import CompassDevice from '../../../../../themes/compass/pages/admin/extensions/Device.vue';
import CompassIndex from '../../../../../themes/compass/pages/admin/extensions/Index.vue';
import CompassShow from '../../../../../themes/compass/pages/admin/extensions/Show.vue';
import CompassReports from '../../../../../themes/compass/pages/admin/reports/Show.vue';
import CompassHealth from '../../../../../themes/compass/pages/admin/SystemHealth.vue';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href?.url ?? href"><slot /></a>',
    },
    setLayoutProps: vi.fn(),
    usePoll: vi.fn(),
    usePage: () => ({ props: { locale: 'en', timezone: 'UTC' } }),
    router: { visit: vi.fn(), reload: vi.fn(), on: vi.fn(() => vi.fn()) },
}));
vi.mock('@/composables/useLiveReload', () => ({ useLiveReload: vi.fn() }));

const device = {
    uuid: 'u1',
    name: 'Rack UPS',
    host: 'ups.example.com',
    port: 443,
    node: null,
    location: null,
    is_enabled: true,
    status: 'ok',
    error: null,
    health: 'critical',
    read_at: '2026-12-28T10:00:00Z',
    attempted_at: '2026-12-28T10:00:00Z',
    reading: false,
};
const details = {
    ...device,
    username: 'monitor',
    has_password: true,
    public_key: null,
    settings: {},
    about: { model: 'X1' },
    components: [
        {
            kind: 'temperature',
            id: 'inlet',
            label: 'Inlet',
            native: 'Sensor A',
            health: 'warning',
            problem: 'Too warm.',
            details: [{ label: 'Slot', value: 2 }],
        },
    ],
    metrics: [
        {
            key: 'inlet',
            label: 'Inlet',
            value: 24,
            unit: 'celsius',
            component: 'inlet',
        },
        {
            key: 'load',
            label: 'Load',
            value: 40,
            unit: 'percent',
            component: null,
        },
    ],
    limits: [
        {
            key: 'inlet',
            label: 'Inlet',
            unit: 'celsius',
            low_critical: null,
            low_warning: null,
            high_warning: 23,
            high_critical: 40,
            reported: true,
            health: 'warning',
        },
    ],
    events: [
        { time: null, severity: 'critical', message: 'Fan 1 has failed.' },
        { time: null, severity: 'warning', message: 'High load.' },
        { time: null, severity: 'info', message: 'Started.' },
    ],
    responsible: { id: '7', name: 'Robin Example' },
    availability: { day: 100, week: 99.87, month: null },
};
const open = (page: unknown, props: object) =>
    mount(page as never, {
        props: props as never,
        global: { plugins: [(app: App) => installI18n(app, 'en')] },
    });

beforeEach(() =>
    vi.stubGlobal(
        'fetch',
        vi.fn().mockResolvedValue({
            ok: true,
            json: async () => ({
                points: [
                    {
                        time: '2026-12-28T09:00:00Z',
                        value: 20,
                        low: 18,
                        high: 22,
                    },
                    {
                        time: '2026-12-28T10:00:00Z',
                        value: 24,
                        low: 23,
                        high: 25,
                    },
                ],
            }),
        }),
    ),
);
afterEach(() => vi.unstubAllGlobals());

// Type checking does not see wrong calls in templates, so these draw the
// pages with a device that was read.
describe.each([
    ['default', Show, Device],
    ['compass', CompassShow, CompassDevice],
])('%s', (_, ShowPage, DevicePage) => {
    it('draws an extension with its devices', () => {
        const text = open(ShowPage, {
            extension: {
                key: 'ups',
                name: 'UPS',
                version: '1.0.0',
                state: 'ready',
                enabled: true,
                problem: null,
                details: null,
                previous: {
                    version: '0.9.0',
                    problems: [
                        {
                            key: 'It needs a newer version of the panel.',
                            params: {},
                        },
                    ],
                    unencrypted: false,
                },
            },
            devices: { data: [device], links: [], total: 1, last_page: 1 },
            form: null,
            certificate: null,
            manage: true,
            confirmed: true,
        }).text();
        expect(text).toContain('View device');
        expect(text).toContain('Rack UPS');
        expect(text).toContain('Critical');
        expect(text).toContain('Answers');
        expect(text).toContain('Go back to version 0.9.0');
        expect(text).toContain('It needs a newer version of the panel.');
    });

    const deviceProps = {
        extension: { key: 'ups', name: 'UPS', state: 'ready', interval: 300 },
        device: details,
        storages: [],
        storage_choices: null,
        troubles: [
            {
                uuid: 't1',
                subject: 'Rack NAS does not answer',
                severity: 'warning',
                first_at: '2026-12-29T10:00:00Z',
                resolved_at: null,
                incident: 'i1',
                related: [],
            },
        ],
        form: null,
        certificate: null,
        manage: true,
        confirmed: true,
    };

    it('draws a device with its parts and figures', async () => {
        const page = open(DevicePage, deviceProps);
        await flushPromises();
        expect(page.text()).toContain(
            'No storage of Proxmox uses this device.',
        );
        expect(page.text()).toContain('7 days 99.9%');
        expect(page.text()).toContain('Critical');
        const trouble = page.get('[data-test=troubled-parts] li').text();
        for (const text of ['Inlet', 'Sensor A', 'Warning', 'Too warm.']) {
            expect(trouble).toContain(text);
        }
        const figures = page.get('[data-test=device-figures]');
        expect(figures.text()).toContain('40%');
        expect(figures.text()).not.toContain('Inlet');
        const summary = page.get('[data-test=device-parts] summary').text();
        expect(summary).toContain('1 with a problem');
        expect(summary.match(/24 °C/g)).toHaveLength(1);
        expect(page.text()).toContain('24 °C');
        const metric = page.get('select[aria-label="Figure"]');
        expect(metric.find('optgroup').exists()).toBe(false);
        expect(metric.findAll('option').map((item) => item.text())).toEqual([
            'Inlet',
            'Load',
        ]);
        expect(
            page.get('select[aria-label="Range"]').findAll('option'),
        ).toHaveLength(4);
        expect(page.text()).toContain('Lowest 18%, highest 25%');
        await metric.setValue('inlet');
        await flushPromises();
        expect(page.text()).toContain('Lowest 18 °C, highest 25 °C');
        expect(page.text()).toContain('Warning at or above: 23 °C');
        const log = page.get('[data-test=event-log]');
        expect(log.attributes('open')).toBeUndefined();
        expect(log.get('summary').text()).toContain(
            'Entries: 3 · Warning or critical: 2',
        );
        log.element.setAttribute('open', '');
        expect(page.text()).toContain('Fan 1 has failed.');
        expect(page.text()).toContain('Time unknown');
        page.unmount();
    });

    it('keeps open groups and part details with their ids after a reading', async () => {
        const outlet = {
            ...details.components[0],
            id: 'outlet',
            label: 'Outlet',
            native: 'Outlet',
            health: 'ok',
            problem: null,
        };
        const device = {
            ...details,
            components: [...details.components, outlet],
            metrics: [
                details.metrics[0],
                {
                    ...details.metrics[0],
                    key: 'outlet',
                    label: 'Outlet',
                    component: 'outlet',
                    value: 17,
                },
            ],
        };
        const page = open(DevicePage, { ...deviceProps, device });
        await flushPromises();
        expect(page.find('[data-test=device-figures]').exists()).toBe(false);
        expect(page.find('select[aria-label="Figure"]').exists()).toBe(true);
        const groups = page.get('[data-test=device-parts]');
        const group = groups.get('details');
        expect(group.attributes('open')).toBeUndefined();
        expect(group.get('summary').text()).toContain('17 °C – 24 °C');
        group.element.setAttribute('open', '');
        const [inlet, other] = group.findAll('li');
        expect(other.text().match(/Outlet/g)).toHaveLength(1);
        expect(other.text()).not.toContain('Healthy');
        expect(other.text()).toContain('17 °C');
        const nested = inlet.get('details');
        expect(nested.attributes('open')).toBeUndefined();
        nested.element.setAttribute('open', '');
        expect(nested.get('dt').text()).toBe('Slot');

        await page.setProps({
            device: {
                ...device,
                components: [
                    { ...outlet, kind: 'memory', id: 'dimm' },
                    outlet,
                    { ...details.components[0], label: 'New inlet' },
                ],
            },
        } as never);
        const expanded = groups.findAll('details[open]');
        expect(expanded).toHaveLength(2);
        expect(expanded[0].get('summary').text()).toContain('Temperatures');
        expect(expanded[1].get('summary').text()).toContain('New inlet');
        page.unmount();
    });

    it('summarizes memory without treating missing states as trouble', () => {
        const page = open(DevicePage, {
            ...deviceProps,
            device: {
                ...details,
                health: 'ok',
                components: Array.from({ length: 16 }, (_, i) => ({
                    kind: 'memory',
                    id: String(i),
                    label: `DIMM ${i}`,
                    native: null,
                    health: i < 2 ? 'unknown' : 'ok',
                    problem: null,
                    details: [],
                })),
                metrics: [],
                limits: [],
                events: [],
            },
        });
        expect(page.find('[data-test=troubled-parts]').exists()).toBe(false);
        const groups = page.get('[data-test=device-parts]');
        expect(groups.findAll('details')).toHaveLength(1);
        const summary = groups.get('summary').text();
        expect(summary).toContain('Memory');
        expect(summary).toContain('(16)');
        expect(summary).toContain('2 without a reported state');
        expect(summary).toContain('Healthy');
        expect(summary).not.toContain('with a problem');
        expect(groups.findAll('li')).toHaveLength(16);
        expect(groups.get('li').text()).toContain('Unknown');
        expect(page.get('[data-test=event-log]').text()).toContain(
            'The log is empty.',
        );
        page.unmount();
    });
});

describe.each([
    ['default', Index],
    ['compass', CompassIndex],
])('the list of %s', (_theme, page) => {
    const facts = {
        key: 'ups',
        name: 'UPS',
        version: '1.0.0',
        publisher: 'example',
        fingerprint: 'ab12',
        category: 'power',
        description: 'Reads it.',
        notes: null,
        homepage: null,
        panel: null,
        dependencies: {},
        requests: ['GET /status'],
        connection: 'https',
        languages: ['en'],
        size: 10,
    };
    const listed = {
        key: 'ups',
        name: 'UPS',
        version: '1.0.0',
        installed_at: null,
        installed_by: null,
        enabled: true,
        devices: 1,
        failing: 0,
        state: 'untrusted',
        problem: {
            key: 'Proxmotion revoked it: :reason',
            params: { reason: 'It leaks.' },
        },
        details: facts,
        update: '1.1.0',
        trust: 'revoked',
    };
    const props = {
        extensions: [listed],
        catalog: {
            enabled: true,
            checked_at: '2026-12-28T10:00:00Z',
            failed: true,
            extensions: [
                {
                    ...facts,
                    key: 'nas',
                    name: 'NAS',
                    version: '2.0.0',
                    installed: null,
                },
                { ...facts, key: 'old', name: 'Old', version: null },
            ],
        },
        publishers: [
            {
                id: 1,
                name: 'example',
                fingerprint: 'ab12',
                verified: true,
                trust: 'trusted',
                trusted_at: null,
                trusted_by: null,
                extensions: ['UPS'],
            },
        ],
        inspection: null,
        manage: true,
        owner: true,
        confirmed: true,
    };

    it('shows the catalog, a revoked extension and its publisher', async () => {
        const wrapper = open(page, props);
        await flushPromises();
        expect(wrapper.text()).toContain('Proxmotion revoked it: It leaks.');
        expect(wrapper.text()).toContain('Open extension');
        expect(wrapper.text()).toContain('Version 1.1.0 is available.');
        expect(wrapper.findAll('[data-test=offer]')).toHaveLength(2);
        expect(wrapper.text()).toContain('Not for this version of the panel');
        expect(wrapper.find('[data-test=withdraw]').exists()).toBe(true);
    });

    it('requires deliberate setup and billing approval and restricts selected roles', async () => {
        const automation = {
            digest: 'digest',
            enabled: false,
            feeds: [],
            allowed: [],
            schedule: null,
            onConfigure: 'setup',
            reports: ['status'],
        };
        const wrapper = open(page, {
            ...props,
            extensions: [{ ...listed, automation }],
            moduleAccess: {
                nodes: [],
                selected: { ups: [] },
                roles: [{ id: 7, name: 'Operator' }],
            },
        });
        for (const name of ['billing', 'configure', 'restrict']) {
            expect(wrapper.get(`input[name="${name}"]`).element).toHaveProperty(
                'checked',
                false,
            );
        }
        await wrapper.get('input[name="roles"]').setValue(true);
        expect(wrapper.get('input[name="restrict"]').element).toHaveProperty(
            'checked',
            true,
        );
        wrapper.unmount();
    });

    it('leaves trust to Owners', () => {
        const wrapper = open(page, { ...props, owner: false });
        expect(wrapper.find('[data-test=withdraw]').exists()).toBe(false);
    });
});

describe.each([
    ['default', Devices, Reports, Health],
    ['compass', CompassDevices, CompassReports, CompassHealth],
])('%s device integration', (_, List, Report, SystemHealth) => {
    it('shows a filtered inventory and opens the device', () => {
        const wrapper = open(List, {
            devices: {
                data: [
                    {
                        uuid: device.uuid,
                        name: device.name,
                        extension_key: 'ups',
                        extension: 'Power',
                        node: 'pve1',
                        location: null,
                        is_enabled: true,
                        health: device.health,
                        status: device.status,
                        read_at: device.read_at,
                    },
                ],
                current_page: 1,
                last_page: 1,
                total: 1,
                links: [],
            },
            extensions: [{ value: 'ups', label: 'Power' }],
            nodes: [{ value: 'n1', label: 'pve1' }],
            filters: {
                search: 'Rack',
                extension: 'ups',
                node: 'n1',
                health: 'critical',
                status: 'ok',
            },
        });
        expect(wrapper.findAll('select')).toHaveLength(4);
        expect(
            wrapper.get('a[href="/admin/extensions/ups/devices/u1"]').text(),
        ).toBe('Rack UPS');
        expect(wrapper.text()).toContain('Critical');
        expect(wrapper.text()).toContain('Answers');
        wrapper.unmount();
    });

    it('formats both tables and offers both downloads', () => {
        const wrapper = open(Report, {
            report: 'devices',
            filters: {},
            filterOptions: {},
            tables: [
                {
                    key: 'devices',
                    title: 'Devices',
                    description: null,
                    columns: [
                        { key: 'name', label: 'Device', type: 'text' },
                        {
                            key: 'health',
                            label: 'Health',
                            type: 'device_health',
                        },
                        {
                            key: 'status',
                            label: 'Status',
                            type: 'device_status',
                        },
                        {
                            key: 'read_at',
                            label: 'Last reading',
                            type: 'datetime',
                        },
                    ],
                    rows: [
                        {
                            name: device.name,
                            health: device.health,
                            status: device.status,
                            read_at: device.read_at,
                        },
                    ],
                    row_count: 1,
                    totals: null,
                },
                {
                    key: 'figures',
                    title: 'Latest figures',
                    description: null,
                    columns: [
                        { key: 'device', label: 'Device', type: 'text' },
                        { key: 'figure', label: 'Figure', type: 'text' },
                        { key: 'value', label: 'Value', type: 'number' },
                        { key: 'unit', label: 'Unit', type: 'device_unit' },
                    ],
                    rows: [
                        {
                            device: device.name,
                            figure: 'Inlet',
                            value: 24,
                            unit: 'celsius',
                        },
                    ],
                    row_count: 1,
                    totals: null,
                },
            ],
        });
        expect(wrapper.text()).toContain('Critical');
        expect(wrapper.text()).toContain('Answers');
        expect(wrapper.text()).toContain('°C');
        expect(wrapper.findAll('a[href$=".csv"]')).toHaveLength(2);
        wrapper.unmount();
    });

    it('names the overdue reading check', () => {
        const wrapper = open(SystemHealth, {
            checks: [
                {
                    key: 'devices',
                    status: 'warning',
                    message:
                        'Devices overdue by more than three reading intervals: :count',
                    parameters: { count: 2 },
                    hint: 'Check that the scheduler runs extensions:collect every minute.',
                    observed_at: device.read_at,
                    guide: null,
                    details: [],
                },
            ],
            problems: {},
            failedJobs: [],
            canRemoveFailedJobs: false,
        });
        expect(wrapper.text()).toContain('Device readings');
        expect(wrapper.text()).toContain('extensions:collect');
        wrapper.unmount();
    });
});
