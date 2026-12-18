import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import type { OsPlatform } from '@/types/admin';
import { hostname as action } from '@/routes/admin/servers';
export type ServerHostnameProps = {
    server: string;
    hostname: string;
    platform: OsPlatform;
    disabled?: boolean;
};
/**
 * Rename the server (docs/adr/0012): in the panel at once, inside the server
 * through the guest agent. Windows applies the name at its next restart.
 */
export function useServerHostname(props: Readonly<ServerHostnameProps>) {
    const server = props.server;
    const blocked = () => props.disabled || props.server !== server;

    const open = ref(false);
    const form = useForm({ hostname: props.hostname, reboot: false });

    const openDialog = () => {
        form.clearErrors();
        form.defaults({ hostname: props.hostname, reboot: false });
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
