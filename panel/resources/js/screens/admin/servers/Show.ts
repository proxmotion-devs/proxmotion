import { useShownOnce } from '@/lib/versionReload';
import { hasCardProblem, hasFirewallProblem } from '@/lib/driftProblems';
import { formatBytes, formatMib, formatTraffic } from '@/lib/format';
import { backingName } from '@/lib/storageDisks';
import { healthLabel, healthTone } from '@/lib/storageHealth';
import { show as showCluster } from '@/routes/admin/clusters';
import { finish as finishMove } from '@/routes/admin/servers/moves';
import { useServerAccess } from './Access';
import { appBusy } from './ServerApps';
import { useServerActivity, useServerTab } from './activity';
import { router, setLayoutProps, usePage } from '@inertiajs/vue3';
import { useTaskPolling } from '@/composables/useTaskPolling';
import { useResizeObserver } from '@vueuse/core';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onScopeDispose,
    ref,
    watch,
} from 'vue';
import { useServerPower } from '@/composables/useServerPower';
import { useDateTime } from '@/composables/useDateTime';
import { usePendingVisit } from '@/lib/pendingVisit';
import {
    index,
    show,
    verify,
    test as testServer,
} from '@/routes/admin/servers';
import { show as showPool } from '@/routes/admin/ip-pools';
import { NETWORK_MODELS } from '@/types/admin';
import type { OsIcon } from '@/lib/osIcons';
import type {
    AddressPoolOption,
    RefusedPool,
    AppEntitlement,
    AppInstallation,
    AppOption,
    DiskMoveOptions,
    MoveOptions,
    NetworkModel,
    Option,
    OsPlatform,
    ServerVerification,
    Drift,
    GuestScriptRun,
    InternalNote,
    ObservedServer,
    ServerLimits,
    ReinstallLimitState,
    ReinstallOptions,
    ResourceOptions,
    ServerFirewall,
    ServerBackups,
    ServerSnapshots,
    ServerSshKeys,
    ServerAddress,
    ServerUsage,
    RevealedAppOutputs,
    ServerStatus,
    StorageHealth,
    Task,
    UnavailableApp,
} from '@/types/admin';

