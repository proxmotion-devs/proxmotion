import { router } from '@inertiajs/vue3';
import { enableAntiSpoofing as action } from '@/routes/admin/servers';
export type ServerAntiSpoofingProps = {
    server: string;
    addresses: string[];
    disabled?: boolean;
};

export function useServerAntiSpoofing(
    props: Readonly<ServerAntiSpoofingProps>,
) {
    const server = props.server;
    const blocked = () => props.disabled || props.server !== server;

    function submit(finish: () => void) {
        if (blocked() || !props.addresses.length) return finish();
        router.visit(action(server), {
            preserveScroll: true,
            onFinish: finish,
        });
    }

    return { submit };
}
