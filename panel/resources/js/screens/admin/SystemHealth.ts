import { usePoll } from '@inertiajs/vue3';
import { getActiveLanguage } from 'laravel-vue-i18n';
import { formatDateTime } from '@/lib/format';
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
};
export type Props = { checks: HealthCheck[] };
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
    reverb: 'Reverb',
    console: 'Console proxy',
    storage_disk: 'Storage disk',
    backup_disk: 'Panel backup disk',
    php: 'PHP runtime',
    logs_size: 'Log directory',
    storage_size: 'Storage directory',
    host_agent: 'Host agent',
};
export function useSystemHealth() {
    usePoll(30000, { only: ['checks'] });
    return {
        date: (value: string) =>
            formatDateTime(value, getActiveLanguage() || 'en'),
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
