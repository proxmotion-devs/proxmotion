import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { unsuspend as send } from '@/routes/admin/servers';
export type ServerUnsuspendProps = {
    server: string;
    disabled?: boolean;
};
export function useServerUnsuspend(props: Readonly<ServerUnsuspendProps>) {
    const server = props.server;
    const blocked = () => props.server !== server || props.disabled;

    const open = ref(false);
    const form = useForm({});

    const submit = () => {
        if (!open.value || blocked() || form.processing) return;
        form.submit(send(server), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };

    return { open, form, submit };
}
