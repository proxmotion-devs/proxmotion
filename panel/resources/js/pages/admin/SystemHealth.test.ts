import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vite-plus/test';
import SystemHealth from '../../../../themes/default/pages/admin/SystemHealth.vue';
import CompassHealth from '../../../../themes/compass/pages/admin/SystemHealth.vue';
const poll = vi.hoisted(() => vi.fn());
const visit = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href.url ?? href"><slot /></a>',
    },
    usePage: () => ({ props: { locale: 'en', timezone: 'UTC' } }),
    usePoll: poll,
    router: { visit },
}));
it.each([SystemHealth, CompassHealth])(
    'renders dated checks, fixes and unknown agent in each theme',
    (page) => {
        const view = mount(page, {
            props: {
                checks: [
                    {
                        key: 'host_agent',
                        status: 'unknown',
                        message: 'Host agent is not installed.',
                        hint: 'Host service readiness requires the host agent described in ADR 0072.',
                        parameters: {},
                        observed_at: '2026-12-21T12:00:00Z',
                        guide: 'docs/adr/0072-host-agent.md',
                    },
                ],
            },
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { GuideBox: { template: '<div><slot /></div>' } },
            },
        });
        expect(view.text()).toContain('Host agent is not installed.');
        expect(view.text()).toContain('Unknown');
        expect(view.text()).toContain('How to fix');
        expect(view.text()).toContain('Observed at');
        expect(view.find('a').attributes('href')).toContain(
            '0072-host-agent.md',
        );
        expect(poll).toHaveBeenCalledWith(30000, {
            only: ['checks', 'problems', 'failedJobs'],
        });
    },
);

it.each([SystemHealth, CompassHealth])(
    'shows problems first, with their details and their error',
    (page) => {
        const check = (key: string, status: string) => ({
            key,
            status,
            message: `${key} message`,
            hint: `${key} hint`,
            parameters: {},
            observed_at: null,
            guide: null,
            details: [{ label: 'Answer time', value: '1.2 ms', date: false }],
        });
        const view = mount(page, {
            props: {
                checks: [
                    check('database', 'ok'),
                    check('storage_disk', 'critical'),
                ] as never,
                problems: {
                    // Not collected since the database answers again.
                    database: {
                        uuid: 'error-2',
                        opened_at: '2026-12-22T09:00:00Z',
                        recovered_at: null,
                        lasted: null,
                    },
                    storage_disk: {
                        uuid: 'error-1',
                        opened_at: '2026-12-22T10:00:00Z',
                        recovered_at: null,
                        lasted: null,
                    },
                },
            },
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { GuideBox: { template: '<div><slot /></div>' } },
            },
        });
        const articles = view.findAll('article');
        expect(articles.map((a) => a.attributes('data-test'))).toEqual([
            'storage_disk',
            'database',
        ]);
        expect(articles[0].text()).toContain('storage_disk hint');
        expect(articles[0].text()).toContain('1.2 ms');
        expect(articles[0].find('a').attributes('href')).toContain('error-1');
        expect(articles[1].text()).not.toContain('How to fix');
        expect(articles[1].find('a').exists()).toBe(false);
        expect(view.find('[data-test="health-unknown"]').exists()).toBe(false);
    },
);

it.each([SystemHealth, CompassHealth])(
    'names the cause of failed jobs and removes them',
    async (page) => {
        visit.mockClear();
        const view = mount(page, {
            props: {
                checks: [
                    {
                        key: 'failed_jobs',
                        status: 'warning',
                        message: 'Failed jobs: :count.',
                        hint: 'hint',
                        parameters: { count: 2 },
                        observed_at: null,
                        guide: null,
                        details: [
                            {
                                label: 'DeliverWebhook',
                                value: '×2',
                                date: false,
                            },
                        ],
                    },
                ],
                failedJobs: [
                    {
                        key: 'a'.repeat(64),
                        job: 'DeliverWebhook',
                        exception: 'RuntimeException',
                        cause: 'The receiver did not answer.',
                        count: 2,
                        first_at: '2026-12-22T09:00:00Z',
                        last_at: '2026-12-22T10:00:00Z',
                        until: 7,
                    },
                ],
                canRemoveFailedJobs: true,
            },
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { GuideBox: true },
            },
        });
        const list = view.get('[data-test="failed-jobs"]');
        expect(list.text()).toContain('The receiver did not answer.');
        expect(view.find('dl').exists()).toBe(false);
        await list.get('button').trigger('click');
        const [action] = visit.mock.calls[0] as [{ url: string }];
        expect(action.url).toContain(`${'a'.repeat(64)}?until=7`);
        await view.setProps({ canRemoveFailedJobs: false });
        expect(list.find('button').exists()).toBe(false);
    },
);
