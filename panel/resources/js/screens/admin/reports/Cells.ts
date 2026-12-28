import { usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { useDateTime } from '@/composables/useDateTime';
import {
    formatMib,
    formatPercent,
    formatTraffic,
    formatUsageValue,
} from '@/lib/format';
import { healthLabel } from '@/lib/storageHealth';
import { TASK_TYPE_LABELS } from '@/lib/taskTypes';
import type {
    ReportCell,
    ReportColumnType,
    StorageHealth,
    TaskType,
    UsageViolation,
} from '@/types/admin';
import {
    deviceStatus,
    metricSuffixes,
    type DeviceStatus,
} from '../extensions/devices';

const units: Record<string, string> = {
    ...metricSuffixes,
    percent: '%',
    bytes: 'B',
    bytes_per_second: 'B/s',
    seconds: 's',
    count: 'Count',
};

export function useReportCells() {
    const page = usePage();
    const { formatDateTime } = useDateTime();

    const NUMERIC: ReportColumnType[] = [
        'number',
        'mib',
        'traffic',
        'percent',
        'duration',
        'usage',
    ];

    // "45 s", "12 min 5 s", "2 h 10 min", from whole seconds.
    const formatDuration = (seconds: number): string => {
        const total = Math.max(0, Math.round(seconds));
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const rest = total % 60;

        if (hours > 0) {
            return trans(':hours h :minutes min', {
                hours: String(hours),
                minutes: String(minutes),
            });
        }

        if (minutes === 0) {
            return trans(':seconds s', { seconds: String(rest) });
        }

        return rest === 0
            ? trans(':minutes min', { minutes: String(minutes) })
            : trans(':minutes min :seconds s', {
                  minutes: String(minutes),
                  seconds: String(rest),
              });
    };

    const formatNumber = (value: number): string =>
        new Intl.NumberFormat(page.props.locale).format(value);

    const format = (
        type: ReportColumnType,
        value: ReportCell | undefined,
        row: Record<string, ReportCell>,
    ): string => {
        if (value === undefined) {
            return '';
        }

        // An unknown quota is no quota.
        if (value === null) {
            return type === 'traffic' ? formatTraffic(null) : '—';
        }

        if (typeof value === 'boolean') {
            return trans(value ? 'Yes' : 'No');
        }

        if (typeof value === 'string') {
            switch (type) {
                case 'datetime':
                    return formatDateTime(value);
                case 'device_health':
                    return trans(healthLabel[value as StorageHealth]);
                case 'device_status':
                    return trans(
                        deviceStatus({
                            status: value as DeviceStatus,
                            is_enabled: value !== 'paused',
                        }).label,
                    );
                case 'device_unit':
                    return trans(units[value] ?? value);
                case 'task_type':
                    return trans(TASK_TYPE_LABELS[value as TaskType] ?? value);
                default:
                    return value;
            }
        }

        switch (type) {
            case 'mib':
                return formatMib(value);
            case 'traffic':
                return formatTraffic(value);
            case 'percent':
                return formatPercent(value);
            case 'duration':
                return formatDuration(value);
            case 'usage':
                return formatUsageValue(
                    row.unit as UsageViolation['unit'],
                    value,
                );
            default:
                return formatNumber(value);
        }
    };
    return { format, numeric: NUMERIC };
}
