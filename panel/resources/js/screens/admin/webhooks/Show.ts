import { setLayoutProps, usePoll } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { usePendingVisit } from '@/lib/pendingVisit';
import { useDateTime } from '@/composables/useDateTime';
import { index } from '@/routes/admin/billing-systems';
import { ping, secret, show } from '@/routes/admin/webhooks';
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
    /** Only right after the endpoint was created or its secret replaced. */
    newSecret: string | null;
};

export function useShow(props: Readonly<Props>) {
    setLayoutProps({
        breadcrumbs: [
            { title: 'Billing systems', href: index() },
            { title: props.billingSystem.name, href: index() },
            { title: 'Webhook', href: show(props.endpoint.uuid) },
        ],
    });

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
    const post = (key: string, action: ReturnType<typeof ping>) =>
        visit(key, action);

    const replaceSecret = () =>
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
        post,
        replaceSecret,
        prettyPayload,
    };
}
