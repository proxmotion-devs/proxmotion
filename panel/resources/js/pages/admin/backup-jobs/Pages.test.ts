import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import type { App } from 'vue';
import { installI18n } from '@/lib/i18n';
import Index from '@/pages/admin/backup-jobs/Index.vue';
import CompassIndex from '../../../../../themes/compass/pages/admin/backup-jobs/Index.vue';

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

const times = {
    last_attempt_at: '2027-03-02T01:00:00Z',
    last_success_at: null,
    last_failure_at: '2027-03-02T01:00:00Z',
    last_duration: 65,
};
const props = {
    jobs: {
        links: [],
        total: 1,
        current_page: 1,
        last_page: 1,
        data: [
            {
                ...times,
                id: 'backup:1',
                kind: 'backup',
                name: 'Nightly',
                cluster: { uuid: 'c1', name: 'dc1' },
                node: null,
                target: null,
                storage: 'nas',
                mode: 'snapshot',
                schedule: '01:00',
                enabled: true,
                guests: 2,
                running: false,
                overdue: false,
                next_at: '2027-03-03T01:00:00Z',
                last_error: 'no space left',
                archives: {
                    found: 1,
                    expected: 2,
                    missing: [102],
                    checked_at: null,
                },
                health: 'critical',
                problems: [
                    {
                        severity: 'critical',
                        message: 'The last run failed.',
                        replace: {},
                    },
                ],
                checked_at: '2027-03-02T02:00:00Z',
            },
        ],
    },
    counts: { all: 1, attention: 1, backup: 1, replication: 0 },
    filters: { kind: null, state: 'all' },
    servers: { ...times, scheduled: 3, late: 1, last_restored_at: null },
    panel: null,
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
    it('draws the jobs and what the panel schedules itself', () => {
        const text = open(view).text();

        for (const part of [
            'Nightly',
            'dc1',
            'Storage: nas',
            'Servers: 2',
            'The last run failed.',
            'no space left',
            '1 min 5 s',
            '1 of 2',
            '102',
            'does not prove',
            'Servers with a schedule: 3, behind it: 1',
        ]) {
            expect(text).toContain(part);
        }
    });

    it('says when there is no job', () => {
        const view_ = open(view, {
            jobs: { ...props.jobs, data: [], total: 0 },
            counts: { all: 0, attention: 0, backup: 0, replication: 0 },
            servers: null,
        });
        expect(view_.text()).toContain('no backup or replication job');
        expect(view_.find('[data-test="source-servers"]').exists()).toBe(false);
    });
});
