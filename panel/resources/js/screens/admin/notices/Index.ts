import { router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { usePendingVisit } from '@/lib/pendingVisit';
import { acknowledge, index } from '@/routes/admin/notices';
import type { Paginated } from '@/types/admin';

export type NoticeSeverity = 'critical' | 'warning' | 'info';
export type NoticeCategory =
    | 'infrastructure'
    | 'servers'
    | 'billing'
    | 'security'
    | 'panel';
export type NoticeState = 'open' | 'acknowledged' | 'resolved' | 'all';
export type NoticeDelivery = {
    id: number;
    kind: 'new' | 'reminder' | 'recovered';
    channel: 'mail' | 'telegram' | 'discord' | 'webhook';
    /** The mail address, for administrators who may see administrators. */
    recipient: string | null;
    status: 'queued' | 'sent' | 'failed';
    error: string | null;
    at: string | null;
};
export type Notice = {
    uuid: string;
    severity: NoticeSeverity;
    category: NoticeCategory;
    /** English key of the event. */
    event: string;
    /** Translated by the server, like the lines. */
    subject: string;
    lines: string[];
    path: string | null;
    occurrences: number;
    /** Whether the panel notices its end. */
    lasts: boolean;
    first_at: string | null;
    last_at: string | null;
    acknowledged_at: string | null;
    acknowledged_by: string | null;
    resolved_at: string | null;
    /** Other notifications of the same outage. */
    incident: { uuid: string; others: number } | null;
    /** Some were not told: they know of the outage behind it. */
    held: boolean;
    deliveries: NoticeDelivery[];
};
export type NoticeFilters = {
    state: NoticeState;
    severity: NoticeSeverity | null;
    category: NoticeCategory | null;
    incident: string | null;
};
export type Props = {
    notices: Paginated<Notice>;
    filters: NoticeFilters;
    severities: NoticeSeverity[];
    categories: NoticeCategory[];
    canAcknowledge: boolean;
};

/** English keys. */
const stateLabels: Record<NoticeState, string> = {
    open: 'Still open',
    acknowledged: 'Taken care of',
    resolved: 'Ended',
    all: 'All',
};
const severityLabels: Record<NoticeSeverity, string> = {
    critical: 'Critical',
    warning: 'Warning',
    info: 'Info',
};
const severityTones = {
    critical: 'danger',
    warning: 'warning',
    info: 'neutral',
} as const;
const categoryLabels: Record<NoticeCategory, string> = {
    infrastructure: 'Infrastructure',
    servers: 'Servers',
    billing: 'Billing',
    security: 'Security',
    panel: 'The panel',
};
const kindLabels: Record<NoticeDelivery['kind'], string> = {
    new: 'Notification',
    reminder: 'Reminder',
    recovered: 'Recovery',
};
const channelLabels: Record<NoticeDelivery['channel'], string> = {
    mail: 'Email',
    telegram: 'Telegram',
    discord: 'Discord',
    webhook: 'Webhook',
};
const statusLabels: Record<NoticeDelivery['status'], string> = {
    queued: 'Queued',
    sent: 'Message sent',
    failed: 'Failed',
};
const statusTones = {
    queued: 'neutral',
    sent: 'success',
    failed: 'danger',
} as const;

const isOpen = (notice: Notice) =>
    notice.acknowledged_at === null && notice.resolved_at === null;

/** The notifications of the panel (docs/adr/0096). */
export function useNotices(props: Props) {
    const form = reactive<{
        state: NoticeState;
        severity: string;
        category: string;
        incident: string;
    }>({
        state: props.filters.state,
        severity: props.filters.severity ?? '',
        category: props.filters.category ?? '',
        incident: props.filters.incident ?? '',
    });
    const { pending, busy, visit } = usePendingVisit();

    function apply() {
        router.visit(
            index({
                query: Object.fromEntries(
                    Object.entries(form).filter(([, value]) => value !== ''),
                ),
            }),
            { preserveScroll: true, preserveState: true },
        );
    }
    function show(state: NoticeState) {
        form.state = state;
        apply();
    }

    /** Everything that belongs to one outage, also what is over; without one, the usual list. */
    function showIncident(incident: string | null) {
        Object.assign(form, {
            state: incident === null ? 'open' : 'all',
            severity: '',
            category: '',
            incident: incident ?? '',
        });
        apply();
    }

    const open = computed(() => props.notices.data.filter(isOpen));
    function take(notices: Notice[], key: string) {
        const uuids = notices.filter(isOpen).map((notice) => notice.uuid);
        if (uuids.length === 0 || !props.canAcknowledge) return;
        visit(key, acknowledge(), { data: { notices: uuids } });
    }

    return {
        form,
        apply,
        show,
        showIncident,
        open,
        pending,
        busy,
        isOpen,
        acknowledge: (notice: Notice) => take([notice], notice.uuid),
        acknowledgeAll: () => take(open.value, 'all'),
        failed: (notice: Notice) =>
            notice.deliveries.filter((row) => row.status === 'failed').length,
        stateLabels,
        severityLabels,
        severityTones,
        categoryLabels,
        kindLabels,
        channelLabels,
        statusLabels,
        statusTones,
    };
}
