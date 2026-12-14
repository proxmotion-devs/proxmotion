import { router, useForm } from '@inertiajs/vue3';

import { ref } from 'vue';
import { useDateTime } from '@/composables/useDateTime';
import { destroy as revokeToken } from '@/routes/admin/api-tokens';
import { store, update } from '@/routes/admin/billing-systems';
import { store as storeToken } from '@/routes/admin/billing-systems/tokens';
import type { WebhookEndpoint } from '@/types/admin';

export type ApiToken = {
    uuid: string;
    name: string;
    prefix: string;
    scopes: string[];
    allowed_ips: string[];
    creator: string | null;
    active: boolean;
    revoked: boolean;
    last_used_at: string | null;
    last_used_ip: string | null;
    expires_at: string | null;
};

export type BillingSystem = {
    uuid: string;
    name: string;
    servers_count: number;
    tokens: ApiToken[];
    webhooks: WebhookEndpoint[];
};
export type Props = {
    billingSystems: BillingSystem[];
    scopes: { value: string; label: string }[];
    webhookEvents: { value: string; label: string }[];
    /** Only right after a token was created: its secret, shown once. */
    newToken: { billing_system: string; name: string; secret: string } | null;
};

export function useIndex(props: Readonly<Props>) {
    const { formatDateTime } = useDateTime();

    // Billing system: add or rename.
    const systemDialogOpen = ref(false);
    const editingSystem = ref<BillingSystem | null>(null);
    const systemForm = useForm({ name: '' });

    const openSystemForm = (system: BillingSystem | null) => {
        editingSystem.value = system;
        systemForm.clearErrors();
        systemForm.defaults({ name: system?.name ?? '' });
        systemForm.reset();
        systemDialogOpen.value = true;
    };

    const submitSystem = () => {
        systemForm.submit(
            editingSystem.value ? update(editingSystem.value.uuid) : store(),
            {
                preserveScroll: true,
                onSuccess: () => (systemDialogOpen.value = false),
            },
        );
    };

    // Token of a billing system.
    const tokenDialogOpen = ref(false);
    const tokenSystem = ref<BillingSystem | null>(null);
    const tokenForm = useForm({
        name: '',
        scopes: [] as string[],
        allowed_ips: '',
        expires_at: '',
    });

    const openTokenForm = (system: BillingSystem) => {
        tokenSystem.value = system;
        tokenForm.reset();
        tokenForm.clearErrors();
        // A billing module needs every scope; narrow it down for other integrations.
        tokenForm.scopes = props.scopes.map((scope) => scope.value);
        tokenDialogOpen.value = true;
    };

    const toggleScope = (scope: string, checked: boolean | 'indeterminate') => {
        tokenForm.scopes =
            checked === true
                ? [...new Set([...tokenForm.scopes, scope])]
                : tokenForm.scopes.filter((value) => value !== scope);
    };

    const submitToken = () => {
        if (!tokenSystem.value) {
            return;
        }

        tokenForm.submit(storeToken(tokenSystem.value.uuid), {
            preserveScroll: true,
            onSuccess: () => (tokenDialogOpen.value = false),
        });
    };

    const revoking = ref<ApiToken | null>(null);
    const revokeProcessing = ref(false);

    const revoke = () => {
        if (!revoking.value) {
            return;
        }

        router.visit(revokeToken(revoking.value.uuid), {
            preserveScroll: true,
            onStart: () => (revokeProcessing.value = true),
            onFinish: () => {
                revokeProcessing.value = false;
                revoking.value = null;
            },
        });
    };

    // Webhook endpoint of a billing system; editing happens on its own page.
    const webhookDialogOpen = ref(false);
    const webhookSystem = ref<BillingSystem | null>(null);

    const openWebhookForm = (system: BillingSystem) => {
        webhookSystem.value = system;
        webhookDialogOpen.value = true;
    };

    const statusOf = (token: ApiToken) => {
        if (token.revoked) {
            return { tone: 'danger' as const, label: 'Revoked' };
        }

        return token.active
            ? { tone: 'success' as const, label: 'Active' }
            : { tone: 'warning' as const, label: 'Expired' };
    };
    return {
        formatDateTime,
        systemDialogOpen,
        editingSystem,
        systemForm,
        openSystemForm,
        submitSystem,
        tokenDialogOpen,
        tokenSystem,
        tokenForm,
        openTokenForm,
        toggleScope,
        submitToken,
        revoking,
        revokeProcessing,
        revoke,
        webhookDialogOpen,
        webhookSystem,
        openWebhookForm,
        statusOf,
    };
}
