import { useForm } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { update } from '@/routes/notifications';

export type Props = {
    events: { value: string; label: string }[];
    selected: string[];
    enabled: boolean;
    verified: boolean;
};

export function useNotifications(props: Readonly<Props>) {
    const form = useForm({ events: [...props.selected] });

    const toggle = (value: string, checked: boolean) => {
        if (
            !props.events.some((event) => event.value === value) ||
            checked === form.events.includes(value)
        )
            return;
        form.events = checked
            ? [...form.events, value]
            : form.events.filter((event) => event !== value);
    };

    const submit = () => {
        if (!form.processing) form.submit(update(), { preserveScroll: true });
    };
    return {
        form: reactive({
            get events() {
                return [...form.events];
            },
            get processing() {
                return form.processing;
            },
            get saved() {
                return form.recentlySuccessful;
            },
            get errors() {
                return form.errors;
            },
        }),
        toggle,
        submit,
    };
}
