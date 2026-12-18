import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { resetPassword as send } from '@/routes/admin/servers';
export type ServerPasswordResetProps = {
    server: string;
    disabled?: boolean;
};
export function useServerPasswordReset(
    props: Readonly<ServerPasswordResetProps>,
) {
    const server = props.server;
    const blocked = () => props.server !== server || props.disabled;

    const open = ref(false);
    const processing = ref(false);

    const confirm = () => {
        if (!open.value || blocked() || processing.value) return;
        processing.value = true;
        router.visit(send(server), {
            preserveScroll: true,

            onFinish: () => {
                processing.value = false;
                open.value = false;
            },
        });
    };

    return { open, processing, confirm };
}
