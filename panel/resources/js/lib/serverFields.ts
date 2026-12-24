import { trans } from 'laravel-vue-i18n';
import { BACKUP_SCHEDULE_LABELS } from '@/lib/backupSchedules';
import { formatBytes, formatMib, formatTraffic } from '@/lib/format';

export type ServerFieldValue =
    | string
    | number
    | boolean
    | readonly string[]
    | null;

/** What the limits view and the task history call a server's values (English keys). */
const labels: Record<string, string> = {
    hostname: 'Hostname',
    location: 'Location',
    cluster: 'Cluster',
    node: 'Node',
    storage: 'Storage',
    vmid: 'VMID',
    os_template: 'OS template',
    package: 'Package',
    cpu_cores: 'CPU cores',
    memory_mib: 'Memory',
    disk_mib: 'Disk',
    port_speed_mbps: 'Port speed',
    throttled_mbps: 'Speed over the quota',
    traffic_bytes: 'Traffic quota',
    cpu_limit: 'CPU limit',
    cpu_units: 'CPU weight',
    disk_mb_s: 'Disk throughput limit',
    disk_iops: 'Disk IOPS limit',
    ipv4_count: 'IPv4 addresses',
    ipv6_count: 'IPv6 addresses',
    snapshot_slots: 'Snapshot slots',
    backup_slots: 'Backup slots',
    reinstall_limit: 'Reinstalls',
    backup_schedule: 'Backup schedule',
    addresses: 'IP addresses',
    target: 'Target',
    target_storage: 'Target storage',
    size_mib: 'Size to copy',
    move_kind: 'Kind of move',
    move_live: 'How it moved',
    backup_kind: 'Kind of backup',
    backup_label: 'Backup',
    backup_storage: 'Backup storage',
    backup_bytes: 'Backup size',
    backup_taken_at: 'Backup from',
    snapshot_label: 'Snapshot',
};

const words: Record<string, Record<string, string>> = {
    backup_schedule: BACKUP_SCHEDULE_LABELS,
    backup_kind: { manual: 'Manual', scheduled: 'Scheduled' },
    move_kind: {
        node: 'To another node',
        cluster: 'To another cluster',
        location: 'To another location',
    },
};

const UNLIMITED = new Set([
    'port_speed_mbps',
    'cpu_limit',
    'disk_mb_s',
    'disk_iops',
    'reinstall_limit',
]);

export const serverFieldLabel = (field: string): string =>
    trans(labels[field] ?? field);

/** A value as administrators read it; dates stay for the page's own formatter. */
export function formatServerField(
    field: string,
    value: ServerFieldValue,
): string {
    if (value === null || (Array.isArray(value) && value.length === 0)) {
        return UNLIMITED.has(field)
            ? trans('unlimited')
            : field === 'traffic_bytes'
              ? formatTraffic(null)
              : field === 'cpu_units'
                ? trans('Default')
                : '—';
    }

    if (Array.isArray(value)) {
        return value.join(', ');
    }

    const word = words[field]?.[String(value)];

    if (word !== undefined) {
        return trans(word);
    }

    switch (field) {
        case 'memory_mib':
        case 'disk_mib':
        case 'size_mib':
            return formatMib(Number(value));
        case 'backup_bytes':
            return formatBytes(Number(value));
        case 'traffic_bytes':
            return formatTraffic(Number(value));
        case 'port_speed_mbps':
        case 'throttled_mbps':
            return `${String(value)} Mbps`;
        case 'disk_mb_s':
            return `${String(value)} MB/s`;
        case 'cpu_limit':
            return trans(':count cores', { count: String(Number(value)) });
        case 'move_live':
            return value === true
                ? trans('While it was running')
                : trans('While it was stopped');
        case 'reinstall_limit': {
            const [count, days] = String(value).split('/');

            return trans(':count in :days days', { count, days });
        }
        default:
            return String(value);
    }
}
