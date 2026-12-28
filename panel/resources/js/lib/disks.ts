import type { NodeDisk } from '@/types/admin';

/** What SMART answered, as an English key (docs/adr/0101). */
export function smartLabel(disk: NodeDisk): string {
    switch (disk.smart_state) {
        case 'unsupported':
            return 'Gives no SMART data';
        case 'failed':
            return 'SMART could not be read';
        case 'read':
            return disk.smart === 'FAILED' ? 'Failing' : 'Passed';
        default:
            return disk.smart ?? '—';
    }
}

/** Why no rated life is shown, as an English key. */
export function lifeLabel(disk: NodeDisk): string {
    if (disk.type === 'hdd') {
        return 'Only SSDs report this';
    }

    return disk.type === 'ssd' || disk.type === 'nvme' ? 'Not reported' : '—';
}

/**
 * The counters the disk reports: an English key with its placeholder, and
 * whether it is a sign of trouble.
 */
export function diskCounters(
    disk: NodeDisk,
    formatBytes: (bytes: number) => string,
    formatNumber: (value: number) => string,
): { key: string; value: string; trouble: boolean }[] {
    const d = disk.smart_details ?? {};
    const counters: [string, number | undefined, boolean][] = [
        ['Pending sectors: :value', d.pending_sectors, true],
        ['Uncorrectable errors: :value', d.uncorrectable_errors, true],
        ['Replaced sectors: :value', d.reallocated_sectors, true],
        ['Spare blocks: :value %', d.spare_percent, false],
        ['Hours in use: :value', d.power_on_hours, false],
        ['Starts: :value', d.power_cycles, false],
    ];
    const list = counters
        .filter(([, value]) => value !== undefined)
        .map(([key, value, sign]) => ({
            key,
            value: formatNumber(value ?? 0),
            trouble: sign && (value ?? 0) > 0,
        }));

    if (d.written_bytes !== undefined) {
        list.push({
            key: 'Written: :value',
            value: formatBytes(d.written_bytes),
            trouble: false,
        });
    }

    return list;
}