export type Props = {
    server: {
        uuid: string;
        hostname: string;
        /** Its address when the hostname was generated: the title (docs/adr/0031). */
        vm_name: string | null;
        status: ServerStatus;
        can_retry: boolean;
        can_rebuild: boolean;
        node_lost?: boolean;
        guest_type?: 'qemu' | 'lxc';
        origin: 'provisioned' | 'adopted';
        vmid: number;
        network_model: NetworkModel;
        cpu_cores: number;
        memory_mib: number;
        disk_mib: number;
        port_speed_mbps: number | null;
        /** The lower speed over its traffic quota (docs/adr/0087). */
        throttled_mbps: number | null;
        traffic_bytes: number | null;
        has_password: boolean;
        password_unverified?: boolean;
        busy: boolean;
        /** New CPU or memory wait for a restart. */
        reboot_required: boolean;
        /** Drafts of apps may be tried on it (docs/adr/0018 §7). */
        is_test: boolean;
        suspension_reason: string | null;
        /** A suspension pauses it instead of shutting it down (docs/adr/0058). */
        suspends_paused?: boolean;
        /** Set when the panel suspended it itself (docs/adr/0039). */
        suspension_cause: 'traffic' | 'usage' | null;
        usage_exempt: boolean;
        billing_system: string | null;
        external_id: string | null;
        external_client_id: string | null;
        cluster: { uuid: string; name: string };
        node: string;
        storage: string | null;
        /** The physical disks its storage lives on (StorageDisks); null when unknown. */
        storage_disks: {
            backing: string;
            guessed: boolean;
            disks: {
                devpath: string;
                model: string | null;
                type: string | null;
                size_bytes: number | null;
                health: StorageHealth;
            }[];
        } | null;
        location: string;
        package: string | null;
        os_template: string | null;
        /** The icon of its OS template (docs/adr/0114). */
        os_icon?: OsIcon | null;
        platform: OsPlatform;
        addresses: ServerAddress[];
        /** Why anti-spoofing cannot work on its cluster (docs/adr/0033). */
        firewall_note?: string | null;
        provisioned_at: string | null;
        verification: ServerVerification | null;
        /** When the VM firewall was last compared with what anti-spoofing needs (docs/adr/0033). */
        firewall_checked_at: string | null;
        created_at: string | null;
    };
    tasks: Task[];
    /**
     * No longer sent as a prop: revealed outputs arrive as flash data, which
     * Inertia never writes into the browser's history. Read them from
     * `useServerDetails().revealedAppOutputs`.
     *
     * @deprecated
     */
    revealedAppOutputs?: RevealedAppOutputs | null;
    reinstallOptions: ReinstallOptions;
    /** docs/adr/0045 */
    reinstallLimit: ReinstallLimitState;
    resourceOptions: ResourceOptions;
    /** docs/adr/0037 */
    moveOptions: MoveOptions;
    diskMove: DiskMoveOptions;
    /** docs/adr/0035 */
    firewall: ServerFirewall;
    /** docs/adr/0049 */
    sshKeys: ServerSshKeys;
    /** docs/adr/0051 */
    snapshots: ServerSnapshots;
    /** docs/adr/0051 §4 */
    backups: ServerBackups;
    /** Pools addresses may be added from (docs/adr/0028). */
    addressPools: AddressPoolOption[];
    /** The location's other pools, with why not (docs/adr/0097). */
    refusedPools?: RefusedPool[];
    drifts: Drift[];
    /** docs/adr/0039 */
    usage: ServerUsage;
    /** Deferred: undefined until loaded, null when unknown or the VM is not where the panel recorded it. */
    power?: string | null;
    /** Deferred: whether the VM is where the panel recorded it; node: where Proxmox has it when elsewhere. */
    vm?: {
        state: 'present' | 'missing' | 'elsewhere' | 'moving';
        node: string | null;
    };
    /** Deferred: whether the guest agent answers; undefined until loaded, null when unknown or not asked (VM not running). */
    agent?: boolean | null;
    apps: AppInstallation[];
    appOptions: AppOption[];
    /** Active apps that do not fit the server, with the first reason. */
    unavailableApps: UnavailableApp[];
    entitlements: AppEntitlement[];
    entitlementOptions: Option[];
    /** The template's manual scripts and the latest custom script runs here (docs/adr/0043). */
    scripts: { uuid: string; name: string }[];
    scriptRuns: GuestScriptRun[];
    /** Staff notes (docs/adr/0091). */
    notes?: InternalNote[];
    /** docs/adr/0090 */
    limits?: ServerLimits;
    /** Deferred: undefined until loaded, null when the VM does not run (docs/adr/0089). */
    observed?: ObservedServer | null;
};

// Overview, apps, firewall, SSH keys and tasks on their own tabs. The tab survives the
// redirect back after an action (e.g. installing an app) for this server.
export type Tab =
    | 'overview'
    | 'usage'
    | 'apps'
    | 'firewall'
    | 'ssh-keys'
    | 'snapshots'
    | 'limits'
    | 'notes'
    | 'tasks';

