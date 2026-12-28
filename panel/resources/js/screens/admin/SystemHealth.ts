import { usePoll } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useDateTime } from '@/composables/useDateTime';
import { usePendingVisit } from '@/lib/pendingVisit';
import { destroy as destroyFailedJobs } from '@/routes/admin/system-health/failed-jobs';
import type { StatusTone } from '@/types/admin';

export type HealthStatus =
    | 'ok'
    | 'warning'
    | 'critical'
    | 'unknown'
    | 'disabled';
export type HealthCheck = {
    key: string;
    status: HealthStatus;
    message: string;
    hint: string;
    parameters: Record<string, string | number>;
    observed_at: string | null;
    guide: string | null;
    /** More facts: the label is an English key or a name. */
    details?: { label: string; value: string; date: boolean }[];
};
/** The entry of the error center of a check that failed once. */
export type HealthProblem = {
    uuid: string;
    opened_at: string | null;
    recovered_at: string | null;
    lasted: string | null;
};
/** Jobs that failed for the same reason. */
export type FailedJobGroup = {
    key: string;
    job: string;
    exception: string;
    cause: string;
    count: number;
    first_at: string;
    last_at: string;
    until: number;
};
export type Props = {
    /** What needs attention first. */
    checks: HealthCheck[];
    /** By the key of the check. */
    problems?: Record<string, HealthProblem>;
    /** Empty without the permission to see errors. */
    failedJobs?: FailedJobGroup[];
    canRemoveFailedJobs?: boolean;
};
export const healthLabels: Record<HealthStatus, string> = {
    ok: 'OK',
    warning: 'Warning',
    critical: 'Critical',
    unknown: 'Unknown',
    disabled: 'Disabled',
};
export const healthTones: Record<HealthStatus, StatusTone> = {
    ok: 'success',
    warning: 'warning',
    critical: 'danger',
    unknown: 'neutral',
    disabled: 'neutral',
};
export const healthNames: Record<string, string> = {
    database: 'Database',
    database_size: 'Database size',
    cache: 'Cache',
    redis: 'Redis',
    queue: 'Queue backlog',
    queue_age: 'Queue wait',
    failed_jobs: 'Failed jobs',
    worker: 'Queue worker',
    scheduler: 'Scheduler',
    devices: 'Device readings',
    clock: 'Server clock',
    reverb: 'Reverb',
    console: 'Console proxy',
    storage_disk: 'Storage disk',
    backup_disk: 'Panel backup disk',
    php: 'PHP runtime',
    logs_size: 'Log directory',
    storage_size: 'Storage directory',
    host_agent: 'Host agent',
};
const groups: { key: string; title: string; statuses: HealthStatus[] }[] = [
    {
        key: 'attention',
        title: 'Needs attention',
        statuses: ['critical', 'warning'],
    },
    { key: 'unknown', title: 'Not observed', statuses: ['unknown'] },
    { key: 'ok', title: 'Working', statuses: ['ok'] },
    { key: 'disabled', title: 'Switched off', statuses: ['disabled'] },
];
export function useSystemHealth(props?: Props) {
    usePoll(30000, { only: ['checks', 'problems', 'failedJobs'] });
    const { visit, busy, pending } = usePendingVisit();
    const { formatDateTime } = useDateTime();
    return {
        /** The checks by what they need, problems first; no empty groups. */
        groups: computed(() =>
            groups
                .map(({ statuses, ...group }) => ({
                    ...group,
                    checks: (props?.checks ?? []).filter((check) =>
                        statuses.includes(check.status),
                    ),
                }))
                .filter((group) => group.checks.length > 0),
        ),
        /** Whether there is something to do about a check. */
        fixable: (check: HealthCheck) =>
            !['ok', 'disabled'].includes(check.status),
        /**
         * Its error, unless it says the opposite of the check: errors are
         * recorded every five minutes, the checks are looked at live.
         */
        problem: (check: HealthCheck) => {
            const problem = props?.problems?.[check.key] ?? null;
            const contradicts =
                problem?.recovered_at === null
                    ? ['ok', 'disabled'].includes(check.status)
                    : ['critical', 'warning'].includes(check.status);

            return contradicts ? null : problem;
        },
        /** The causes of the check, when it is about failed jobs. */
        failures: (check: HealthCheck) =>
            check.key === 'failed_jobs' ? (props?.failedJobs ?? []) : [],
        removeFailures: (group: FailedJobGroup) =>
            visit(
                group.key,
                destroyFailedJobs(group.key, {
                    query: { until: group.until },
                }),
            ),
        removing: busy,
        pending,
        date: formatDateTime,
        replacements: (parameters: HealthCheck['parameters']) =>
            Object.fromEntries(
                Object.entries(parameters).map(([key, value]) => [
                    key,
                    String(value),
                ]),
            ),
        healthLabels,
        healthTones,
        healthNames,
    };
}
