import { useForm } from '@inertiajs/vue3';
import { actionErrors } from '@/lib/actionErrors';
import { useTypedConfirmation } from '@/composables/useTypedConfirmation';
import { ref, toRef, useId } from 'vue';
import { destroy, rebuild, trialReset } from '@/routes/admin/servers';

export type ServerConfirmationProps = {
    server: string;
    operation: 'terminate' | 'rebuild' | 'trial-reset';
    hostname: string;
    description: string;
    disabled?: boolean;
};
export function useServerConfirmation(
    props: Readonly<ServerConfirmationProps>,
) {
    const route = () =>
        ({ terminate: destroy, rebuild, 'trial-reset': trialReset })[
            props.operation
        ](props.server);
    const form = useForm({ confirm_hostname: '' });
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
        choose();
    }

    return {
        form,
        inputId,
        error,
        open,
        openDialog,
        confirm,
        canConfirm,
        cancel,
    };
}
