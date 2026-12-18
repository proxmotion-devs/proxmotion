import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { reapplyAddresses as action } from '@/routes/admin/servers';
export type ReapplyAddressesProps = {
    server: string;
    disabled?: boolean;
};
/**
 * Asks for confirmation, then applies the server's addresses again: the
 * firewall IP set and the address script inside the server (docs/adr/0028 §3).
 */
export function useReapplyAddresses(props: Readonly<ReapplyAddressesProps>) {
    const server = props.server;
    const blocked = () => props.disabled || props.server !== server;

    const open = ref(false);
    const processing = ref(false);

    const confirm = () => {
        if (blocked() || processing.value) return;
        processing.value = true;
        router.visit(action(server), {
            preserveScroll: true,

            onFinish: () => {
                processing.value = false;
                open.value = false;
            },
        });
    };

    return { open, processing, confirm };
}
