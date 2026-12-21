import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { restore } from '@/routes/admin/panel-backups';
import type { BackupError, PanelBackupRow } from './Index';

export type Props = {
    backup: PanelBackupRow;
    preview: {
        panel_version: string;
        schema_version: string;
        created_at: string;
        kind: string;
        driver: string;
        tables: { table: string; rows: number }[];
        rows: number;
        files: number;
        migrations: number;
        compatible: boolean;
        missing_migrations: number;
        extra_migrations: number;
        app_key_matches: boolean;
    } | null;
    error: BackupError;
    /** What must be typed to confirm: the panel's name. */
    confirmation: string;
};

export function usePanelBackupRestore(props: Props) {
    const form = useForm({ confirm: '' });
    const allowed = computed(
        () =>
            props.preview !== null &&
            props.preview.compatible &&
            props.preview.app_key_matches,
    );
    const canConfirm = computed(
        () =>
            allowed.value &&
            !form.processing &&
            form.confirm.trim() === props.confirmation,
    );
    function submit() {
        if (!canConfirm.value) return;
        form.submit(restore(props.backup.uuid));
    }
    return { form, allowed, canConfirm, submit };
}
