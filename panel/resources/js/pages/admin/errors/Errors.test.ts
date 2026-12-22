import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type { ErrorRow } from '@/lib/errors';
import CompassIndex from '../../../../../themes/compass/pages/admin/errors/Index.vue';
import CompassShow from '../../../../../themes/compass/pages/admin/errors/Show.vue';
import DefaultIndex from '../../../../../themes/default/pages/admin/errors/Index.vue';
import DefaultShow from '../../../../../themes/default/pages/admin/errors/Show.vue';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: { props: ['href'], template: '<a><slot /></a>' },
    router: { visit },
    usePage: () => ({ props: { locale: 'en' } }),
}));

const row: ErrorRow = {
    uuid: '0193d5a0-0000-7000-8000-000000000001',
    code: 'guest_gateway_unreachable',
    title: 'The server cannot reach its gateway',
    severity: 'error',
    source: 'verification',
    operation: 'gateway 192.0.2.1',
    summary: '<img src=x onerror=alert(1)>',
    parameters: { gateway: '192.0.2.1', vlan: '429', bridge: '—' },
    subject: { type: 'Server', uuid: 'x', label: 'web1.example.com' },
    occurrences: 3,
    generation: 3,
    first_seen_at: '2026-12-21T12:00:00Z',
    last_seen_at: '2026-12-22T12:00:00Z',
    recovered_at: null,
    resolved: false,
};
const global = {
    mocks: {
        $t: (key: string, replace: Record<string, string> = {}) =>
            Object.entries(replace).reduce(
                (text, [name, value]) => text.replaceAll(`:${name}`, value),
                key,
            ),
    },
    stubs: { GuideBox: { template: '<div><slot /></div>' } },
};

beforeEach(() => visit.mockReset());

describe.each([
    ['default', DefaultIndex, DefaultShow],
    ['compass', CompassIndex, CompassShow],
])('the error center in %s', (_, Index, Show) => {
    it('lists errors and filters them', async () => {
        const view = mount(Index, {
            props: {
                errors: {
                    data: [row],
                    links: [],
                    current_page: 1,
                    last_page: 1,
                    from: 1,
                    to: 1,
                    total: 1,
                    per_page: 50,
                } as never,
                filters: {
                    state: 'open',
                    severity: null,
                    source: null,
                    code: null,
                    subject: null,
                    q: null,
                },
                states: ['open', 'resolved', 'recovered', 'all'],
                severities: ['critical', 'error', 'warning'],
                sources: ['verification'],
                codes: ['guest_gateway_unreachable'],
                canResolve: true,
            },
            global,
        });
        expect(view.findAll('[data-test="error-row"]')).toHaveLength(1);
        expect(view.text()).toContain('web1.example.com');
        expect(view.find('img').exists()).toBe(false);

        await view.find('input').setValue('gateway');
        await view.find('form').trigger('submit');
        expect(visit.mock.calls[0][0].url).toContain('q=gateway');
        expect(visit.mock.calls[0][0].url).not.toContain('state=');
    });

    it('explains an error and resolves the occurrence that was seen', async () => {
        const view = mount(Show, {
            props: {
                error: {
                    ...row,
                    explanation: 'Gateway :gateway with VLAN tag :vlan.',
                    steps: ['Compare the VLAN tag.', 'Check again.'],
                    guide: 'docs/guides/ip-pools.md',
                    help: null,
                    href: '/admin/servers/x',
                },
                samples: [
                    {
                        uuid: 's',
                        occurred_at: '2026-12-22T12:00:00Z',
                        sample: '<script>1</script>',
                        parameters: {},
                        stage: null,
                        release: '1.0.8',
                        reference: 'ref-1',
                    },
                ],
                canResolve: true,
            },
            global,
        });
        expect(view.text()).toContain('Gateway 192.0.2.1 with VLAN tag 429.');
        expect(view.findAll('[data-test="error-steps"] li')).toHaveLength(2);
        expect(view.text()).toContain('<script>1</script>');
        expect(view.html()).toContain('docs/guides/ip-pools.md');

        await view.find('[data-test="resolve-error"]').trigger('click');
        expect(JSON.stringify(visit.mock.calls[0])).toContain('"generation":3');
    });
});
