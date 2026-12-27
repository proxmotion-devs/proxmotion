import { useForm } from '@inertiajs/vue3';
import { actionErrors } from '@/lib/actionErrors';
import { useTypedConfirmation } from '@/composables/useTypedConfirmation';
import { computed, ref, toRef, useId } from 'vue';
import { destroy, rebuild, trialReset } from '@/routes/admin/servers';

export type ServerConfirmationProps = {
    server: string;
    operation: 'terminate' | 'rebuild' | 'trial-reset';
    hostname: string;
    description: string;
    disabled?: boolean;
    /** Its node or cluster is out of reach: it may be deleted from the panel alone. */
    nodeLost?: boolean;
};
export function useServerConfirmation(
    props: Readonly<ServerConfirmationProps>,
) {
    const route = () =>
        ({ terminate: destroy, rebuild, 'trial-reset': trialReset })[
            props.operation
        ](props.server);
    const form = useForm({ confirm_hostname: '', node_gone: false });
    const canWriteOff = computed(
        () => props.operation === 'terminate' && props.nodeLost === true,
    );
    const inputId = `confirm-hostname-${useId()}`;

    const error = ref<string | null>(null);
    const { open, choose, confirm, canConfirm, cancel } = useTypedConfirmation(
        () =>
            props.disabled
                ? null
                : {
                      action: props.operation,
                      targets: [{ id: props.server, name: props.hostname }],
                      phrase: props.hostname,
                      warning: props.description,
                  },
        toRef(form, 'confirm_hostname'),
        () => form.processing,
        'hostname',
        () => {
            const feedback = actionErrors((message) => {
                error.value = message;
            });
            // Back in reach since it was ticked: deleted as usual.
            if (!canWriteOff.value) form.node_gone = false;
            form.submit(route(), {
                preserveScroll: true,
                ...feedback,
                onStart: () => {
                    error.value = null;
                },
                onSuccess: (page) => {
                    feedback.onFlash(page.flash ?? {});
                    if (!error.value) cancel();
                },
            });
        },
    );
    function openDialog() {
        if (form.processing || open.value) return;
        form.clearErrors();
        error.value = null;
        form.node_gone = false;
        choose();
    }

    return {
        form,
        inputId,
        canWriteOff,
        error,
        open,
        openDialog,
        confirm,
        canConfirm,
        cancel,
    };
}
