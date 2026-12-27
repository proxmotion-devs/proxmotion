import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, reactive, readonly, ref, toRef, watch } from 'vue';
import { actionErrors } from '@/lib/actionErrors';
import { useTypedConfirmation } from '@/composables/useTypedConfirmation';
import { useDataTable } from '@/composables/useDataTable';
import { usePermissions } from '@/composables/usePanelContext';
import { usePagination } from '@/composables/usePagination';
import type { ThemeFilters } from '@/types/theme';
import { create as planBulkOperation } from '@/routes/admin/bulk-operations';
import { bulkTerminate, index, show } from '@/routes/admin/servers';
import type { Paginated, ServerListItem, ServerStatus } from '@/types/admin';

export type Props = {
    servers: Paginated<ServerListItem>;
    showTerminated: boolean;
    /** Only servers with this status, e.g. the suspended ones. */
    status: ServerStatus | null;
    /** Text the list is searched for (hostname, IP address, billing ID, VMID). */
    search: string;
    /** Deferred: what Proxmox reports per server uuid; null when its cluster did not answer. */
    power?: Record<string, string | null>;
};

export type TerminationResult = {
    uuid: string;
    hostname: string | null;
    task: string | null;
    reason: string | null;
};

export type ServerFilters = Pick<Props, 'search' | 'status' | 'showTerminated'>;
export function useServerList(props: Readonly<Props>) {
    // Deleted servers have no VM to ask about; undefined shows nothing while loading.
    const powerOf = (server: ServerListItem) =>
        server.status === 'terminated' || props.power === undefined
            ? undefined
            : (props.power[server.uuid] ?? null);

    const statusOptions = computed(() =>
        (
            [
                { value: '', label: 'All statuses' },
                { value: 'active', label: 'Active' },
                { value: 'suspended', label: 'Suspended' },
                { value: 'error', label: 'Error' },
                { value: 'pending', label: 'Pending' },
                { value: 'provisioning', label: 'Provisioning' },
                { value: 'reinstalling', label: 'Reinstalling' },
                { value: 'terminating', label: 'Deleting' },
                { value: 'terminated', label: 'Deleted' },
            ] satisfies { value: ServerStatus | ''; label: string }[]
        ).map((option) => ({ ...option, label: trans(option.label) })),
    );

    const applied = computed(() =>
        Object.freeze({
            search: props.search,
            status: props.status,
            showTerminated: props.status === null && props.showTerminated,
        }),
    );
    const draft = reactive({ ...applied.value });
    const pending = ref(false);
    // History navigation changes these primitives. Deferred power updates do not.
    watch(
        [
            () => props.search,
            () => props.status,
            () => props.showTerminated,
            () => props.servers.current_page,
        ],
        () => {
            Object.assign(draft, applied.value);
        },
    );

    let latest = 0;
    function visit({ search, status, showTerminated }: ServerFilters) {
        const query: Record<string, string | number> = {};
        if (search.trim()) query.search = search.trim();
        if (status) query.status = status;
        else if (showTerminated) query.terminated = 1;
        const request = ++latest;
        pending.value = true;
        router.visit(index({ query }), {
            preserveScroll: true,
            onFinish: () => {
                if (request === latest) pending.value = false;
            },
        });
    }
    const filters: ThemeFilters<ServerFilters> = {
        draft,
        applied,
        pending: readonly(pending),
        apply: () => visit(draft),
        reset: () => {
            Object.assign(draft, {
                search: '',
                status: null,
                showTerminated: false,
            });
            visit(draft);
        },
    };
    // Immediate controls use the confirmed search until the search form is submitted.
    const statusFilter = computed({
        get: (): ServerStatus | '' => props.status ?? '',
        set: (status: ServerStatus | '') =>
            visit({ ...applied.value, status: status || null }),
    });
    const toggleTerminated = (value: boolean | 'indeterminate') =>
        visit({ ...applied.value, showTerminated: value === true });
    const scope = () =>
        JSON.stringify([props.servers.current_page, applied.value]);
    const table = useDataTable({
        rows: () => props.servers.data,
        keyOf: (server) => server.uuid,
        selectable: (server) => server.can_terminate,
        scope,
    });
    return {
        table,
        powerOf,
        statusOptions,
        filters,
        statusFilter,
        toggleTerminated,
        pagination: usePagination(() => props.servers),
    };
}

export type ServerList = ReturnType<typeof useServerList>;

const warning =
    'This permanently deletes the selected VMs and their disks. Backups follow the panel retention setting.';

