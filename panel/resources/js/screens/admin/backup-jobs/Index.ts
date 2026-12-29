import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import {
    BACKUP_SCHEDULE_LABELS,
    type BackupSchedule,
} from '@/lib/backupSchedules';
import { healthLabel, healthTone, problemText } from '@/lib/storageHealth';
import { index } from '@/routes/admin/backup-jobs';
import type {
    HealthProblem,
    Paginated,
    StatusTone,
    StorageHealth,
} from '@/types/admin';

type Kind = 'backup' | 'replication';
type State = 'all' | 'attention';
type Place = { uuid: string; name: string };
type Times = {
    last_attempt_at: string | null;
    last_success_at: string | null;
    /** The latest failure known, also when a later run succeeded. */
    last_failure_at: string | null;
    /** Seconds. */
    last_duration: number | null;
};

export type BackupJob = Times & {
    id: string;
    kind: Kind;
    name: string;
    cluster: Place;
    /** The source node of a replication. */
    node: Place | null;
    target: string | null;
    storage: string | null;
    mode: string | null;
    /** As Proxmox writes it: a calendar event in the node's time zone. */
    schedule: string | null;
    enabled: boolean;
    /** Servers of the resource pool it covers. */
    guests: number;
    running: boolean;
    overdue: boolean;
    next_at: string | null;
    last_error: string | null;
    /** Null when the panel could not look, or nothing ran yet. */
    archives: {
        found: number;
        expected: number;
        /** VMIDs, at most 20. */
        missing: number[];
        checked_at: string | null;
    } | null;
    health: StorageHealth;
    problems: HealthProblem[];
    checked_at: string | null;
};

export type Props = {
    jobs: Paginated<BackupJob>;
    counts: Record<Kind | State, number>;
    filters: { kind: Kind | null; state: State };
    /** Scheduled backups the panel takes of its servers; null without permission. */
    servers:
        | (Times & {
              scheduled: number;
              late: number;
              last_restored_at: string | null;
          })
        | null;
    /** Backups of the panel itself; null without permission. */
    panel:
        | (Times & {
              schedule: BackupSchedule;
              next_at: string | null;
              overdue: boolean;
              /** Whether the newest one is still in the panel's own directory. */
              archive: boolean | null;
              verified_at: string | null;
              verify_ok: boolean | null;
              restore_tested_at: string | null;
              restore_test_ok: boolean | null;
          })
        | null;
};

type Time = { label: string; at: string | null };
type Badge = { tone: StatusTone; label: string };

/** What the panel schedules itself, in the same words as the jobs of Proxmox. */
export type BackupSource = {
    key: 'servers' | 'panel';
    title: string;
    badges: Badge[];
    times: Time[];
    duration: string | null;
    notes: string[];
};

export function duration(seconds: number | null): string | null {
    if (seconds === null) {
        return null;
    }

    const minutes = Math.floor(seconds / 60);

    if (minutes === 0) {
        return trans(':count s', { count: String(seconds) });
    }

    return minutes < 60
        ? trans(':minutes min :seconds s', {
              minutes: String(minutes),
              seconds: String(seconds % 60),
          })
        : trans(':hours h :minutes min', {
              hours: String(Math.floor(minutes / 60)),
              minutes: String(minutes % 60),
          });
}

const times = (from: Times): Time[] => [
    { label: 'Last attempt', at: from.last_attempt_at },
    { label: 'Last successful run', at: from.last_success_at },
    { label: 'Last failed run', at: from.last_failure_at },
];

/** Failed when the newest failure is newer than the newest success. */
const outcome = (from: Times): Badge | null => {
    if (from.last_success_at === null && from.last_failure_at === null) {
        return null;
    }

    return Date.parse(from.last_failure_at ?? '') >
        Date.parse(from.last_success_at ?? '1970-01-01')
        ? { tone: 'danger', label: 'Last run failed' }
        : { tone: 'success', label: 'Last run succeeded' };
};

const kindLabels: Record<Kind, string> = {
    backup: 'Backup',
    replication: 'Replication',
};

