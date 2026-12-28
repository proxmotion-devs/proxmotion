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
import Device from '@/pages/admin/extensions/Device.vue';
import Index from '@/pages/admin/extensions/Index.vue';
import Show from '@/pages/admin/extensions/Show.vue';
import CompassDevice from '../../../../../themes/compass/pages/admin/extensions/Device.vue';
import CompassIndex from '../../../../../themes/compass/pages/admin/extensions/Index.vue';
import CompassShow from '../../../../../themes/compass/pages/admin/extensions/Show.vue';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: { template: '<a><slot /></a>' },
    setLayoutProps: vi.fn(),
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
            health: 'warning',
            problem: 'Too warm.',
            details: [{ label: 'Slot', value: 2 }],
        },
    ],
    metrics: [
        { key: 'inlet', label: 'Inlet', value: 24, unit: 'celsius' },
        { key: 'load', label: 'Load', value: 40, unit: 'percent' },
    ],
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
            },
            devices: { data: [device], links: [], total: 1, last_page: 1 },
            form: null,
            certificate: null,
            manage: true,
            confirmed: true,
        }).text();
        expect(text).toContain('Rack UPS');
        expect(text).toContain('Critical');
        expect(text).toContain('Answers');
    });

    it('draws a device with its parts and figures', async () => {
        const page = open(DevicePage, {
            extension: {
                key: 'ups',
                name: 'UPS',
                state: 'ready',
                interval: 300,
            },
            device: details,
            form: null,
            certificate: null,
            manage: true,
            confirmed: true,
        });
        await flushPromises();
        expect(page.text()).toContain('Critical');
        expect(page.text()).toContain('Too warm.');
        expect(page.text()).toContain('24 °C');
        expect(page.text()).toContain('Lowest 18 °C, highest 25 °C');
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
        expect(wrapper.text()).toContain('Version 1.1.0 is available.');
        expect(wrapper.findAll('[data-test=offer]')).toHaveLength(2);
        expect(wrapper.text()).toContain('Not for this version of the panel');
        expect(wrapper.find('[data-test=withdraw]').exists()).toBe(true);
    });

    it('leaves trust to Owners', () => {
        const wrapper = open(page, { ...props, owner: false });
        expect(wrapper.find('[data-test=withdraw]').exists()).toBe(false);
    });
});
