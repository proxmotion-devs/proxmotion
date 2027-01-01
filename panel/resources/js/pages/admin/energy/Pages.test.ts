import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import type { App } from 'vue';
import { installI18n } from '@/lib/i18n';
import Index from '@/pages/admin/energy/Index.vue';
import CompassIndex from '../../../../../themes/compass/pages/admin/energy/Index.vue';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href?.url ?? href"><slot /></a>',
    },
    usePage: () => ({ props: { locale: 'en', timezone: 'UTC' } }),
    router: { visit: vi.fn(), reload: vi.fn(), on: vi.fn(() => vi.fn()) },
}));

const summary = {
    kwh: '8.40',
    amounts: [
        {
            currency: 'TRY',
            kwh: '8.40',
            net: '83.16',
            vat: '16.63',
            gross: '99.79',
        },
    ],
    coverage: 100,
    seconds: 86400,
    methods: ['estimated'],
    last: '2027-03-10T10:00:00Z',
    projection: '260.40',
    gap: true,
    reset: false,
    uncertain: false,
};
const page = { links: [], total: 1, current_page: 1, last_page: 1 };
const props = {
    filters: { period: 'month', from: '2027-03-01', to: '2027-03-10' },
    timezone: 'UTC',
    today: '2027-03-10',
    summary,
    daily: [{ date: '2027-03-10', kwh: '8.40' }],
    devices: {
        ...page,
        data: [
            {
                ...summary,
                uuid: 'd1',
                device: 'Node BMC',
                node: 'n1',
                location: 'Example',
                source: 'auto',
                figure: 'power.input_watts',
                from: '2027-03-01',
                choices: [],
            },
        ],
    },
    editor: {
        targets: [{ value: 'node:n1', label: 'n1' }],
        tariffs: {
            ...page,
            data: [
                {
                    uuid: 't1',
                    name: 'Example',
                    target: 'location:l1',
                    valid_from: '2027-01-01',
                    timezone: 'UTC',
                    currency: 'TRY',
                    price: '9.90',
                    vat: '20',
                    inclusive: false,
                    billing_day: 5,
                    applied: true,
                },
            ],
        },
    },
};
const open = (view: unknown, changes: object = {}) =>
    mount(view as never, {
        props: { ...props, ...changes } as never,
        global: { plugins: [(app: App) => installI18n(app, 'en')] },
    });

// Type checking does not see wrong calls in templates.
describe.each([
    ['default', Index],
    ['compass', CompassIndex],
])('%s', (_, view) => {
    it('draws the figures, the devices and the tariffs', () => {
        const wrapper = open(view);
        const day = wrapper.get('[data-test="single-day"]');
        expect(day.text()).toContain('2027-03-10 · 8.40 kWh');
        const text = wrapper.text();

        for (const part of [
            '8.40 kWh',
            '83.16',
            '16.63',
            '99.79',
            '260.40',
            'Estimated',
            'Gap',
            'Node BMC',
            'Example',
            'VAT excluded',
        ]) {
            expect(text).toContain(part);
        }
    });

    it('shows compact daily bars with the measured values and gaps', () => {
        const wrapper = open(view, {
            daily: [
                { date: '2027-03-09', kwh: '8.40' },
                { date: '2027-03-10', kwh: '2.10' },
                { date: '2027-03-11', kwh: null },
            ],
        });
        const chart = wrapper.get('[data-test="daily-chart"]');
        expect(chart.findAll('[role="img"]')).toHaveLength(3);
        expect(chart.text()).toContain('8.40 kWh');
        expect(chart.text()).toContain('2.10 kWh');
        expect(chart.text()).toContain('No data');
        expect(
            chart.find('[role="img"] div[style="width: 25%;"]').exists(),
        ).toBe(true);
    });
    it('offers no changes without the permission', () => {
        const text = open(view, { editor: null }).text();
        expect(text).toContain('Node BMC');
        expect(text).not.toContain('Tariffs');
    });

    it('asks before a tariff that applied is deleted', async () => {
        const wrapper = open(view);
        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Delete')!
            .trigger('click');
        expect(wrapper.text()).toContain('Delete tariff?');
        expect(wrapper.text()).toContain(
            'I understand that this changes past costs.',
        );
    });
});
