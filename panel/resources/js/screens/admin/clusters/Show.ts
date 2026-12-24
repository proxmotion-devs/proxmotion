import { fields } from '../infrastructure';
import { router, setLayoutProps, useForm, usePoll } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { useClusterSync } from '@/composables/useClusterSync';
import { useDateTime } from '@/composables/useDateTime';
import { useLiveReload } from '@/composables/useLiveReload';
import type {
    DashboardRange,
    DashboardThresholds,
    HistoryPoint,
    LiveOverview,
} from '@/types/dashboard';
import { optionalNumber } from '@/lib/forms';
import { usePendingVisit } from '@/lib/pendingVisit';
import type { OptionalNumber } from '@/lib/forms';
import { clusterCapacity, toPercent, toRatio } from '@/lib/overcommit';
import { SPACE_USED, storageView, usageProblems } from '@/lib/storageHealth';
import {
    index,
    permissions,
    show,
    overcommit as updateOvercommit,
} from '@/routes/admin/clusters';
import { update as updateNode } from '@/routes/admin/nodes';
import { store as storeTemplateCopy } from '@/routes/admin/proxmox-templates/copies';
import { update as updateStorage } from '@/routes/admin/storages';
import type {
    Cluster,
    ClusterHaSnapshot,
    ClusterTemplate,
    LocationOption,
    Node,
    NodeStatus,
    PermissionCheck,
    StatusTone,
    Storage,
    TemplateCopy,
} from '@/types/admin';

export type Props = {
    /** Staff notes (docs/adr/0091). */
    notes?: import('@/types/admin').InternalNote[];
    cluster: Cluster;
    ha: ClusterHaSnapshot | null;
    haSyncError: string | null;
    diskTemperature: { warning: number; critical: number };
    /** Panel settings → Storage health: where usage turns amber and red. */
    storageThresholds: { warning: number; critical: number };
    locations: LocationOption[];
    nodes: Node[];
    templates: ClusterTemplate[];
    templateCopies: TemplateCopy[];
    permissionCheck: PermissionCheck | null;
    /** The check of the incoming move token (docs/adr/0037 §5). */
    incomingPermissionCheck: PermissionCheck | null;
    /** The nodes' live figures and their history (docs/adr/0059 §6). */
    range: DashboardRange;
    refreshSeconds: number;
    live: LiveOverview;
    history: HistoryPoint[];
    thresholds: DashboardThresholds;
};

