import type { NodeStatus, StatusTone } from '@/types/admin';
import type { DashboardRange } from '@/types/dashboard';

/** Labels of the chart ranges: English keys, translated where shown. */
export const RANGE_LABELS: Record<DashboardRange, string> = {
    hour: '1 h',
    day: '24 h',
    week: '7 days',
};

/** How the time axis is written for each range. */
export const RANGE_TIME_FORMAT: Record<
    DashboardRange,
    Intl.DateTimeFormatOptions
> = {
    hour: { hour: '2-digit', minute: '2-digit' },
    day: { hour: '2-digit', minute: '2-digit' },
    week: { weekday: 'short', day: 'numeric' },
};

/** The length of each range in milliseconds. */
export const RANGE_MS: Record<DashboardRange, number> = {
    hour: 3_600_000,
    day: 86_400_000,
    week: 604_800_000,
};

export const NODE_STATUS_LABELS: Record<NodeStatus, string> = {
    online: 'Online',
    offline: 'Offline',
    unknown: 'Not reported',
};

export const NODE_STATUS_TONES: Record<NodeStatus, StatusTone> = {
    online: 'success',
    offline: 'danger',
    unknown: 'warning',
};

/** Text colour of a value against its thresholds, or '' below them. */
export function thresholdText(
    value: number | null,
    warning: number,
    critical: number,
): string {
    if (value === null) {
        return '';
    }

    return value >= critical
        ? 'text-status-danger-text'
        : value >= warning
          ? 'text-status-warning-text'
          : '';
}

/**
 * Lines break where two points are further apart than this: three times the
 * usual step between the points, so a missed collection shows as a gap.
 */
export function gapFor(times: number[], range: DashboardRange): number {
    const steps = times
        .slice(1)
        .map((time, index) => time - times[index])
        .filter((step) => step > 0)
        .sort((a, b) => a - b);

    const usual =
        steps.length > 0
            ? steps[Math.floor(steps.length / 2)]
            : RANGE_MS[range] / 60;

    return usual * 3;
}
