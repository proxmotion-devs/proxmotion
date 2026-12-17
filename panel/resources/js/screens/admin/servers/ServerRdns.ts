import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { rdns as action } from '@/routes/admin/servers';
export type ServerRdnsProps = {
    server: string;
    address: string;
    ptr: string | null;
    disabled?: boolean;
};
/**
 * Edit the reverse DNS name (PTR) of one address. Empty removes it.
 */
export function useServerRdns(props: Readonly<ServerRdnsProps>) {
    const address = props.address;
    const server = props.server;
    const blocked = () =>
        props.disabled || props.server !== server || props.address !== address;

    const open = ref(false);
    const form = useForm({ address: props.address, hostname: '' });

    const openDialog = () => {
        form.clearErrors();
        form.defaults({ address: props.address, hostname: props.ptr ?? '' });
        form.reset();
        open.value = true;
    };

    const submit = () => {
        if (blocked() || form.processing) return;
        form.submit(action(server), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };
    return { open, form, openDialog, submit };
}