export function useShow(props: Readonly<Props>) {
    const LIVE_PROPS = ['alerts', 'live', 'history'];
    const { reloading, reload } = useLiveReload(
        () => props.refreshSeconds,
        () => LIVE_PROPS,
    );
    const showRange = (range: DashboardRange) =>
        router.visit(
            show(props.cluster.uuid, {
                query: range !== 'hour' ? { range } : {},
            }),
            {
                only: ['range', ...LIVE_PROPS],
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );

    // Asks Proxmox, which can take a while.
    const { pending, busy, visit } = usePendingVisit();
    const checkPermissions = () =>
        visit('permissions', permissions(props.cluster.uuid));

    setLayoutProps({
        breadcrumbs: [
            { title: 'Clusters', href: index() },
            { title: props.cluster.name, href: show(props.cluster.uuid) },
        ],
    });

    const { formatDateTime } = useDateTime();
    const editOpen = ref(false);

    // Copying a VM template to another node (local storage only: shared storage needs no copy).
    const copyOpen = ref(false);
    const copying = ref<ClusterTemplate | null>(null);
    const copyForm = useForm({ node: '', storage: '' });
    // Refusals of the copy itself come back as "copy".
    const copyErrors = computed(
        () => copyForm.errors as Record<string, string>,
    );
    const copyNodeOptions = computed(() =>
        props.nodes
            .filter((node) => node.uuid !== copying.value?.node_uuid)
            .map((node) => ({
                value: node.uuid,
                label: node.name,
                disabled: node.status !== 'online',
            })),
    );
    const copyStorageOptions = computed(() =>
        (
            props.nodes.find((node) => node.uuid === copyForm.node)?.storages ??
            []
        )
            // Local storages Proxmox can copy the template's disks to (Storage::copiesTo()).
            .filter((storage) =>
                (copying.value?.copy_storages ?? []).includes(
                    `${copyForm.node}/${storage.name}`,
                ),
            )
            .map((storage) => ({ value: storage.name, label: storage.name })),
    );
    watch(
        () => copyForm.node,
        () => {
            const options = copyStorageOptions.value;
            copyForm.storage = options.length === 1 ? options[0].value : '';
        },
    );
    const openCopy = (template: ClusterTemplate) => {
        copying.value = template;
        copyForm.reset();
        copyForm.clearErrors();
        copyOpen.value = true;
    };
    const canCopy = computed(
        () =>
            copyOpen.value &&
            !!copying.value &&
            !copyForm.processing &&
            copyNodeOptions.value.some(
                (o) => o.value === copyForm.node && !o.disabled,
            ) &&
            copyStorageOptions.value.some((o) => o.value === copyForm.storage),
    );
    const submitCopy = () => {
        if (!canCopy.value || !copying.value) {
            return;
        }

        copyForm.submit(storeTemplateCopy(copying.value.id), {
            preserveScroll: true,
            onSuccess: () => (copyOpen.value = false),
        });
    };
    const copyStatusTone: Record<TemplateCopy['status'], StatusTone> = {
        queued: 'neutral',
        running: 'progress',
        succeeded: 'success',
        failed: 'danger',
    };
    const copyStageLabels: Record<string, string> = {
        clone: 'Cloning on the source node',
        migrate: 'Moving to the target node',
        convert: 'Making it a template',
        record: 'Recording',
    };
    const copyStatusLabel = (copy: TemplateCopy): string => {
        if (copy.status === 'running' && copy.stage) {
            return copyStageLabels[copy.stage] ?? 'Running';
        }

        return {
            queued: 'Queued',
            running: 'Running',
            succeeded: 'Copied',
            failed: 'Failed',
        }[copy.status];
    };
    const copiesBusy = computed(() =>
        props.templateCopies.some((copy) =>
            ['queued', 'running'].includes(copy.status),
        ),
    );
    const { start: startCopyPoll, stop: stopCopyPoll } = usePoll(
        5000,
        { only: ['templateCopies', 'templates'] },
        { autoStart: false },
    );
    watch(copiesBusy, (value) => (value ? startCopyPoll() : stopCopyPoll()), {
        immediate: true,
    });

    const statusTone: Record<NodeStatus, 'success' | 'danger' | 'neutral'> = {
        online: 'success',
        offline: 'danger',
        unknown: 'neutral',
    };
    const statusLabel: Record<NodeStatus, string> = {
        online: 'Online',
        offline: 'Offline',
        unknown: 'Not reported',
    };

    const clusterSync = useClusterSync();
    const syncing = computed(
        () => clusterSync.syncing.value === props.cluster.uuid,
    );
    const startSync = () => clusterSync.startSync(props.cluster.uuid);

    // How full a storage is shows with its usage, not its health, also for storages
    // the panel does not use (usageProblems).
    const spaceProblems = (storage: Storage) =>
        usageProblems(storage, props.storageThresholds);
    const spaceTone = (storage: Storage) => {
        const space =
            spaceProblems(storage).find(
                (problem) => problem.message === SPACE_USED,
            ) ?? null;

        return space === null
            ? null
            : space.severity === 'critical'
              ? 'text-status-danger-text'
              : 'text-status-warning-text';
    };

    // What needs an administrator, as the tables show it: failing ZFS pools, Ceph and
    // disks, and storages the panel uses that are unavailable or filling up (docs/adr/0047).
    // Shared storages appear under every node and count once; nodes not online not at all.
    const storageSummary = computed(() => {
        const problems = new Set<string>();
        const full = new Set<string>();
        const unavailable = new Set<string>();

        for (const node of props.nodes.filter(
            (node) => node.status === 'online',
        )) {
            for (const storage of node.storages) {
                const view = storageView(storage);
                const name = storage.is_shared
                    ? storage.name
                    : `${storage.name} (${node.name})`;

                if (view.problems.length > 0) {
                    problems.add(name);
                }

                if (view.capacity.length > 0) {
                    full.add(name);
                }

                if (
                    view.unavailable &&
                    (storage.use_for_servers || storage.use_for_backups)
                ) {
                    unavailable.add(name);
                }
            }

            for (const disk of node.disks) {
                if (disk.health === 'warning' || disk.health === 'critical') {
                    problems.add(`${disk.devpath} (${node.name})`);
                }
            }
        }

        if (
            props.cluster.ceph_health === 'HEALTH_WARN' ||
            props.cluster.ceph_health === 'HEALTH_ERR'
        ) {
            problems.add('Ceph');
        }
        return {
            problems: [...problems],
            full: [...full],
            unavailable: [...unavailable],
        };
    });

    // A refused change says why: the checkbox has no field to show an error under.
    const showRefusal = (errors: Record<string, string>) => {
        const message = Object.values(errors)[0];

        if (message) {
            toast.error(message);
        }
    };

    const toggleStorage = (
        storage: Storage,
        value: boolean | 'indeterminate',
    ) => {
        if (
            !storage.supports_vm_disks ||
            (!storage.is_available && value === true)
        )
            return;
        router.visit(updateStorage(storage.id), {
            data: { use_for_servers: value === true },
            preserveScroll: true,
            onError: showRefusal,
        });
    };
    // Backups go to the ticked storage with the most free room the server's node reaches (docs/adr/0051 §4).
    const toggleBackups = (
        storage: Storage,
        value: boolean | 'indeterminate',
    ) => {
        if (
            !storage.supports_backups ||
            (!storage.is_available && value === true)
        )
            return;
        router.visit(updateStorage(storage.id), {
            data: { use_for_backups: value === true },
            preserveScroll: true,
            onError: showRefusal,
        });
    };

    // Node placement settings
    const nodeDialogOpen = ref(false);
    const editingNode = ref<Node | null>(null);
    // Over-commit is edited in per cent (100 = what the hardware has) and stored as a ratio.
    const nodeForm = useForm({
        is_maintenance: false,
        lxc_provisioning_enabled: false,
        cpu_overcommit: 400,
        memory_overcommit: 100,
        disk_overcommit: 100,
        max_servers: '' as OptionalNumber,
        api_host: '',
    });

    const editNode = (node: Node) => {
        editingNode.value = node;
        nodeForm.clearErrors();
        nodeForm.defaults({
            is_maintenance: node.is_maintenance,
            lxc_provisioning_enabled: node.lxc_provisioning_enabled,
            cpu_overcommit: toPercent(node.cpu_overcommit),
            memory_overcommit: toPercent(node.memory_overcommit),
            disk_overcommit: toPercent(node.disk_overcommit),
            max_servers: node.max_servers ?? '',
            api_host: node.api_host ?? '',
        });
        nodeForm.reset();
        nodeDialogOpen.value = true;
    };

    const submitNode = () => {
        if (
            !editingNode.value ||
            nodeForm.processing ||
            !nodeDialogOpen.value
        ) {
            return;
        }

        nodeForm
            .transform((data) => ({
                ...data,
                cpu_overcommit: toRatio(data.cpu_overcommit),
                memory_overcommit: toRatio(data.memory_overcommit),
                disk_overcommit: toRatio(data.disk_overcommit),
                max_servers: optionalNumber(data.max_servers),
                api_host: data.api_host.trim() || null,
            }))
            .submit(updateNode(editingNode.value.uuid), {
                preserveScroll: true,
                onSuccess: () => (nodeDialogOpen.value = false),
            });
    };

    // The cluster's over-commit: what new nodes start with, optionally set on every node now.
    const overcommitOpen = ref(false);
    const overcommitForm = useForm({
        cpu_overcommit: 400,
        memory_overcommit: 100,
        disk_overcommit: 100,
        apply_to_nodes: true,
    });

    const editOvercommit = () => {
        overcommitForm.clearErrors();
        overcommitForm.defaults({
            cpu_overcommit: toPercent(props.cluster.cpu_overcommit),
            memory_overcommit: toPercent(props.cluster.memory_overcommit),
            disk_overcommit: toPercent(props.cluster.disk_overcommit),
            apply_to_nodes: true,
        });
        overcommitForm.reset();
        overcommitOpen.value = true;
    };

    const submitOvercommit = () =>
        overcommitOpen.value &&
        !overcommitForm.processing &&
        overcommitForm
            .transform((data) => ({
                ...data,
                cpu_overcommit: toRatio(data.cpu_overcommit),
                memory_overcommit: toRatio(data.memory_overcommit),
                disk_overcommit: toRatio(data.disk_overcommit),
            }))
            .submit(updateOvercommit(props.cluster.uuid), {
                preserveScroll: true,
                onSuccess: () => (overcommitOpen.value = false),
            });

    const clusterOvercommitCapacity = computed(() =>
        clusterCapacity(props.nodes),
    );

    // Ceph's own health words in plain ones (English keys); the raw value stays in the title.
    const cephLabel = (health: string) =>
        ({
            HEALTH_OK: 'Healthy',
            HEALTH_WARN: 'Warning',
            HEALTH_ERR: 'Error',
        })[health] ?? health;
    return {
        reloading,
        reload,
        showRange,
        pending,
        busy,
        checkPermissions,
        formatDateTime,
        editOpen,
        copyOpen,
        copying,
        copyForm: fields(copyForm, ['node', 'storage']),
        copyErrors,
        copyNodeOptions,
        copyStorageOptions,
        openCopy,
        canCopy,
        submitCopy,
        copyStatusTone,
        copyStatusLabel,
        statusTone,
        statusLabel,
        syncing,
        startSync,
        spaceProblems,
        spaceTone,
        storageSummary,
        toggleStorage,
        toggleBackups,
        nodeDialogOpen,
        editingNode,
        nodeForm: fields(nodeForm, [
            'is_maintenance',
            'lxc_provisioning_enabled',
            'cpu_overcommit',
            'memory_overcommit',
            'disk_overcommit',
            'max_servers',
            'api_host',
        ]),
        editNode,
        submitNode,
        overcommitOpen,
        overcommitForm: fields(overcommitForm, [
            'cpu_overcommit',
            'memory_overcommit',
            'disk_overcommit',
            'apply_to_nodes',
        ]),
        editOvercommit,
        submitOvercommit,
        clusterOvercommitCapacity,
        cephLabel,
    };
}