export function useBulkTermination(list: ServerList) {
    const { table, filters, pagination } = list;
    const { selected, toggleAll } = table.selection;
    const form = useForm({ servers: [] as string[], confirmation: '' });
    const phrase = computed(() => trans('I CONFIRM'));
    const processing = computed(() => form.processing);
    const error = ref<string | null>(null);
    const results = ref<(TerminationResult & { taskHref: string | null })[]>(
        [],
    );
    const targets = computed(() =>
        table.rows.value.filter((server) =>
            selected.value.includes(server.uuid),
        ),
    );
    let generation = 0;

    const confirmation = useTypedConfirmation(
        () => ({
            action: 'bulk-terminate' as const,
            warning,
            phrase: phrase.value,
            targets: targets.value
                .map((server) => ({
                    id: server.uuid,
                    name: server.hostname ?? server.uuid,
                }))
                .sort((a, b) => a.id.localeCompare(b.id)),
        }),
        toRef(form, 'confirmation'),
        () => form.processing,
        'phrase',
        (choice) => {
            const request = ++generation;
            form.servers = choice.targets.map((target) => target.id);
            const feedback = actionErrors((message) => {
                if (request === generation) error.value = message;
            });
            form.submit(bulkTerminate(), {
                preserveScroll: true,
                ...feedback,
                onStart() {
                    if (request !== generation) return;
                    error.value = null;
                    results.value = [];
                },
                onSuccess(page) {
                    if (request !== generation) return;
                    feedback.onFlash(page.flash ?? {});
                    if (error.value) return;
                    const outcomes = page.flash?.bulkTermination as
                        | TerminationResult[]
                        | undefined;
                    if (!outcomes?.length) {
                        error.value = trans('Something went wrong.');
                        return;
                    }
                    results.value = outcomes.map((result) => ({
                        ...result,
                        taskHref: result.task
                            ? show(result.uuid, { query: { tab: 'tasks' } }).url
                            : null,
                    }));
                    confirmation.cancel();
                    toggleAll(false);
                },
            });
        },
    );
    watch(
        [pagination.current, filters.applied],
        () => {
            generation++;
            confirmation.cancel();
            results.value = [];
            error.value = null;
        },
        { flush: 'sync' },
    );
    function choose() {
        if (form.processing || confirmation.pending.value) return;
        form.clearErrors();
        error.value = null;
        confirmation.choose();
    }
    return {
        ...confirmation,
        choose,
        targets,
        phrase,
        warning,
        processing,
        results: readonly(results),
        error: readonly(error),
    };
}
export type BulkTermination = ReturnType<typeof useBulkTermination>;

export type BulkActionLink = {
    key: string;
    /** An English key. */
    label: string;
    href: { url: string; method: 'get' };
};

/** What can be done with the selected servers besides deleting them: each opens its plan first (docs/adr/0093). */
export function useBulkActions(list: ServerList) {
    const { can } = usePermissions();
    const { selected } = list.table.selection;
    const link = (
        key: string,
        label: string,
        permission: string,
        query: Record<string, string>,
    ) =>
        can(permission)
            ? [
                  {
                      key,
                      label,
                      href: planBulkOperation({
                          query: {
                              ...query,
                              servers: selected.value.join(','),
                          },
                      }),
                  },
              ]
            : [];
    const actions = computed<BulkActionLink[]>(() =>
        selected.value.length === 0
            ? []
            : [
                  ...link('start', 'Start', 'servers.power.start', {
                      kind: 'power',
                      action: 'start',
                  }),
                  ...link('shutdown', 'Shut down', 'servers.power.shutdown', {
                      kind: 'power',
                      action: 'shutdown',
                  }),
                  ...link('reboot', 'Restart', 'servers.power.reboot', {
                      kind: 'power',
                      action: 'reboot',
                  }),
                  ...link('move', 'Move', 'servers.move', { kind: 'move' }),
                  ...link('move_disk', 'Move disks', 'servers.disk_move', {
                      kind: 'move_disk',
                  }),
              ],
    );
    return { actions };
}

/** Reuse the page's filter draft and current-page selection without starting a second list. */
export function useServerListToolbar(list: ServerList) {
    const { filters, statusFilter, statusOptions, toggleTerminated, table } =
        list;
    const { selected, state, canSelectAll, toggleAll } = table.selection;
    return {
        filters,
        statusFilter,
        statusOptions,
        toggleTerminated,
        rows: table.rows,
        selected,
        state,
        canSelectAll,
        toggleAll,
    };
}
