import { trans } from 'laravel-vue-i18n';
import type { StatusTone } from '@/types/admin';

export type ErrorSeverity = 'critical' | 'error' | 'warning';
export type ErrorParameters = Record<string, string | number | null>;
export type ErrorRow = {
    uuid: string;
    /** The stable code, e.g. guest_gateway_unreachable. */
    code: string;
    /** English key with the parameters as placeholders. */
    title: string;
    severity: ErrorSeverity;
    source: string;
    operation: string | null;
    summary: string | null;
    parameters: ErrorParameters;
    subject: {
        type: string | null;
        uuid: string | null;
        label: string | null;
    };
    occurrences: number;
    /** How long a state lasted that counts as one occurrence. */
    lasting?: string | null;
    generation: number;
    first_seen_at: string | null;
    last_seen_at: string | null;
    recovered_at: string | null;
    /** By this administrator, since it last happened. */
    resolved: boolean;
};

export const severityLabels: Record<ErrorSeverity, string> = {
    critical: 'Critical',
    error: 'Error',
    warning: 'Warning',
};
export const severityTones: Record<ErrorSeverity, StatusTone> = {
    critical: 'danger',
    error: 'danger',
    warning: 'warning',
};

/** Where an error comes from (English keys). */
export const errorSourceLabels: Record<string, string> = {
    task: 'Server operation',
    verification: 'Check inside the server',
    script: 'Guest script',
    app: 'App installation',
    app_run: 'App script',
    bulk_order: 'Bulk order',
    template_copy: 'Template copy',
    sync: 'Cluster sync',
    webhook: 'Webhook',
    dns: 'Reverse DNS',
    queue: 'Background job',
    command: 'Panel command',
    web: 'Panel page or API',
    browser: 'Browser',
    health: 'System health',
    panel: 'Panel',
    panel_backup: 'Panel backup',
    panel_backup_copy: 'Panel backup copy',
    upgrade: 'Panel update',
    install: 'Panel installation',
};

/** A parameter as text; the server sends yes and no untranslated. */
export const errorValue = (value: string | number): string =>
    value === 'yes'
        ? trans('Yes')
        : value === 'no'
          ? trans('No')
          : String(value);

/** Placeholders of the texts: always strings, nothing left unfilled. */
export const errorReplacements = (parameters: ErrorParameters) =>
    Object.fromEntries(
        Object.entries(parameters).map(([key, value]) => [
            key,
            value === null || value === '' ? '—' : errorValue(value),
        ]),
    );

export function errorState(error: ErrorRow): {
    label: string;
    tone: StatusTone;
} {
    if (error.recovered_at !== null)
        return { label: 'Recovered', tone: 'success' };

    return error.resolved
        ? { label: 'Resolved for me', tone: 'neutral' }
        : { label: 'Unresolved', tone: 'warning' };
}
