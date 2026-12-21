import { router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { exportMethod as exportCsv, index } from '@/routes/admin/activity';
import type { Paginated } from '@/types/admin';

export type ActivitySource = 'admin' | 'api' | 'system' | 'scheduler' | 'cli';
export type ActivityResult = 'succeeded' | 'failed' | 'refused';
export type ActivityEntry = {
    id: number;
    created_at: string | null;
    action: string;
    /** null for entries written before 1.1.0. */
    result: ActivityResult | null;
    result_message: string | null;
    source: ActivitySource | null;
    ip_address: string | null;
    user_agent: string | null;
    actor: {
        kind: 'user' | 'token' | 'system';
        uuid: string | null;
        name: string | null;
        email: string | null;
        role: string | null;
    };
    subject: {
        type: string | null;
        uuid: string | null;
        label: string | null;
        vmid: number | null;
        addresses: string[];
    };
    properties: Record<string, unknown> | null;
};
export type ActivityFilters = {
    q: string | null;
    action: string | null;
    result: ActivityResult | null;
    source: ActivitySource | null;
    subject: string | null;
    from: string | null;
    to: string | null;
};
export type Props = {
    entries: Paginated<ActivityEntry>;
    filters: ActivityFilters;
    sources: ActivitySource[];
    results: ActivityResult[];
    canExport: boolean;
};

/** What each source is called (English keys). */
export const sourceLabels: Record<ActivitySource, string> = {
    admin: 'Admin panel',
    api: 'Billing API',
    system: 'Background job',
    scheduler: 'Scheduler',
    cli: 'Command line',
};
export const resultLabels: Record<ActivityResult, string> = {
    succeeded: 'Succeeded',
    failed: 'Failed',
    refused: 'Refused',
};
export const resultTones = {
    succeeded: 'success',
    failed: 'danger',
    refused: 'warning',
} as const;

/** The filters with empty ones left out, as the query string sends them. */
function query(filters: Record<string, string | null>) {
    return Object.fromEntries(
        Object.entries(filters).filter(
            ([, value]) => value !== null && value !== '',
        ),
    ) as Record<string, string>;
}

export function useActivityLog(props: Props) {
    const form = reactive<Record<keyof ActivityFilters, string>>({
        q: props.filters.q ?? '',
        action: props.filters.action ?? '',
        result: props.filters.result ?? '',
        source: props.filters.source ?? '',
        subject: props.filters.subject ?? '',
        from: props.filters.from ?? '',
        to: props.filters.to ?? '',
    });

    function apply() {
        router.visit(index({ query: query(form) }), {
            preserveScroll: true,
            preserveState: true,
        });
    }
    function reset() {
        (Object.keys(form) as (keyof ActivityFilters)[]).forEach(
            (key) => (form[key] = ''),
        );
        apply();
    }
    /** Narrow the log to one record or person. */
    function only(uuid: string | null) {
        if (uuid === null) return;
        form.subject = uuid;
        apply();
    }

    const filtered = computed(() =>
        Object.values(props.filters).some((value) => value !== null),
    );
    const exportUrl = computed(() =>
        props.canExport ? exportCsv({ query: query(props.filters) }).url : null,
    );
    const actorName = (entry: ActivityEntry) =>
        entry.actor.name ??
        (entry.actor.kind === 'system' ? 'Proxmotion' : 'Unknown');

    return {
        form,
        apply,
        reset,
        only,
        filtered,
        exportUrl,
        actorName,
        sourceLabels,
        resultLabels,
        resultTones,
    };
}
