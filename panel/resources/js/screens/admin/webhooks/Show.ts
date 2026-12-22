import { setLayoutProps, usePoll, usePage } from '@inertiajs/vue3';
import { computed, ref, watch, onScopeDispose } from 'vue';
import { usePendingVisit } from '@/lib/pendingVisit';
import { useShownOnce } from '@/lib/versionReload';
import { useDateTime } from '@/composables/useDateTime';
import { index } from '@/routes/admin/billing-systems';
import { redeliver } from '@/routes/admin/webhook-deliveries';
import { WEBHOOK_DELIVERY_TONES } from '@/types/admin';
import { destroy, ping, secret, show } from '@/routes/admin/webhooks';
import type {
    Paginated,
    WebhookDelivery,
    WebhookEndpoint,
} from '@/types/admin';

export type Props = {
    endpoint: WebhookEndpoint;
    billingSystem: { uuid: string; name: string };
    deliveries: Paginated<WebhookDelivery>;
    events: { value: string; label: string }[];
};

export function useShow(props: Readonly<Props>) {
    watch(
        () => props.endpoint.uuid,
        () =>
            setLayoutProps({
                breadcrumbs: [
                    { title: 'Billing systems', href: index() },
                    { title: props.billingSystem.name, href: index() },
                    { title: 'Webhook', href: show(props.endpoint.uuid) },
                ],
            }),
        { immediate: true },
    );

    const { formatDateTime } = useDateTime();

    // Refresh while deliveries are still being sent.
    const { start, stop } = usePoll(
        5000,
        { only: ['endpoint', 'deliveries'] },
        { autoStart: false },
    );
    const sending = computed(() =>
        props.deliveries.data.some((delivery) => delivery.status === 'pending'),
    );
    watch(sending, (value) => (value ? start() : stop()), { immediate: true });

    const editOpen = ref(false);
    const replaceOpen = ref(false);
    const expanded = ref<string | null>(null);

    // A test event and a delivery wait for the receiver's answer.
    const { pending, busy, visit } = usePendingVisit();
    const page = usePage();
    const newSecret = ref<string | null>(null);
    useShownOnce(() => newSecret.value !== null);
    function dismissSecret() {
        newSecret.value = null;
    }
    watch(
        () => props.endpoint.uuid,
        () => {
            dismissSecret();
            expanded.value = null;
            replaceOpen.value = false;
            editOpen.value = false;
        },
        { flush: 'sync' },
    );
    watch(
        () => page.flash?.newWebhookSecret,
        (value) => {
            const item = value as
                | { endpoint: string; secret: string }
                | undefined;
            if (item)
                newSecret.value =
                    item.endpoint === props.endpoint.uuid ? item.secret : null;
        },
        { immediate: true },
    );
    onScopeDispose(() => {
        stop();
        dismissSecret();
    });
    const sendTest = () => visit('ping', ping(props.endpoint.uuid));
    function retryDelivery(id: string) {
        if (
            props.deliveries.data.some(
                (item) => item.uuid === id && item.status !== 'pending',
            )
        )
            visit(id, redeliver(id));
    }
    function remove(finish: () => void) {
        if (pending.value !== null) {
            finish();
            return;
        }
        visit('delete', destroy(props.endpoint.uuid), { onFinish: finish });
    }

    const replaceSecret = () =>
        replaceOpen.value &&
        visit('secret', secret(props.endpoint.uuid), {
            onFinish: () => (replaceOpen.value = false),
        });

    const prettyPayload = (payload: string) => {
        try {
            return JSON.stringify(JSON.parse(payload), null, 2);
        } catch {
            return payload;
        }
    };
    return {
        formatDateTime,
        editOpen,
        replaceOpen,
        expanded,
        pending,
        busy,
        newSecret,
        dismissSecret,
        WEBHOOK_DELIVERY_TONES,
        sendTest,
        retryDelivery,
        remove,
        replaceSecret,
        prettyPayload,
    };
}
