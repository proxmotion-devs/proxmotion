import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useDateTime } from '@/composables/useDateTime';
import { usePermissions } from '@/composables/usePanelContext';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import { store as storeOnCluster } from '@/routes/admin/clusters/notes';
import { store as storeOnNode } from '@/routes/admin/nodes/notes';
import { destroy, update } from '@/routes/admin/notes';
import { store as storeOnServer } from '@/routes/admin/servers/notes';
import type { InternalNote } from '@/types/admin';

export type InternalNotesProps = {
    /** The record the notes belong to. */
    subject: 'server' | 'node' | 'cluster';
    uuid: string;
    notes: InternalNote[];
};

const stores = {
    server: storeOnServer,
    node: storeOnNode,
    cluster: storeOnCluster,
};

/**
 * Staff notes on a server, node or cluster (docs/adr/0091): plain text, shown
 * as text and never as HTML.
 */
export function useInternalNotes(props: Readonly<InternalNotesProps>) {
    const { subject, uuid } = props;
    const { can } = usePermissions();
    const { formatDateTime } = useDateTime();
    const open = ref(false);
    const editing = ref<InternalNote | null>(null);
    const deleting = ref<InternalNote | null>(null);
    const processing = ref(false);
    const form = useForm({ body: '', is_pinned: false });
    useUnsavedChanges(() => open.value && form.isDirty);

    const start = (note: InternalNote | null) => {
        editing.value = note;
        form.clearErrors();
        form.defaults({
            body: note?.body ?? '',
            is_pinned: note?.is_pinned ?? false,
        });
        form.reset();
        open.value = true;
    };

    const submit = () => {
        if (!open.value || form.processing || form.body.trim() === '') return;
        form.submit(
            editing.value ? update(editing.value.uuid) : stores[subject](uuid),
            { preserveScroll: true, onSuccess: () => (open.value = false) },
        );
    };

    const remove = () => {
        const note = deleting.value;
        if (!note || processing.value) return;
        processing.value = true;
        router.visit(destroy(note.uuid), {
            preserveScroll: true,
            onFinish: () => {
                processing.value = false;
                deleting.value = null;
            },
        });
    };

    return {
        open,
        form,
        editing,
        deleting,
        processing,
        canWrite: computed(() => can('notes.manage')),
        canDelete: computed(() => can('notes.delete')),
        add: () => start(null),
        edit: (note: InternalNote) => start(note),
        submit,
        remove,
        formatDateTime,
    };
}
