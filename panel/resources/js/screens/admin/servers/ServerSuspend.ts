import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import type { Ref } from 'vue';
import { suspend as send } from '@/routes/admin/servers';
export type ServerSuspendProps = {
    server: string;
    takeOver?: boolean;
    /** The panel's suspend mode pauses servers instead of shutting them down (docs/adr/0058). */
    paused?: boolean;
    disabled?: boolean;
    /** Without its own button: opened from elsewhere (the power menu) through v-model:open. */
    trigger?: boolean;
};
export function useServerSuspend(
    props: Readonly<ServerSuspendProps>,
    open: Ref<boolean>,
) {
    const server = props.server;
    const blocked = () => props.server !== server || props.disabled;
    const form = useForm({ reason: '' });

    const openDialog = () => {
        open.value = true;
    };

    // A fresh form each time it opens, whichever button opened it.
    watch(open, (value) => {
        if (value) {
            form.clearErrors();
            form.reset();
        }
    });

    const submit = () => {
        if (!open.value || blocked() || form.processing) return;
        form.submit(send(server), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };

    const description = computed(() =>
        props.takeOver
            ? 'The panel suspended this server itself. It then stays suspended until you or the billing system unsuspend it.'
            : props.paused
              ? 'The server is paused with its memory kept and continues where it stopped when it is unsuspended. Its disks and IP addresses are kept.'
              : 'The server is shut down (cleanly first, its power cut after the shutdown timeout) and stays off until it is unsuspended. Its disks and IP addresses are kept.',
    );

    return { form, openDialog, submit, description };
}
