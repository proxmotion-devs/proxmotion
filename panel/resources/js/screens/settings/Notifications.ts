import { useForm } from '@inertiajs/vue3';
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
        form.events = checked
            ? [...form.events, value]
            : form.events.filter((event) => event !== value);
    };

    const submit = () => form.submit(update(), { preserveScroll: true });
    return { form, toggle, submit };
}
