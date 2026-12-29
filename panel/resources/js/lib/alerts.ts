import type { AlertItem, AlertSubject } from '@/types/dashboard';

/** What each alert says (English keys, translated where shown). */
export const ALERT_LABELS: Record<string, string> = {
    'nodes-offline': 'Nodes not online',
    'failed-tasks': 'Failed tasks in the last 24 hours',
    'servers-error': 'Servers in error',
    'backup-jobs': 'Backup jobs that need attention',
    devices: 'Devices that need attention',
    storage: 'Storages or disks that need attention',
    memory: 'Nodes short of memory',
    iowait: 'Nodes waiting on their disks',
    'ip-pool': ':percent% of IPv4 addresses are in use',
    'host-software': 'Security notices about the host software',
    forecast: 'Capacity expected to run out soon',
    'clusters-failing': 'Clusters that failed to sync',
    drift: 'Differences between Proxmox and the panel',
    'panel-backup': 'A panel backup failed',
    vulnerabilities: 'Critical or high severity vulnerabilities',
    'panel-update': 'A panel update is available',
    usage: 'Servers over their limits',
    errors: 'Unresolved errors',
};

/** Statuses and health values a subject's detail may hold. */
const DETAIL_LABELS: Record<string, string> = {
    offline: 'Offline',
    unknown: 'Not reported',
    warning: 'Warning',
    critical: 'Critical',
};

/** The alerts this administrator has not ignored. */
export const activeAlerts = (alerts: AlertItem[] | undefined): AlertItem[] =>
    (alerts ?? []).filter((alert) => !alert.dismissed);

/** Whether a subject's detail is an English key to translate. */
export const detailKey = (
    alert: AlertItem,
    subject: AlertSubject,
): string | null => {
    if (subject.detail === null) {
        return null;
    }

    if (
        ['nodes-offline', 'storage', 'devices', 'backup-jobs'].includes(
            alert.key,
        )
    ) {
        return DETAIL_LABELS[subject.detail] ?? subject.detail;
    }

    return alert.key === 'usage' ? subject.detail : null;
};
