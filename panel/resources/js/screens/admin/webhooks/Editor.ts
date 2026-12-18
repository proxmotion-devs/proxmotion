import { useForm } from '@inertiajs/vue3';
import { watch, type Ref } from 'vue';
import { store } from '@/routes/admin/billing-systems/webhooks';
import { update } from '@/routes/admin/webhooks';
import type { WebhookEndpoint } from '@/types/admin';
export type WebhookEditorProps = {
    system: string;
    events: { value: string; label: string }[];
    /** The endpoint being edited; null to add one. */
    endpoint: WebhookEndpoint | null;
    description?: string;
};
export function useWebhookEditor(
    props: Readonly<WebhookEditorProps>,
    open: Ref<boolean>,
) {
    watch([() => props.system, () => props.endpoint?.uuid], () => {
        open.value = false;
    });

    const form = useForm({
        url: '',
        events: [] as string[],
        active: true,
    });

    // Fill the form each time the dialog opens.
    watch(
        open,
        (value) => {
            if (!value) {
                return;
            }

            form.clearErrors();
            form.defaults({
                url: props.endpoint?.url ?? '',
                // A new endpoint usually wants everything; narrow it down if needed.
                events:
                    props.endpoint?.events ?? props.events.map((e) => e.value),
                active: props.endpoint?.active ?? true,
            });
            form.reset();
        },
        { immediate: true },
    );

    const toggleEvent = (event: string, checked: boolean | 'indeterminate') => {
        form.events =
            checked === true
                ? [...new Set([...form.events, event])]
                : form.events.filter((value) => value !== event);
    };

    const submit = () => {
        if (
            !open.value ||
            form.processing ||
            form.events.some(
                (event) => !props.events.some((item) => item.value === event),
            )
        )
            return;
        form.submit(
            props.endpoint ? update(props.endpoint.uuid) : store(props.system),
            {
                preserveScroll: true,
                onSuccess: () => (open.value = false),
            },
        );
    };

    return { form, toggleEvent, submit };
}