export function useServerDetails(props: Readonly<Props>) {
    const uuid = computed(() => props.server.uuid);
    // A server named from its location's template is titled by its address (docs/adr/0031).
    const title = computed(() => props.server.vm_name ?? props.server.hostname);

    // Outputs revealed with *Show details* come once, as flash data, so they
    // never reach the browser's history; page refreshes and polls keep them
    // until another server is shown.
    const page = usePage();
    const revealedAppOutputs = ref<RevealedAppOutputs | null>(null);
    useShownOnce(() => revealedAppOutputs.value !== null);
    watch(
        () => page.flash?.revealedAppOutputs,
        (value) => {
            if (value) revealedAppOutputs.value = value as RevealedAppOutputs;
        },
        { immediate: true },
    );
    watch(uuid, () => {
        revealedAppOutputs.value = null;
    });
    onScopeDispose(() => {
        revealedAppOutputs.value = null;
    });

    watch(
        [uuid, title],
        () =>
            setLayoutProps({
                breadcrumbs: [
                    { title: 'Servers', href: index() },
                    { title: title.value, href: show(props.server.uuid) },
                ],
            }),
        { immediate: true },
    );

    const { formatDateTime } = useDateTime();

    // What the folded tools section holds, and whether something there needs a look.
    const hasReinstallLimit = computed(
        () =>
            props.server.billing_system !== null &&
            ['active', 'suspended'].includes(props.server.status),
    );
    const canMove = computed(() =>
        ['active', 'suspended'].includes(props.server.status),
    );
    const toolsContents = computed(() => [
        ...(active.value || props.server.verification ? ['Checks'] : []),
        ...(props.scripts.length || props.scriptRuns.length ? ['Scripts'] : []),
        ...(hasReinstallLimit.value ? ['Reinstall limit'] : []),
        ...(canMove.value ? ['Move'] : []),
    ]);
    const toolsAttention = computed(
        () =>
            (props.server.verification?.checks ?? []).some(
                (check) => check.status === 'failed',
            ) || props.scriptRuns.some((run) => run.status === 'running'),
    );

    const { busy, busyReason, runningTasks } = useServerActivity(props, () =>
        props.apps.some(appBusy),
    );

    // Include drift resolution and move progress when tasks finish.
    useTaskPolling(() => uuid.value, busy, [
        'server',
        'tasks',
        'power',
        'vm',
        'agent',
        'apps',
        'drifts',
        'moveOptions',
        'diskMove',
        'scriptRuns',
    ]);

    // Otherwise follow Proxmox and the server more slowly, so a VM stopped,
    // started, deleted or moved there, a task a billing system started and a drift
    // the sync recorded show up without a reload. The guest agent (one more request
    // to Proxmox) is asked only every fourth time, or once the power state changed,
    // and nothing is asked while the page is hidden.
    const WATCH_INTERVAL = 15000;
    const AGENT_EVERY = 4;
    let watchTimer: ReturnType<typeof setInterval> | null = null;
    let watchTicks = 0;
    let cancelIdle: (() => void) | undefined;
    /** The power state when the agent was last asked: a VM just started gets its agent checked at once. */
    let agentAskedAt: string | null | undefined = undefined;

    const watchTick = () => {
        if (cancelIdle || document.visibilityState === 'hidden') {
            return;
        }

        watchTicks++;
        const askAgent =
            watchTicks % AGENT_EVERY === 0 || props.power !== agentAskedAt;

        if (askAgent) {
            agentAskedAt = props.power;
        }

        let request: () => void;
        router.reload({
            onCancelToken: (token) => {
                request = token.cancel;
                cancelIdle = request;
            },
            onFinish: () => {
                if (cancelIdle === request) cancelIdle = undefined;
            },
            only: [
                'server',
                'tasks',
                'apps',
                'power',
                'vm',
                'drifts',
                ...(askAgent ? ['agent'] : []),
            ],
            async: true,
        });
    };

    const stopWatching = () => {
        cancelIdle?.();
        cancelIdle = undefined;
        if (watchTimer !== null) {
            clearInterval(watchTimer);
            watchTimer = null;
        }
    };

    watch(
        [uuid, () => !busy.value && props.server.status !== 'terminated'],
        ([id, value], [previous]) => {
            if (id !== previous) agentAskedAt = undefined;
            stopWatching();

            if (value) {
                watchTicks = 0;
                watchTimer = setInterval(watchTick, WATCH_INTERVAL);
            }
        },
        { immediate: true },
    );

    onBeforeUnmount(stopWatching);

    const poolUrl = (address: ServerAddress) => showPool.url(address.pool.uuid);
    const canEditRdns = (address: Pick<ServerAddress, 'rdns_available'>) =>
        props.server.status === 'active' &&
        (address.rdns_available ?? props.server.network_model !== 'nat');
    const modelLabel = computed(
        () =>
            NETWORK_MODELS.find(
                (model) => model.value === props.server.network_model,
            )?.label ?? props.server.network_model,
    );

    // The firewall can be changed while the server is active or suspended (docs/adr/0035).
    const hasFirewall = computed(() =>
        ['active', 'suspended'].includes(props.server.status),
    );
    // Usage history once the server has run (docs/adr/0050).
    const hasUsage = computed(
        () => !['pending', 'provisioning'].includes(props.server.status),
    );
    // SSH keys only while it is active: the guest agent writes them (docs/adr/0049).
    const hasSshKeys = computed(() => props.server.status === 'active');
    // Snapshots and backups while its VM exists (docs/adr/0051).
    // Also for a terminated server whose backups are kept for a while (docs/adr/0051 §6), to delete them.
    const hasSnapshots = computed(
        () =>
            ['active', 'suspended'].includes(props.server.status) ||
            (props.server.status === 'terminated' &&
                props.backups.items.length > 0),
    );

    const tab = useServerTab<Tab>(
        () => uuid.value,
        'overview',
        (value): value is Tab =>
            value === 'overview' ||
            value === 'apps' ||
            value === 'tasks' ||
            (value === 'limits' && props.limits !== undefined) ||
            (value === 'notes' && props.notes !== undefined) ||
            (value === 'usage' && hasUsage.value) ||
            (value === 'firewall' && hasFirewall.value) ||
            (value === 'ssh-keys' && hasSshKeys.value) ||
            (value === 'snapshots' && hasSnapshots.value),
        () => (revealedAppOutputs.value ? 'apps' : null),
    );
    const tabs = computed(() => [
        { value: 'overview' as Tab, label: 'Overview', count: null },
        ...(hasUsage.value
            ? [{ value: 'usage' as Tab, label: 'Usage', count: null }]
            : []),
        {
            value: 'apps' as Tab,
            label: 'Apps',
            count: props.apps.filter((app) => app.status !== 'removed').length,
        },
        ...(hasFirewall.value
            ? [
                  {
                      value: 'firewall' as Tab,
                      label: 'Firewall',
                      count: props.firewall.rules.length,
                  },
              ]
            : []),
        ...(hasSshKeys.value
            ? [
                  {
                      value: 'ssh-keys' as Tab,
                      label: 'SSH keys',
                      count: props.sshKeys.keys.length,
                  },
              ]
            : []),
        ...(hasSnapshots.value
            ? [
                  {
                      value: 'snapshots' as Tab,
                      label: 'Backups',
                      count:
                          props.snapshots.items.length +
                          props.backups.items.length,
                  },
              ]
            : []),
        ...(props.limits
            ? [
                  {
                      value: 'limits' as Tab,
                      label: 'Rights and limits',
                      count: null,
                  },
              ]
            : []),
        ...(props.notes
            ? [
                  {
                      value: 'notes' as Tab,
                      label: 'Notes',
                      count: props.notes.length,
                  },
              ]
            : []),
        { value: 'tasks' as Tab, label: 'Tasks', count: null },
    ]);

    // Arrow keys, Home and End move between tabs (WAI-ARIA tabs pattern).
    const moveTab = (event: KeyboardEvent) => {
        const keys = ['ArrowLeft', 'ArrowRight', 'Home', 'End'];

        if (!keys.includes(event.key)) {
            return;
        }

        event.preventDefault();
        // currentTarget is gone once the event has been handled.
        const list = event.currentTarget as HTMLElement;
        const values = tabs.value.map((item) => item.value);
        const current = values.indexOf(tab.value);
        const next =
            event.key === 'Home'
                ? 0
                : event.key === 'End'
                  ? values.length - 1
                  : (current +
                        (event.key === 'ArrowRight' ? 1 : -1) +
                        values.length) %
                    values.length;

        tab.value = values[next];
        void nextTick(() =>
            list
                .querySelector<HTMLElement>(`[data-test="tab-${values[next]}"]`)
                ?.focus(),
        );
    };

    // On phones the tabs scroll sideways: the edge with more tabs behind it
    // fades, and the chosen tab is scrolled into view.
    const tablist = ref<HTMLElement | null>(null);
    const tabOverflow = ref({ start: false, end: false });
    const measureTabs = () => {
        const list = tablist.value;

        if (!list) {
            return;
        }

        const scrolled = Math.abs(list.scrollLeft);
        const max = list.scrollWidth - list.clientWidth;
        tabOverflow.value = { start: scrolled > 1, end: scrolled < max - 1 };
    };
    useResizeObserver(tablist, measureTabs);
    const tabMask = computed(() => {
        const { start, end } = tabOverflow.value;

        if (!start && !end) {
            return undefined;
        }

        const mask = `linear-gradient(to right, ${start ? 'transparent' : '#000'}, #000 2.5rem, #000 calc(100% - 2.5rem), ${end ? 'transparent' : '#000'})`;

        return { maskImage: mask, WebkitMaskImage: mask };
    });
    watch([tab, () => tabs.value.length], () =>
        nextTick(() => {
            tablist.value
                ?.querySelector<HTMLElement>('[aria-selected="true"]')
                ?.scrollIntoView?.({ block: 'nearest', inline: 'nearest' });
            measureTabs();
        }),
    );

    // The keys change once this task succeeded (docs/adr/0049).
    const changingSshKeys = computed(() =>
        runningTasks.value.some((task) => task.type === 'change_ssh_keys'),
    );
    // The keys are not polled: reloaded once, when such a task has finished.
    watch([uuid, changingSshKeys], ([id, changing], [previous, before]) => {
        if (id === previous && before && !changing) {
            router.reload({ only: ['sshKeys'] });
        }
    });

    // Snapshots are listed once their task succeeded (docs/adr/0051).
    const SNAPSHOT_TASKS = [
        'create_snapshot',
        'rollback_snapshot',
        'delete_snapshot',
    ];
    const snapshotBusy = computed(() =>
        runningTasks.value.some((task) => SNAPSHOT_TASKS.includes(task.type)),
    );
    // Backups too (docs/adr/0051 §4); a restore also deletes the snapshots.
    const BACKUP_TASKS = ['create_backup', 'restore_backup', 'delete_backup'];
    const backupBusy = computed(() =>
        runningTasks.value.some((task) => BACKUP_TASKS.includes(task.type)),
    );
    watch(
        [uuid, snapshotBusy, backupBusy],
        ([id, snapshot, backup], [previous, before, backupBefore]) => {
            if (id !== previous) return;
            if ((before && !snapshot) || (backupBefore && !backup)) {
                router.reload({
                    only: ['snapshots', 'backups', 'server', 'apps'],
                });
            }
        },
    );

    const active = computed(() => props.server.status === 'active');
    // Where the VM is, as Proxmox says (only asked for active servers).
    const vmState = computed(() =>
        active.value ? (props.vm?.state ?? 'present') : 'present',
    );
    // Not on the node the panel recorded: most operations would fail there.
    const vmAway = computed(() => vmState.value !== 'present');
    const vmStopped = computed(
        () => active.value && !vmAway.value && props.power === 'stopped',
    );
    // Operations on the VM are refused while a task runs or the VM is not where the panel recorded it.
    const vmBlocked = computed(() => busy.value || vmAway.value);
    const applyingAddresses = computed(() =>
        runningTasks.value.some((task) =>
            ['change_addresses', 'change_primary_address'].includes(task.type),
        ),
    );
    const verifying = ref(false);
    let verification = 0;
    watch(
        uuid,
        () => {
            verification++;
            verifying.value = false;
        },
        { flush: 'sync' },
    );
    function checkAgain() {
        if (!active.value || vmBlocked.value || verifying.value) return;
        const request = ++verification;
        verifying.value = true;
        router.visit(verify(uuid.value), {
            preserveScroll: true,
            onFinish: () => {
                if (verification === request) verifying.value = false;
            },
        });
    }
    const finishableMove = computed(
        () => props.moveOptions.moves.find((move) => move.can_finish) ?? null,
    );
    // English keys, translated by StatusBadge.
    const vmBadge = computed(
        () =>
            ({
                present: '',
                missing: 'Not found in Proxmox',
                elsewhere: 'On another node',
                moving: 'Move not finished',
            })[vmState.value],
    );
    // Password reset, apps and scripts need the agent; a VM not running cannot have one.
    const agentDown = computed(
        () => vmAway.value || vmStopped.value || props.agent === false,
    );
    // Why some everyday tasks are unavailable, said next to them (English keys).
    const everydayBlocked = computed((): string | null => {
        if (busy.value) {
            return 'A task is running for this server. These are available again once it ends.';
        }

        if (vmState.value === 'missing') {
            return 'Proxmox has no VM for this server. Reinstall builds it again.';
        }

        if (vmAway.value) {
            return 'The VM is not on the node the panel recorded; the note above says what to do.';
        }

        if (props.reinstallOptions.osTemplates.length === 0) {
            return 'No OS template can be used for this server, so it cannot be reinstalled. Its package may limit the templates, none may be active, or the templates are on another node while its disk is on local storage.';
        }

        if (vmStopped.value) {
            return 'The server is not running. Start it to reset the root password.';
        }

        if (props.agent === false) {
            return 'The guest agent (qemu-guest-agent) in the server does not answer, so the root password cannot be reset. Reinstall still works.';
        }

        return null;
    });
    // A firewall drift says it was changed in Proxmox; an adopted VM not compared yet may never have had it (docs/adr/0033).
    const firewallDrift = computed(() => props.drifts.some(hasFirewallProblem));
    // Its network cards are not as the panel recorded them (docs/adr/0076).
    const cardDrift = computed(() => props.drifts.some(hasCardProblem));
    const offerAntiSpoofing = computed(
        () =>
            ['active', 'suspended'].includes(props.server.status) &&
            (firewallDrift.value ||
                (props.server.origin === 'adopted' &&
                    props.server.firewall_checked_at === null)),
    );
    const antiSpoofingOn = computed(
        () =>
            props.server.firewall_checked_at !== null &&
            !firewallDrift.value &&
            !cardDrift.value,
    );

    return {
        title,
        revealedAppOutputs,
        formatDateTime,
        hasReinstallLimit,
        canMove,
        toolsContents,
        toolsAttention,
        busy,
        busyReason,
        modelLabel,
        poolUrl,
        canEditRdns,
        hasFirewall,
        tab,
        tabs,
        moveTab,
        tablist,
        measureTabs,
        tabMask,
        runningTasks,
        applyingAddresses,
        changingSshKeys,
        snapshotBusy,
        backupBusy,
        active,
        vmState,
        vmAway,
        vmStopped,
        vmBlocked,
        verifying,
        checkAgain,
        finishableMove,
        vmBadge,
        agentDown,
        everydayBlocked,
        firewallDrift,
        cardDrift,
        offerAntiSpoofing,
        antiSpoofingOn,
    };
}

