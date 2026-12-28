import { router, useForm, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { useLiveReload } from '@/composables/useLiveReload';
import { usePagination } from '@/composables/usePagination';
import { usePermissions } from '@/composables/usePanelContext';
import { usePendingVisit } from '@/lib/pendingVisit';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import {
    destroy,
    finish,
    index,
    store,
} from '@/routes/admin/maintenance-windows';
import type { Paginated } from '@/types/admin';

/** One planned maintenance of a node (docs/adr/0100). */
export type MaintenanceWindow = {
    uuid: string;
    status: 'scheduled' | 'active' | 'finished' | 'cancelled';
    /** Without a uuid once the node was removed from the panel. */
    node: { uuid: string | null; name: string; cluster: string };
    by: string | null;
    reason: string | null;
    starts_at: string;
    ends_at: string;
    started_at: string | null;
    finished_at: string | null;
    overdue: boolean;
    evacuate: boolean;
    auto_finish: boolean;
    /** The bulk operation that moves its servers away. */
    operation: string | null;
    checks: {
        key: string;
        state: 'ok' | 'warning' | 'failed';
        /** English key with its placeholders. */
        text: string;
        params: Record<string, string> | [];
    }[];
    note: { key: string; params?: Record<string, string> } | null;
};
export type OpenMaintenanceWindow = MaintenanceWindow & {
    /** The panel's servers on the node now. */
    servers: number;
    evacuating: boolean;
};
export type Props = {
    open: OpenMaintenanceWindow[];
    history: Paginated<MaintenanceWindow>;
    node: { uuid: string; name: string } | null;
    nodes: { uuid: string; name: string; cluster: string }[];
    maxConcurrency: number;
};

export function useIndex(props: Readonly<Props>) {
    const page = usePage();
    const { can } = usePermissions();
    const { visit, busy, pending } = usePendingVisit();
    const planning = ref(false);
    /** The window whose end needs a confirmation, as a check failed. */
    const ending = ref<OpenMaintenanceWindow | null>(null);
    const form = useForm({
        node: props.node?.uuid ?? '',
        starts_at: '',
        ends_at: '',
        reason: '',
        evacuate: false,
        concurrency: 1,
        auto_finish: false,
    });
    useUnsavedChanges(() => planning.value && form.isDirty);
    useLiveReload(
        () => 20,
        () => ['open', 'history'],
    );

    const end = (window: MaintenanceWindow, despiteFailures: boolean) =>
        visit(window.uuid, finish(window.uuid), {
            data: { despite_failures: despiteFailures },
        });

    return {
        form,
        planning,
        ending,
        pending,
        busy,
        canManage: computed(() => can('nodes.manage')),
        canEvacuate: computed(() => can('nodes.evacuate')),
        zone: computed(() => page.props.timezone ?? 'UTC'),
        /** Why the last action was refused. */
        refusal: computed(() => page.props.errors?.maintenance ?? null),
        pagination: usePagination(() => props.history),
        selectNode: (node: string) =>
            router.get(index(node ? { query: { node } } : undefined)),
        text: (item: { key: string; params?: Record<string, string> }) =>
            trans(item.key, item.params ?? {}),
        checkText: (check: MaintenanceWindow['checks'][number]) =>
            trans(check.text, Array.isArray(check.params) ? {} : check.params),
        plan: () => {
            if (form.processing || !can('nodes.manage')) {
                return;
            }

            form.submit(store(), {
                preserveScroll: true,
                onSuccess: () => {
                    planning.value = false;
                    form.reset();
                },
            });
        },
        /** Asks first when a check failed. */
        finishWindow: (window: OpenMaintenanceWindow) => {
            if (window.checks.some((check) => check.state === 'failed')) {
                ending.value = window;

                return;
            }

            end(window, false);
        },
        finishAnyway: () => {
            if (ending.value) {
                end(ending.value, true);
                ending.value = null;
            }
        },
        /** One that never began shows when it was planned for. */
        endOf: (window: MaintenanceWindow) =>
            (window.started_at && window.finished_at) || window.ends_at,
        cancel: (window: MaintenanceWindow) =>
            visit(window.uuid, destroy(window.uuid)),
    };
}

export const MAINTENANCE_STATUS = {
    scheduled: { label: 'Planned', tone: 'neutral' },
    active: { label: 'In progress', tone: 'progress' },
    finished: { label: 'Ended', tone: 'success' },
    cancelled: { label: 'Cancelled', tone: 'neutral' },
} as const;
