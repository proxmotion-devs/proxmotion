import { expect, it, vi } from 'vite-plus/test';
import { duration, useBackupJobs, type Props } from './Index';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, values: Record<string, string> = {}) =>
        Object.entries(values).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

const times = {
    last_attempt_at: null,
    last_success_at: '2027-03-01T01:00:00Z',
    last_failure_at: '2027-03-02T01:00:00Z',
    last_duration: 65,
};
const use = (changes: object = {}) =>
    useBackupJobs({
        jobs: {
            data: [
                {
                    ...times,
                    kind: 'backup',
                    enabled: true,
                    running: true,
                    health: 'critical',
                    problems: [],
                },
                {
                    ...times,
                    kind: 'replication',
                    enabled: false,
                    health: 'unknown',
                    problems: [],
                },
            ],
        },
        counts: { all: 2, attention: 1, backup: 1, replication: 1 },
        filters: { kind: null, state: 'attention' },
        servers: { ...times, scheduled: 3, late: 1, last_restored_at: null },
        panel: {
            ...times,
            last_failure_at: null,
            schedule: 'daily',
            next_at: null,
            overdue: false,
            archive: true,
            verified_at: '2027-03-01T01:05:00Z',
            verify_ok: false,
            restore_tested_at: null,
            restore_test_ok: null,
        },
        ...changes,
    } as unknown as Props);

it('names the state of jobs and of what the panel schedules itself', () => {
    const { rows, sources } = use();
    expect(rows.value.map((row) => row.badges.map((b) => b.label))).toEqual([
        ['Critical', 'Running'],
        ['Disabled'],
    ]);
    expect(
        sources.value.map((source) => source.badges.map((b) => b.label)),
    ).toEqual([
        ['Last run failed', 'Overdue'],
        ['Last run succeeded', 'Verification failed'],
    ]);
    expect(sources.value[1]?.notes).toEqual([
        'Every day',
        'The last verification failed.',
        'No test restore was made yet.',
    ]);
    expect(use({ servers: null, panel: null }).sources.value).toEqual([]);
});

it('filters and writes durations', () => {
    const { filters, show } = use();
    expect(filters.value.find((filter) => filter.active)?.key).toBe(
        'attention',
    );
    show('replication');
    expect(visit.mock.calls[0]?.[0].url).toContain('kind=replication');
    expect([4, 65, 3725].map(duration)).toEqual([
        '4 s',
        '1 min 5 s',
        '1 h 2 min',
    ]);
});
