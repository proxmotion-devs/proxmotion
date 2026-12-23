import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { usePendingVisit } from '@/lib/pendingVisit';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import { store, update } from '@/routes/admin/backup-targets';
import { reader, testReader } from '@/routes/admin/storages';
import { fields } from '../infrastructure';

export type BackupDestination = {
    uuid: string;
    name: string;
    type: string;
    is_active: boolean;
    customers: boolean;
    retention_days: number | null;
};
export type BackupTargetProps = {
    targets: BackupDestination[];
    /** An Owner signed in to Google on Panel settings. */
    google: boolean;
    manage: boolean;
};

export function useBackupDestination(storage?: number, pbs = false) {
    const open = ref(false);
    const editing = ref('');
    const initial = {
        name: '',
        type: storage ? 'none' : 's3',
        customers: false,
        is_active: true,
        retention_days: '' as number | string,
        endpoint: '',
        region: '',
        bucket: '',
        key: '',
        secret: '',
        allow_http: false,
        base: '',
        host: '',
        port: pbs ? 8007 : 22,
        username: '',
        share: '',
        domain: '',
        datastore: '',
        namespace: '',
        fingerprint: '',
        password: '',
        private_key: '',
    };
    const form = useForm(initial);
    useUnsavedChanges(() => open.value && form.isDirty);
    const { pending, visit } = usePendingVisit();
    watch(open, (value) => {
        if (!value) {
            form.reset();
            form.clearErrors();
        }
    });
    function show(target?: BackupDestination) {
        editing.value = target?.uuid ?? '';
        form.defaults({
            ...initial,
            ...(target
                ? {
                      name: target.name,
                      is_active: target.is_active,
                      type: target.type,
                      customers: target.customers,
                      retention_days: target.retention_days ?? '',
                  }
                : {}),
        });
        form.reset();
        open.value = true;
    }
    function save() {
        if (form.processing) return;
        form.submit(
            storage
                ? reader(storage)
                : editing.value
                  ? update(editing.value)
                  : store(),
            {
                preserveScroll: true,
                onSuccess: () => {
                    open.value = false;
                },
            },
        );
    }
    return {
        open,
        editing,
        show,
        save,
        pending,
        test: () => storage && visit('test', testReader(storage)),
        form: fields(form, Object.keys(initial) as (keyof typeof initial)[]),
    };
}
