import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type { ErrorRow } from '@/lib/errors';
import CompassIndex from '../../../../../themes/compass/pages/admin/errors/Index.vue';
import CompassShow from '../../../../../themes/compass/pages/admin/errors/Show.vue';
import DefaultIndex from '../../../../../themes/default/pages/admin/errors/Index.vue';
import DefaultShow from '../../../../../themes/default/pages/admin/errors/Show.vue';

const { visit, start, stop } = vi.hoisted(() => ({
    visit: vi.fn(),
    start: vi.fn(),
    stop: vi.fn(),
}));
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: { props: ['href'], template: '<a><slot /></a>' },
    InfiniteScroll: {
        props: ['data'],
        template: '<div :data-scroll="data"><slot /></div>',
    },
    router: { visit },
    usePoll: () => ({ start, stop }),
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

beforeEach(() => {
    visit.mockReset();
    start.mockReset();
    stop.mockReset();
});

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
                past: {
                    data: [
                        {
                            ...row,
                            uuid: 'past-1',
                            recovered_at: '2026-12-22T13:00:00Z',
                            recovered_by: 'success',
                            lasted: '1 hour',
                        },
                        {
                            ...row,
                            uuid: 'past-2',
                            recovered_at: '2026-12-22T14:00:00Z',
                            recovered_by: 'quiet',
                            lasted: null,
                        },
                    ],
                },
                filters: {
                    severity: null,
                    source: null,
                    code: null,
                    subject: null,
                    q: null,
                },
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

        const past = view.findAll('[data-test="past-error-row"]');
        expect(view.find('[data-scroll="past"]').exists()).toBe(true);
        expect(past).toHaveLength(2);
        expect(past[0].text()).toContain('Confirmed: the same operation');
        expect(past[0].text()).toContain('Lasted 1 hour');
        expect(past[1].text()).toContain('Not confirmed');

        await view.find('input').setValue('gateway');
        await view.find('form').trigger('submit');
        expect(visit.mock.calls[0][0].url).toContain('q=gateway');

        // The list of past problems starts again, also with the same filters.
        const scroll = view.find('[data-scroll="past"]').element;
        visit.mock.calls[0][1].onSuccess();
        await view.vm.$nextTick();
        expect(view.find('[data-scroll="past"]').element).not.toBe(scroll);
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
                    closes: 'It closes by itself.',
                    can_check: true,
                },
                episodes: [
                    {
                        id: 1,
                        opened_at: '2026-12-20T12:00:00Z',
                        ended_at: '2026-12-20T13:00:00Z',
                        ended_by: 'check',
                        lasted: '1 hour',
                        occurrences: 2,
                    },
                ],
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

        expect(view.find('[data-test="error-verdict"]').text()).toContain(
            'It closes by itself.',
        );
        expect(view.find('[data-test="error-episodes"]').text()).toContain(
            '×2',
        );
        expect(view.find('[data-test="check-error"]').exists()).toBe(true);

        // A queued check shows its result: the page refreshes until then.
        expect(start).toHaveBeenCalledOnce();
        expect(stop).not.toHaveBeenCalled();

        await view.find('[data-test="resolve-error"]').trigger('click');
        expect(JSON.stringify(visit.mock.calls[0])).toContain('"generation":3');
    });
});
