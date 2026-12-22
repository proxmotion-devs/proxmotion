import { usePoll } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { trans } from 'laravel-vue-i18n';
import { useDateTime } from '@/composables/useDateTime';
import { usePendingVisit } from '@/lib/pendingVisit';
import {
    destroy,
    email,
    store,
    test,
    verify,
} from '@/routes/admin/panel-backups';
import type { Paginated } from '@/types/admin';

/** An error the server stored as an English key with its placeholders. */
export type BackupError = {
    key: string;
    replace: Record<string, string>;
} | null;
export type PanelBackupKind =
    | 'manual'
    | 'scheduled'
    | 'pre_update'
    | 'pre_restore';
export type PanelBackupRow = {
    uuid: string;
    kind: PanelBackupKind;
    status: 'running' | 'succeeded' | 'failed';
    file: string | null;
    size: number | null;
    panel_version: string;
    rows: number | null;
    tables: number | null;
    files: number | null;
    copies: { target: string; status: string; error: BackupError }[];
    error: BackupError;
    by: string | null;
    created_at: string | null;
    finished_at: string | null;
    local: boolean;
    email_status: 'queued' | 'sent' | 'too_large' | 'failed' | null;
    email_error: string | null;
    email_sent_at: string | null;
    can_email: boolean;
    verified_at: string | null;
    verify_ok: boolean | null;
    verify_error: BackupError;
    restore_tested_at: string | null;
    restore_test_ok: boolean | null;
    restore_test_error: BackupError;
    restored_at: string | null;
};
type Moment = { uuid: string; at: string | null; ok: boolean | null } | null;
export type Props = {
    backups: Paginated<PanelBackupRow>;
    status: {
        last_attempt: Moment;
        last_success: Moment;
        last_verified: Moment;
        last_restore_test: Moment;
        next_scheduled: string | null;
        schedule: 'none' | 'daily' | 'weekly' | 'monthly';
        key: boolean;
        email_enabled: boolean;
        email_mailer: boolean;
        targets: string[];
        pending: 'queued' | 'running' | null;
        busy: boolean;
        restore: {
            status: 'running' | 'succeeded' | 'failed';
            at: string;
            step?: string;
            file?: string | null;
            by?: string | null;
            error?: BackupError;
        } | null;
    };
    can: { manage: boolean; restore: boolean; settings: boolean };
};

/** What each kind is called (English keys). */
export const kindLabels: Record<PanelBackupKind, string> = {
    manual: 'Manual',
    scheduled: 'Scheduled',
    pre_update: 'Before an upgrade',
    pre_restore: 'Before a restore',
};
export const scheduleLabels: Record<Props['status']['schedule'], string> = {
    none: 'Only when started by hand',
    daily: 'Every day',
    weekly: 'Every Monday',
    monthly: 'On the 1st of every month',
};
export const statusTones = {
    running: 'progress',
    succeeded: 'success',
    failed: 'danger',
} as const;
export const statusLabels = {
    running: 'Running',
    succeeded: 'Succeeded',
    failed: 'Failed',
} as const;

export function usePanelBackups(props: Props) {
    const { pending, visit } = usePendingVisit();
    const { formatDateTime } = useDateTime();

    function backUpNow() {
        if (!props.can.manage || !props.status.key) return;
        visit('store', store());
    }
    function check(backup: PanelBackupRow) {
        visit('verify:' + backup.uuid, verify(backup.uuid));
    }
    function testRestore(backup: PanelBackupRow) {
        visit('test:' + backup.uuid, test(backup.uuid));
    }
    function removeBackup(backup: PanelBackupRow) {
        visit('destroy:' + backup.uuid, destroy(backup.uuid));
    }
    function sendEmail(backup: PanelBackupRow) {
        if (props.can.manage && backup.can_email) {
            visit('email:' + backup.uuid, email(backup.uuid));
        }
    }
    function emailResult(backup: PanelBackupRow) {
        switch (backup.email_status) {
            case 'queued':
                return trans('Backup email queued.');
            case 'failed':
                return trans(backup.email_error ?? 'Panel backup email failed');
            case 'too_large':
                return trans('Too large to attach. Notice sent at :time.', {
                    time: formatDateTime(backup.email_sent_at),
                });
            case 'sent':
                return trans('Backup emailed at :time.', {
                    time: formatDateTime(backup.email_sent_at),
                });
        }
    }

    // Long operations run in the queue: refresh while one runs.
    const busy = computed(
        () =>
            props.status.busy ||
            props.backups.data.some(
                (backup) =>
                    backup.status === 'running' ||
                    backup.email_status === 'queued',
            ),
    );
    const { start, stop } = usePoll(
        5000,
        { only: ['backups', 'status'] },
        { autoStart: false },
    );
    watch(busy, (value) => (value ? start() : stop()), { immediate: true });

    const usable = (backup: PanelBackupRow) =>
        backup.status === 'succeeded' && backup.file !== null;

    return {
        pending,
        busy,
        usable,
        backUpNow,
        check,
        testRestore,
        sendEmail,
        emailResult,
        removeBackup,
        kindLabels,
        scheduleLabels,
        statusTones,
        statusLabels,
    };
}
