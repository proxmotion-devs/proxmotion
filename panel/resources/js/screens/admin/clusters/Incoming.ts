import { fields } from '../infrastructure';
import { router, useForm } from '@inertiajs/vue3';
import { onScopeDispose, ref, watch } from 'vue';
import { incoming } from '@/routes/admin/clusters';
import { permissions as incomingPermissions } from '@/routes/admin/clusters/incoming';
import type { Cluster, PermissionCheck } from '@/types/admin';

export type IncomingMovesProps = {
    cluster: Cluster;
    permissionCheck: PermissionCheck | null;
};
export function useIncomingMoves(props: Readonly<IncomingMovesProps>) {
    const open = ref(false);
    watch(
        open,
        (shown) => {
            if (!shown) form.incoming_token_secret = '';
        },
        { flush: 'sync' },
    );

    const form = useForm({
        incoming_token_id: '',
        incoming_token_secret: '',
        tls_fingerprint: '',
    });

    onScopeDispose(() => {
        form.incoming_token_secret = '';
    });

    watch(
        () => props.cluster.uuid,
        () => {
            open.value = false;
        },
        { flush: 'sync' },
    );
    const openDialog = () => {
        form.clearErrors();
        form.defaults({
            incoming_token_id: props.cluster.incoming_token_id ?? '',
            incoming_token_secret: '',
            tls_fingerprint: props.cluster.tls_fingerprint ?? '',
        });
        form.reset();
        open.value = true;
    };

    const submit = () =>
        open.value &&
        !form.processing &&
        form.submit(incoming(props.cluster.uuid), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });

    const checkPermissions = () =>
        props.cluster.incoming_token_id &&
        router.visit(incomingPermissions(props.cluster.uuid), {
            preserveScroll: true,
        });

    return {
        form: fields(form, [
            'incoming_token_id',
            'incoming_token_secret',
            'tls_fingerprint',
        ]),
        open,
        openDialog,
        submit,
        checkPermissions,
    };
}
