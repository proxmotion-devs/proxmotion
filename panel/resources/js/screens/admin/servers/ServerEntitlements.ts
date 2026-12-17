import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useDateTime } from '@/composables/useDateTime';
import { destroy } from '@/routes/admin/app-entitlements';
import type {
    AppEntitlement,
    AppEntitlementSource,
    Option,
} from '@/types/admin';
import { appEntitlements as action } from '@/routes/admin/servers';

export type ServerEntitlementsProps = {
    entitlements: AppEntitlement[];
    /** Paid apps that fit the server and have no active entitlement. */
    options: Option[];
    server: string;
    disabled?: boolean;
};
/**
 * Rights to install paid apps on the server (docs/adr/0019): granted by an
 * order, the billing system or an administrator. Revoking only stops new
 * installs; an installed copy stays.
 */
export function useServerEntitlements(
    props: Readonly<ServerEntitlementsProps>,
) {
    const server = props.server;

    const { formatDateTime } = useDateTime();

    const sourceLabels: Record<AppEntitlementSource, string> = {
        order: 'Ordered with the server',
        api: 'Billing system',
        admin: 'Administrator',
    };

    // Grant
    const open = ref(false);
    const form = useForm({ app: null as string | null, reference: '' });

    const openDialog = () => {
        form.clearErrors();
        form.app = props.options[0]?.value ?? null;
        form.reference = '';
        open.value = true;
    };

    const grant = () => {
        if (
            server !== props.server ||
            props.disabled ||
            form.processing ||
            !props.options.some((option) => option.value === form.app)
        )
            return;
        form.submit(action(server), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };
    // Revoke
    const revoking = ref<AppEntitlement | null>(null);
    const revokeOpen = ref(false);
    const revokeForm = useForm({});

    const askRevoke = (entitlement: AppEntitlement) => {
        revoking.value = entitlement;
        revokeOpen.value = true;
    };

    const revoke = () => {
        if (
            server === props.server &&
            revoking.value &&
            !revokeForm.processing &&
            props.entitlements.some(
                (item) => item.uuid === revoking.value?.uuid && item.active,
            )
        ) {
            revokeForm.submit(destroy(revoking.value.uuid), {
                preserveScroll: true,
                onSuccess: () => (revokeOpen.value = false),
            });
        }
    };

    return {
        sourceLabels,
        open,
        form,
        openDialog,
        grant,
        revoking,
        revokeOpen,
        revokeForm,
        askRevoke,
        revoke,
        formatDateTime,
    };
}
