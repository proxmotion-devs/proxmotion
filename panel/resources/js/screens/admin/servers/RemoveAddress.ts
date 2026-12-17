import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { addresses as action } from '@/routes/admin/servers';
export type RemoveAddressProps = {
    server: string;
    address: string;
    disabled?: boolean;
};
/**
 * Removes one additional address of a server after confirmation
 * (docs/adr/0028): the same request as the edit dialog, with only this address.
 */
export function useRemoveAddress(props: Readonly<RemoveAddressProps>) {
    const address = props.address;
    const server = props.server;
    const blocked = () =>
        props.disabled || props.server !== server || props.address !== address;

    const open = ref(false);
    const form = useForm({ remove: [props.address] });
    // The server reports why it refused under "addresses".
    const errors = computed(
        () => form.errors as Record<string, string | undefined>,
    );

    const confirm = () => {
        if (blocked() || form.processing) return;
        form.submit(action(server), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };
    return { open, form, errors, confirm };
}