// Keep privileged actions out of the public screen state.
export function useServerActions(props: Readonly<Props>) {
    // The Suspend dialog opened from the power menu.
    const suspending = ref(false);
    // Start and Finish the move offered inside the notices that ask for them.
    const {
        pending: noticePending,
        busy: noticeBusy,
        visit: noticeVisit,
    } = usePendingVisit();
    const toggleTestServer = () =>
        !props.server.billing_system &&
        props.server.status !== 'terminated' &&
        router.visit(testServer(props.server.uuid), {
            data: { is_test: !props.server.is_test },
            preserveScroll: true,
        });

    watch(
        () => props.server.uuid,
        () => {
            suspending.value = false;
            noticePending.value = null;
        },
        { flush: 'sync' },
    );
    return {
        suspending,
        noticePending,
        noticeBusy,
        finishPendingMove: (id: string) => {
            if (
                !props.server.busy &&
                props.moveOptions.moves.some(
                    (move) => move.uuid === id && move.can_finish,
                )
            )
                noticeVisit('finish', finishMove([props.server.uuid, id]));
        },
        clusterUrl: computed(() => showCluster.url(props.server.cluster.uuid)),
        formatBytes,
        formatMib,
        formatTraffic,
        backingName,
        healthLabel,
        healthTone,
        toggleTestServer,
    };
}

// Compatibility for existing themes importing the screen directly.
export function useShow(props: Readonly<Props>) {
    const details = useServerDetails(props);
    const controller = useServerPower(() => ({
        server: props.server,
        power: props.power,
        vm: props.vm?.state,
        busy: details.busy.value,
    }));
    const confirmingReboot = computed({
        get: () => controller.pending.value?.value === 'reboot',
        set: (open: boolean) =>
            open ? controller.choose('reboot') : controller.cancel(),
    });
    return {
        ...details,
        confirmingReboot,
        restartForChanges: () =>
            props.power === 'running'
                ? controller.choose('reboot')
                : controller.choose('start'),
        ...useServerActions(props),
        ...useServerAccess(props, details.tab),
        get modelLabel() {
            return details.modelLabel.value;
        },
    };
}