export function useBackupJobs(props: Readonly<Props>) {
    const filters = [
        { key: 'all', label: 'All', kind: null, state: 'all' },
        {
            key: 'attention',
            label: 'Need attention',
            kind: null,
            state: 'attention',
        },
        { key: 'backup', label: 'Backup', kind: 'backup', state: 'all' },
        {
            key: 'replication',
            label: 'Replication',
            kind: 'replication',
            state: 'all',
        },
    ] as const;

    return {
        rows: computed(() =>
            props.jobs.data.map((job) => ({
                ...job,
                kindLabel: kindLabels[job.kind],
                badges: [
                    job.enabled
                        ? {
                              tone: healthTone[job.health],
                              label: healthLabel[job.health],
                          }
                        : { tone: 'neutral', label: 'Disabled' },
                    ...(job.running
                        ? [{ tone: 'progress', label: 'Running' }]
                        : []),
                ] as Badge[],
                problems: job.problems.map(problemText),
                times: times(job),
                duration: duration(job.last_duration),
            })),
        ),
        sources: computed((): BackupSource[] => {
            const list: BackupSource[] = [];
            const { servers, panel } = props;

            if (servers !== null) {
                list.push({
                    key: 'servers',
                    title: 'Server backups of the panel',
                    badges: [
                        outcome(servers),
                        servers.late > 0
                            ? { tone: 'warning' as const, label: 'Overdue' }
                            : null,
                    ].filter((badge) => badge !== null),
                    times: [
                        ...times(servers),
                        {
                            label: 'Last successful restore',
                            at: servers.last_restored_at,
                        },
                    ],
                    duration: duration(servers.last_duration),
                    notes: [
                        trans(
                            'Servers with a schedule: :count, behind it: :late',
                            {
                                count: String(servers.scheduled),
                                late: String(servers.late),
                            },
                        ),
                    ],
                });
            }

            if (panel !== null) {
                const passed = (ok: boolean | null, at: string | null) =>
                    at === null ? 'never' : ok ? 'passed' : 'failed';
                const verified = {
                    never: 'No backup was verified yet.',
                    passed: 'The last verification passed.',
                    failed: 'The last verification failed.',
                }[passed(panel.verify_ok, panel.verified_at)];
                const tested = {
                    never: 'No test restore was made yet.',
                    passed: 'The last test restore succeeded.',
                    failed: 'The last test restore failed.',
                }[passed(panel.restore_test_ok, panel.restore_tested_at)];

                list.push({
                    key: 'panel',
                    title: 'Backups of the panel itself',
                    badges: [
                        outcome(panel),
                        panel.overdue
                            ? { tone: 'warning' as const, label: 'Overdue' }
                            : null,
                        panel.verify_ok === false
                            ? {
                                  tone: 'danger' as const,
                                  label: 'Verification failed',
                              }
                            : null,
                        panel.restore_test_ok === false
                            ? {
                                  tone: 'danger' as const,
                                  label: 'Test restore failed',
                              }
                            : null,
                    ].filter((badge) => badge !== null),
                    times: [
                        ...times(panel),
                        { label: 'Last verification', at: panel.verified_at },
                        {
                            label: 'Last test restore',
                            at: panel.restore_tested_at,
                        },
                        ...(panel.next_at === null
                            ? []
                            : [{ label: 'Next run', at: panel.next_at }]),
                    ],
                    duration: duration(panel.last_duration),
                    notes: [
                        trans(BACKUP_SCHEDULE_LABELS[panel.schedule]),
                        trans(verified),
                        trans(tested),
                        ...(panel.archive === false
                            ? [
                                  trans(
                                      'The newest archive is not in the directory of the panel.',
                                  ),
                              ]
                            : []),
                    ],
                });
            }

            return list;
        }),
        filters: computed(() =>
            filters.map((filter) => ({
                key: filter.key,
                label: filter.label,
                count: props.counts[filter.key],
                active:
                    props.filters.kind === filter.kind &&
                    props.filters.state === filter.state,
            })),
        ),
        show: (key: string) => {
            const filter = filters.find((item) => item.key === key);

            router.visit(
                index({
                    query: {
                        ...(filter?.kind ? { kind: filter.kind } : {}),
                        ...(filter?.state === 'attention'
                            ? { state: 'attention' }
                            : {}),
                    },
                }),
                { preserveScroll: true, preserveState: true },
            );
        },
    };
}
