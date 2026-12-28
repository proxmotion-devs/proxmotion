import type { BackupCondition, StatusTone } from '@/types/admin';

/** What the storage says of a backup, worst first; labels are English keys. */
export function backupMarks(
    backup: Partial<BackupCondition>,
): { label: string; tone: StatusTone }[] {
    const marks: { label: string; tone: StatusTone }[] = [];
    if (backup.missing_since) {
        marks.push({ label: 'Missing', tone: 'danger' });
    }
    if (backup.verified === false) {
        marks.push({ label: 'Verification failed', tone: 'danger' });
    } else if (backup.verified) {
        marks.push({ label: 'Verified', tone: 'success' });
    }
    if (backup.encrypted) {
        marks.push({ label: 'Encrypted', tone: 'neutral' });
    }
    if (backup.protected) {
        marks.push({ label: 'Protected', tone: 'neutral' });
    }

    return marks;
}
