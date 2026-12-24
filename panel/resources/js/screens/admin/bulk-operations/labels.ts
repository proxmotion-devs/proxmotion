export type BulkKind = 'power' | 'move' | 'move_disk';
export type BulkAction = 'start' | 'shutdown' | 'stop' | 'reboot';
export type BulkStatus = 'running' | 'paused' | 'cancelled' | 'finished';
export type BulkItemStatus =
    | 'pending'
    | 'running'
    | 'settling'
    | 'succeeded'
    | 'failed'
    | 'cancelled';

export type BulkOperationSummary = {
    uuid: string;
    kind: BulkKind;
    action: BulkAction | null;
    status: BulkStatus;
    /** Nothing of it runs any more; a cancelled one may still be finishing servers. */
    settled: boolean;
    source_node: string | null;
    source_storage: string | null;
    user: string | null;
    created_at: string | null;
    finished_at: string | null;
};

type Subject = {
    kind: BulkKind;
    action: BulkAction | null;
    source_node?: string | null;
    source_storage?: string | null;
};

/** What an operation does, as an English key. */
export function bulkTitle(subject: Subject): string {
    if (subject.kind === 'power')
        return {
            start: 'Start servers',
            shutdown: 'Shut down servers',
            stop: 'Stop servers',
            reboot: 'Restart servers',
        }[subject.action ?? 'stop'];
    if (subject.kind === 'move')
        return subject.source_node ? 'Empty a node' : 'Move servers';
    return subject.source_storage ? 'Empty a storage' : 'Move server disks';
}

export const bulkStatusLabels: Record<BulkStatus, string> = {
    running: 'Running',
    paused: 'Paused',
    cancelled: 'Cancelled',
    finished: 'Finished',
};

export const bulkItemLabels: Record<BulkItemStatus, string> = {
    pending: 'Waiting',
    running: 'Running',
    settling: 'Checking with Proxmox',
    succeeded: 'Done',
    failed: 'Failed',
    cancelled: 'Not started',
};

export const bulkItemTones = {
    pending: 'neutral',
    running: 'progress',
    settling: 'warning',
    succeeded: 'success',
    failed: 'danger',
    cancelled: 'neutral',
} as const;
