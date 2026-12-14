import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import { bulkTerminate, index } from '@/routes/admin/servers';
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

export function useIndex(props: Readonly<Props>) {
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

    // A chosen status lists only its servers; "Show deleted servers" applies to all statuses.
    const searchText = ref(props.search);

    const eligible = computed(() =>
        props.servers.data.filter((server) => server.can_terminate),
    );
    const selected = ref<string[]>([]);
    const targets = ref<ServerListItem[]>([]);
    const confirming = ref(false);
    const results = ref<TerminationResult[]>([]);
    const termination = useForm({ servers: [] as string[], confirmation: '' });
    const phrase = computed(() => trans('I CONFIRM'));
    const selectionState = computed(() =>
        selected.value.length === 0
            ? false
            : selected.value.length === eligible.value.length ||
              'indeterminate',
    );

    watch(
        [
            () => props.servers.current_page,
            () => props.search,
            () => props.status,
            () => props.showTerminated,
        ],
        () => {
            selected.value = [];
            confirming.value = false;
            results.value = [];
        },
    );
    watch(eligible, (servers) => {
        selected.value = selected.value.filter((uuid) =>
            servers.some((server) => server.uuid === uuid),
        );
    });

    const toggleServer = (uuid: string, checked: boolean | 'indeterminate') => {
        selected.value =
            checked === true
                ? [...new Set([...selected.value, uuid])]
                : selected.value.filter(
                      (selectedUuid) => selectedUuid !== uuid,
                  );
    };

    const confirmTermination = () => {
        targets.value = eligible.value.filter((server) =>
            selected.value.includes(server.uuid),
        );
        termination.clearErrors();
        termination.confirmation = '';
        termination.servers = targets.value.map((server) => server.uuid);
        confirming.value = true;
    };

    const queueTermination = () => {
        if (
            termination.processing ||
            termination.confirmation.trim() !== phrase.value
        ) {
            return;
        }

        termination.submit(bulkTerminate(), {
            preserveScroll: true,
            onSuccess: (page) => {
                results.value = (page.flash.bulkTermination ??
                    []) as TerminationResult[];
                confirming.value = false;
                selected.value = [];
            },
        });
    };

    const visit = (
        status: ServerStatus | null,
        terminated: boolean,
        search: string = props.search,
    ) => {
        const query: Record<string, string | number> = {};

        if (search.trim() !== '') {
            query.search = search.trim();
        }

        if (status) {
            query.status = status;
        } else if (terminated) {
            query.terminated = 1;
        }

        router.visit(index({ query }), { preserveScroll: true });
    };

    const statusFilter = computed({
        get: (): ServerStatus | '' => props.status ?? '',
        set: (value: ServerStatus | '') =>
            visit(value === '' ? null : value, props.showTerminated),
    });

    const toggleTerminated = (value: boolean | 'indeterminate') =>
        visit(null, value === true);

    const runSearch = () =>
        visit(props.status, props.showTerminated, searchText.value);
    return {
        powerOf,
        statusOptions,
        searchText,
        eligible,
        selected,
        targets,
        confirming,
        results,
        termination,
        phrase,
        selectionState,
        toggleServer,
        confirmTermination,
        queueTermination,
        statusFilter,
        toggleTerminated,
        runSearch,
    };
}
