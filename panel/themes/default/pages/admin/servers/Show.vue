<script setup lang="ts">
import {
    Head,
    Link,
    router,
    setLayoutProps,
    useHttp,
    usePage,
    usePoll,
} from '@inertiajs/vue3';
import {
    Eye,
    LoaderCircle,
    Monitor,
    Play,
    RotateCcw,
    RotateCw,
    Trash2,
} from '@lucide/vue';
import { useResizeObserver } from '@vueuse/core';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import ConfirmDialog from '@/components/admin/ConfirmDialog.vue';
import CopyButton from '@/components/admin/CopyButton.vue';
import TypedConfirmDialog from '@/components/admin/TypedConfirmDialog.vue';
import Notice from '@/components/admin/Notice.vue';
import DriftList from '@/components/admin/DriftList.vue';
import ServerStatusBadge from '@/components/admin/ServerStatusBadge.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import AppEntitlementList from '@/components/servers/AppEntitlementList.vue';
import AddressesDialog from '@/components/servers/AddressesDialog.vue';
import AppList from '@/components/servers/AppList.vue';
import PowerControls from '@/components/servers/PowerControls.vue';
import PowerStateBadge from '@/components/servers/PowerStateBadge.vue';
import HostnameDialog from '@/components/servers/HostnameDialog.vue';
import DiskMoveDialog from '@/components/servers/DiskMoveDialog.vue';
import MoveDialog from '@/components/servers/MoveDialog.vue';
import MoveHistory from '@/components/servers/MoveHistory.vue';
import RdnsDialog from '@/components/servers/RdnsDialog.vue';
import FailedTaskNotice from '@/components/servers/FailedTaskNotice.vue';
import AntiSpoofingButton from '@/components/servers/AntiSpoofingButton.vue';
import FirewallSection from '@/components/servers/FirewallSection.vue';
import BackupsSection from '@/components/servers/BackupsSection.vue';
import SnapshotsSection from '@/components/servers/SnapshotsSection.vue';
import SshKeysSection from '@/components/servers/SshKeysSection.vue';
import ReapplyAddressesButton from '@/components/servers/ReapplyAddressesButton.vue';
import ReinstallDialog from '@/components/servers/ReinstallDialog.vue';
import ReinstallLimitSection from '@/components/servers/ReinstallLimitSection.vue';
import RemoveAddressButton from '@/components/servers/RemoveAddressButton.vue';
import ResourcesDialog from '@/components/servers/ResourcesDialog.vue';
import ResetPasswordButton from '@/components/servers/ResetPasswordButton.vue';
import ServerChecks from '@/components/servers/ServerChecks.vue';
import ServerIdentity from '@/components/servers/ServerIdentity.vue';
import ServerScripts from '@/components/servers/ServerScripts.vue';
import ServerToolsSection from '@/components/servers/ServerToolsSection.vue';
import ServerStatsCards from '@/components/servers/ServerStatsCards.vue';
import SuspendDialog from '@/components/servers/SuspendDialog.vue';
import TaskAnnouncer from '@/components/servers/TaskAnnouncer.vue';
import TaskList from '@/components/servers/TaskList.vue';
import UnsuspendDialog from '@/components/servers/UnsuspendDialog.vue';
import UsageHistorySection from '@/components/servers/UsageHistorySection.vue';
import UsageSection from '@/components/servers/UsageSection.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useDateTime } from '@/composables/useDateTime';
import { formatBytes, formatMib, formatTraffic } from '@/lib/format';
import { backingName } from '@/lib/storageDisks';
import { healthLabel, healthTone } from '@/lib/storageHealth';
import { usePendingVisit } from '@/lib/pendingVisit';
import { show as showCluster } from '@/routes/admin/clusters';
import { show as showPool } from '@/routes/admin/ip-pools';
import {
    addresses as changeAddresses,
    appEntitlements as grantEntitlement,
    apps as installApp,
    console as openConsole,
    destroy,
    enableAntiSpoofing,
    hostname as changeHostname,
    index,
    diskMove as moveDisk,
    move as moveServer,
    password,
    power as powerRoute,
    rdns,
    reapplyAddresses,
    rebuild,
    reinstall,
    reinstallLimit as updateReinstallLimit,
    resetPassword,
    resources,
    retry,
    show,
    suspend,
    test as testServer,
    trialReset,
    unsuspend,
    usageExempt,
    verify,
} from '@/routes/admin/servers';
import { finish as finishMove } from '@/routes/admin/servers/moves';
import { reset as resetReinstalls } from '@/routes/admin/servers/reinstall-limit';
import { NETWORK_MODELS } from '@/types/admin';
import type {
    AddressPoolOption,
    AppEntitlement,
    AppInstallation,
    AppOption,
    DiskMoveOptions,
    MoveOptions,
    NetworkModel,
    Option,
    OsPlatform,
    PowerAction,
    ServerVerification,
    Drift,
    GuestScriptRun,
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

const props = withDefaults(
    defineProps<{
        server: {
            uuid: string;
            hostname: string;
            /** Its address when the hostname was generated: the title (docs/adr/0031). */
            vm_name: string | null;
            status: ServerStatus;
            can_retry: boolean;
            can_rebuild: boolean;
            guest_type?: 'qemu' | 'lxc';
            origin: 'provisioned' | 'adopted';
            vmid: number;
            network_model: NetworkModel;
            cpu_cores: number;
            memory_mib: number;
            disk_mib: number;
            port_speed_mbps: number | null;
            traffic_bytes: number | null;
            has_password: boolean;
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
            platform: OsPlatform;
            addresses: ServerAddress[];
            provisioned_at: string | null;
            verification: ServerVerification | null;
            /** When the VM firewall was last compared with what anti-spoofing needs (docs/adr/0033). */
            firewall_checked_at: string | null;
            created_at: string | null;
        };
        tasks: Task[];
        revealedAppOutputs: RevealedAppOutputs | null;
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
    }>(),
    // Vue turns a missing Boolean prop into false, which showed the agent as
    // unreachable while the deferred prop was still loading.
    { agent: undefined },
);

// A server named from its location's template is titled by its address (docs/adr/0031).
const title = computed(() => props.server.vm_name ?? props.server.hostname);

setLayoutProps({
    breadcrumbs: [
        { title: 'Servers', href: index() },
        { title: title.value, href: show(props.server.uuid) },
    ],
});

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

// Refresh while a task runs, so progress and the power state show up live.
const { start, stop } = usePoll(
    3000,
    // drifts too: a finished task can close one (Enable anti-spoofing, docs/adr/0033).
    // moveOptions: the move's progress and history (docs/adr/0037).
    {
        only: [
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
        ],
    },
    { autoStart: false },
);

const busy = computed(
    () =>
        props.server.busy ||
        props.tasks.some(
            (task) => task.status === 'queued' || task.status === 'running',
        ) ||
        props.apps.some(
            (app) =>
                ['queued', 'installing', 'uninstalling', 'upgrading'].includes(
                    app.status,
                ) ||
                app.runs.some(
                    (run) =>
                        run.status === 'queued' || run.status === 'running',
                ),
        ),
);

watch(busy, (value) => (value ? start() : stop()), { immediate: true });

// Otherwise follow Proxmox and the server more slowly, so a VM stopped,
// started, deleted or moved there, a task a billing system started and a drift
// the sync recorded show up without a reload. The guest agent (one more request
// to Proxmox) is asked only every fourth time, or once the power state changed,
// and nothing is asked while the page is hidden.
const WATCH_INTERVAL = 15000;
const AGENT_EVERY = 4;
let watchTimer: ReturnType<typeof setInterval> | null = null;
let watchTicks = 0;
/** The power state when the agent was last asked: a VM just started gets its agent checked at once. */
let agentAskedAt: string | null | undefined = undefined;

const watchTick = () => {
    if (document.visibilityState === 'hidden') {
        return;
    }

    watchTicks++;
    const askAgent =
        watchTicks % AGENT_EVERY === 0 || props.power !== agentAskedAt;

    if (askAgent) {
        agentAskedAt = props.power;
    }

    router.reload({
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
    if (watchTimer !== null) {
        clearInterval(watchTimer);
        watchTimer = null;
    }
};

watch(
    () => !busy.value && props.server.status !== 'terminated',
    (value) => {
        stopWatching();

        if (value) {
            watchTicks = 0;
            watchTimer = setInterval(watchTick, WATCH_INTERVAL);
        }
    },
    { immediate: true },
);

onBeforeUnmount(stopWatching);

const powerAction = (action: PowerAction) =>
    powerRoute({ server: props.server.uuid, action });

const post = (action: ReturnType<typeof suspend>) =>
    router.visit(action, { preserveScroll: true });

// Fetched as JSON and kept only here: no page visit, and the password never
// becomes a page prop that Inertia keeps in the browser's history state.
const passwordRequest = useHttp();
const revealedPassword = ref<string | null>(null);
const passwordFailed = ref(false);

const revealPassword = async () => {
    passwordFailed.value = false;

    try {
        const response = (await passwordRequest.submit(
            password(props.server.uuid),
        )) as { password: string | null };
        revealedPassword.value = response.password;
    } catch {
        passwordFailed.value = true;
    }
};

// A password reset, reinstall or rebuild sets a new password: the one shown is
// hidden again whenever such a task starts or finishes.
const passwordTask = computed(() => {
    const task = props.tasks.find((candidate) =>
        ['reset_password', 'reinstall', 'create'].includes(candidate.type),
    );

    return task ? `${task.uuid}:${task.status}` : null;
});

watch(passwordTask, () => (revealedPassword.value = null));

const modelLabel =
    NETWORK_MODELS.find((model) => model.value === props.server.network_model)
        ?.label ?? props.server.network_model;

// Overview, apps, firewall, SSH keys and tasks on their own tabs. The tab survives the
// redirect back after an action (e.g. installing an app) for this server.
type Tab =
    | 'overview'
    | 'usage'
    | 'apps'
    | 'firewall'
    | 'ssh-keys'
    | 'snapshots'
    | 'tasks';
const tabKey = `server-tab:${props.server.uuid}`;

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

const storedTab = (): Tab | null => {
    try {
        const value = sessionStorage.getItem(tabKey);

        return value === 'overview' ||
            (value === 'usage' && hasUsage.value) ||
            value === 'apps' ||
            value === 'tasks' ||
            (value === 'firewall' && hasFirewall.value) ||
            (value === 'ssh-keys' && hasSshKeys.value) ||
            (value === 'snapshots' && hasSnapshots.value)
            ? value
            : null;
    } catch {
        return null;
    }
};
const page = usePage();
const requestedTab = (): Tab | null =>
    new URLSearchParams(page.url.split('?')[1]).get('tab') === 'tasks'
        ? 'tasks'
        : null;
const tab = ref<Tab>(
    props.revealedAppOutputs
        ? 'apps'
        : (requestedTab() ?? storedTab() ?? 'overview'),
);

// A server leaving the active or suspended states (e.g. terminated) loses the tab.
watch(hasFirewall, (value) => {
    if (!value && tab.value === 'firewall') {
        tab.value = 'overview';
    }
});
watch(hasSshKeys, (value) => {
    if (!value && tab.value === 'ssh-keys') {
        tab.value = 'overview';
    }
});
watch(hasSnapshots, (value) => {
    if (!value && tab.value === 'snapshots') {
        tab.value = 'overview';
    }
});

watch(tab, (value) => {
    try {
        sessionStorage.setItem(tabKey, value);
    } catch {
        // Private windows: the tab is simply not remembered.
    }
});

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
                      props.snapshots.items.length + props.backups.items.length,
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
    nextTick(() =>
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

const runningTasks = computed(() =>
    props.tasks.filter(
        (task) => task.status === 'queued' || task.status === 'running',
    ),
);

// The keys change once this task succeeded (docs/adr/0049).
const changingSshKeys = computed(() =>
    runningTasks.value.some((task) => task.type === 'change_ssh_keys'),
);
// The keys are not polled: reloaded once, when such a task has finished.
watch(changingSshKeys, (changing, before) => {
    if (before && !changing) {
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
    [snapshotBusy, backupBusy],
    ([snapshot, backup], [before, backupBefore]) => {
        if ((before && !snapshot) || (backupBefore && !backup)) {
            router.reload({ only: ['snapshots', 'backups', 'server', 'apps'] });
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
// The Suspend dialog opened from the power menu.
const suspending = ref(false);
// Start and Finish the move offered inside the notices that ask for them.
const {
    pending: noticePending,
    busy: noticeBusy,
    visit: noticeVisit,
} = usePendingVisit();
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
const firewallDrift = computed(() =>
    props.drifts.some((drift) => drift.type === 'firewall_mismatch'),
);
const offerAntiSpoofing = computed(
    () =>
        ['active', 'suspended'].includes(props.server.status) &&
        (firewallDrift.value ||
            (props.server.origin === 'adopted' &&
                props.server.firewall_checked_at === null)),
);
const antiSpoofingOn = computed(
    () => props.server.firewall_checked_at !== null && !firewallDrift.value,
);

const toggleTestServer = () =>
    router.visit(testServer(props.server.uuid), {
        data: { is_test: !props.server.is_test },
        preserveScroll: true,
    });

// The restart a pending change waits for, right from its notice.
const confirmingReboot = ref(false);
const restartForChanges = () =>
    router.visit(powerAction(props.power === 'running' ? 'reboot' : 'start'), {
        preserveScroll: true,
    });
</script>

<template>
    <Head :title="title" />

    <div class="flex flex-col gap-6 p-4">
        <!-- Whatever tab is open, a task that starts or ends is read out. -->
        <TaskAnnouncer :tasks="tasks" />
        <!-- Who the server is, its state and the everyday controls. -->
        <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
            <div class="flex min-w-0 flex-col gap-2">
                <!-- Without the heading's own bottom margin: the status badges belong right under it. -->
                <Heading class="mb-0!" :title="title" />
                <ServerIdentity :server="server" />
                <!-- One state line: the panel's status and what Proxmox reports. -->
                <div
                    class="flex flex-wrap items-center gap-2"
                    data-test="server-state"
                >
                    <ServerStatusBadge :status="server.status" />
                    <StatusBadge
                        v-if="active && vmAway"
                        :tone="vmState === 'moving' ? 'warning' : 'danger'"
                        :label="vmBadge"
                        data-test="vm-away"
                    />
                    <PowerStateBadge v-else-if="active" :power="power" />
                    <StatusBadge
                        v-if="server.origin === 'adopted'"
                        tone="neutral"
                        label="Adopted"
                    />
                    <StatusBadge
                        v-if="server.is_test"
                        tone="neutral"
                        label="Test server"
                    />
                </div>
            </div>
            <!-- The everyday controls; the console leads, so on a phone it is first. -->
            <div
                v-if="active && !vmAway"
                class="flex flex-wrap items-center gap-2"
                data-test="server-actions"
            >
                <Button v-if="server.guest_type !== 'lxc'" size="sm" as-child>
                    <a
                        :href="openConsole(server.uuid).url"
                        target="_blank"
                        rel="noopener"
                    >
                        <Monitor class="h-4 w-4" />
                        {{ $t('Console') }}
                    </a>
                </Button>
                <PowerControls
                    :power="power"
                    :busy="busy"
                    :action="powerAction"
                    :hostname="server.hostname"
                    :can-suspend="server.guest_type !== 'lxc' && !vmBlocked"
                    @suspend="suspending = true"
                />
            </div>
            <!-- Suspend from the power menu: during an incident it is at hand, not at the bottom of the page. -->
            <SuspendDialog
                v-if="active"
                v-model:open="suspending"
                :trigger="false"
                :paused="server.suspends_paused"
                :action="suspend(server.uuid)"
            />
        </div>

        <!-- Why the server is in error and what to do about it, before anything else. -->
        <FailedTaskNotice
            v-if="server.can_retry || server.can_rebuild"
            :tasks="tasks"
            :hostname="server.hostname"
            :can-retry="server.can_retry"
            :retry="retry(server.uuid)"
            :rebuild="server.can_rebuild ? rebuild(server.uuid) : null"
            @show-tasks="tab = 'tasks'"
        />

        <Notice v-if="server.reboot_required" data-test="reboot-required">
            <div
                class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2"
            >
                <span>{{
                    $t('Some changes take effect when the server restarts.')
                }}</span>
                <template v-if="active && !vmAway">
                    <Button
                        v-if="power === 'running'"
                        variant="outline"
                        size="sm"
                        class="bg-background"
                        :disabled="busy"
                        data-test="reboot-required-reboot"
                        @click="confirmingReboot = true"
                    >
                        <RotateCw class="h-4 w-4" />
                        {{ $t('Reboot now') }}
                    </Button>
                    <Button
                        v-else-if="power === 'stopped'"
                        variant="outline"
                        size="sm"
                        class="bg-background"
                        :disabled="busy"
                        data-test="reboot-required-start"
                        @click="restartForChanges"
                    >
                        <Play class="h-4 w-4" />
                        {{ $t('Start now') }}
                    </Button>
                </template>
            </div>
        </Notice>
        <ConfirmDialog
            v-model:open="confirmingReboot"
            title="Reboot the server?"
            :description="
                $t(
                    'The operating system is asked to restart. Running programs are stopped.',
                )
            "
            confirm-label="Reboot"
            @confirm="restartForChanges"
        />

        <Notice v-if="server.status === 'suspended'" data-test="suspension">
            <template v-if="server.suspension_cause === 'traffic'">
                {{
                    $t(
                        'Suspended by the panel over its traffic quota. It is unsuspended when the next period starts or its quota is raised.',
                    )
                }}
            </template>
            <template v-else-if="server.suspension_cause === 'usage'">
                {{
                    $t(
                        'Suspended by the panel over a usage limit. It stays suspended until you or the billing system unsuspend it.',
                    )
                }}
            </template>
            <template v-else>{{ $t('Suspended.') }}</template>
            <span v-if="server.suspension_reason" class="block font-medium">{{
                server.suspension_reason
            }}</span>
        </Notice>

        <Notice
            v-if="vmState === 'missing'"
            tone="danger"
            data-test="vm-missing"
        >
            {{
                $t(
                    'Proxmox has no VM :vmid in this cluster: it was deleted outside the panel. The next sync records it under drift, where you can mark the server as failed. Reinstall builds it again.',
                    { vmid: String(server.vmid) },
                )
            }}
        </Notice>

        <Notice
            v-else-if="vmState === 'elsewhere'"
            tone="danger"
            data-test="vm-elsewhere"
        >
            {{
                $t(
                    'Proxmox has VM :vmid on node :actual, not on :node: it was migrated outside the panel. The next sync records it under drift, where Accept Proxmox values takes the new node over.',
                    {
                        vmid: String(server.vmid),
                        actual: vm?.node ?? '—',
                        node: server.node,
                    },
                )
            }}
        </Notice>

        <Notice v-else-if="vmState === 'moving'" data-test="vm-moving">
            <div
                class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2"
            >
                <span>{{
                    $t(
                        'A move of this server has not finished: its VM is no longer on :node. If the move failed, Finish the move completes it.',
                        { node: server.node },
                    )
                }}</span>
                <!-- The control the note talks about, right here (DESIGN.md, Notices). -->
                <Button
                    v-if="finishableMove"
                    variant="outline"
                    size="sm"
                    class="bg-background"
                    :disabled="busy || noticePending !== null"
                    data-test="vm-moving-finish"
                    @click="
                        noticeVisit(
                            'finish',
                            finishMove([server.uuid, finishableMove.uuid]),
                        )
                    "
                >
                    <Spinner v-if="noticeBusy('finish')" />
                    {{ $t('Finish the move') }}
                </Button>
            </div>
        </Notice>

        <Notice v-else-if="vmStopped" data-test="vm-stopped">
            <div
                class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2"
            >
                <span>{{
                    $t(
                        'The server is not running in Proxmox. Start it to reset its password or install apps.',
                    )
                }}</span>
                <Button
                    variant="outline"
                    size="sm"
                    class="bg-background"
                    :disabled="busy || noticePending !== null"
                    data-test="vm-stopped-start"
                    @click="noticeVisit('start', powerAction('start'))"
                >
                    <Spinner v-if="noticeBusy('start')" />
                    <Play v-else class="h-4 w-4" />
                    {{ $t('Start now') }}
                </Button>
            </div>
        </Notice>

        <DriftList v-if="drifts.length > 0" :drifts="drifts" />

        <!-- Scrolls sideways on phones; arrow keys move between tabs. -->
        <div
            ref="tablist"
            role="tablist"
            :aria-label="$t('Server sections')"
            class="-mx-4 flex [scrollbar-width:none] gap-1 overflow-x-auto border-b px-4"
            :style="tabMask"
            data-test="server-tabs"
            @keydown="moveTab"
            @scroll.passive="measureTabs"
        >
            <button
                v-for="item in tabs"
                :key="item.value"
                type="button"
                role="tab"
                :id="`server-tab-${item.value}`"
                :aria-selected="tab === item.value"
                :aria-controls="
                    tab === item.value ? 'server-tabpanel' : undefined
                "
                :tabindex="tab === item.value ? 0 : -1"
                :data-test="`tab-${item.value}`"
                class="-mb-px inline-flex shrink-0 items-center gap-1.5 border-b-2 px-3 py-2 text-sm font-medium whitespace-nowrap transition-colors outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:ring-inset"
                :class="
                    tab === item.value
                        ? 'border-foreground text-foreground'
                        : 'border-transparent text-muted-foreground hover:text-foreground'
                "
                @click="tab = item.value"
            >
                {{ $t(item.label) }}
                <span
                    v-if="item.count"
                    class="rounded-full bg-muted px-1.5 text-xs tabular-nums"
                    >{{ item.count }}</span
                >
                <LoaderCircle
                    v-if="item.value === 'tasks' && runningTasks.length"
                    class="size-3.5 animate-spin text-muted-foreground motion-reduce:[animation-duration:2.5s]"
                    role="img"
                    :aria-label="$t('A task is running')"
                />
            </button>
        </div>

        <div
            id="server-tabpanel"
            role="tabpanel"
            :aria-labelledby="`server-tab-${tab}`"
            class="flex flex-col gap-6"
            data-test="server-tabpanel"
        >
            <!-- Only hidden on other tabs, so rules being edited survive a look elsewhere. -->
            <FirewallSection
                v-if="hasFirewall"
                v-show="tab === 'firewall'"
                :server="server.uuid"
                :firewall="firewall"
                :disabled="vmBlocked"
            />

            <template v-if="tab === 'overview'">
                <TaskList v-if="runningTasks.length" :tasks="runningTasks" />

                <!-- What support work needs most often, first; why any is unavailable, right below them. -->
                <section
                    v-if="active"
                    class="flex flex-col gap-3 rounded-xl border p-4"
                    role="group"
                    :aria-labelledby="`everyday-${server.uuid}`"
                    :aria-describedby="
                        everydayBlocked
                            ? `everyday-reason-${server.uuid}`
                            : undefined
                    "
                    data-test="everyday-tasks"
                >
                    <h2 :id="`everyday-${server.uuid}`" class="font-medium">
                        {{ $t('Everyday tasks') }}
                    </h2>
                    <div class="flex flex-wrap gap-2">
                        <ResetPasswordButton
                            :action="resetPassword(server.uuid)"
                            :disabled="busy || agentDown"
                        />
                        <ReinstallDialog
                            :action="reinstall(server.uuid)"
                            :hostname="server.hostname"
                            :options="reinstallOptions"
                            :current-system="server.os_template"
                            :ssh-keys="
                                sshKeys.keys
                                    .map((key) => key.public_key)
                                    .join('\n')
                            "
                            :disabled="
                                busy || (vmAway && vmState !== 'missing')
                            "
                        />
                        <HostnameDialog
                            :action="changeHostname(server.uuid)"
                            :hostname="server.hostname"
                            :platform="server.platform"
                            :disabled="vmBlocked"
                        />
                    </div>
                    <p
                        v-if="everydayBlocked"
                        :id="`everyday-reason-${server.uuid}`"
                        class="text-sm text-muted-foreground"
                        data-test="everyday-reason"
                    >
                        {{ $t(everydayBlocked) }}
                    </p>
                </section>

                <section class="flex flex-col gap-3 rounded-xl border p-4">
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <h2 class="font-medium">
                            {{ $t('IP addresses') }}
                            <span
                                class="text-sm font-normal text-muted-foreground"
                                >· {{ $t(modelLabel) }}</span
                            >
                            <StatusBadge
                                v-if="antiSpoofingOn"
                                class="ml-2 align-middle"
                                tone="success"
                                label="Anti-spoofing on"
                                :title="
                                    $t('Checked :time', {
                                        time: formatDateTime(
                                            server.firewall_checked_at,
                                        ),
                                    })
                                "
                            />
                            <StatusBadge
                                v-else-if="firewallDrift"
                                class="ml-2 align-middle"
                                tone="warning"
                                label="Anti-spoofing off"
                            />
                        </h2>
                        <div
                            v-if="active || offerAntiSpoofing"
                            class="flex flex-wrap gap-2"
                        >
                            <AntiSpoofingButton
                                v-if="offerAntiSpoofing"
                                :action="enableAntiSpoofing(server.uuid)"
                                :addresses="
                                    server.addresses.map(
                                        (address) => address.address,
                                    )
                                "
                                :disabled="busy"
                            />
                            <ReapplyAddressesButton
                                v-if="active"
                                :action="reapplyAddresses(server.uuid)"
                                :disabled="
                                    vmBlocked || server.addresses.length === 0
                                "
                            />
                            <AddressesDialog
                                v-if="active"
                                :action="changeAddresses(server.uuid)"
                                :addresses="server.addresses"
                                :pools="addressPools"
                                :disabled="vmBlocked"
                            />
                        </div>
                    </div>
                    <!-- One row per address: what it is on the left, its actions on the right. -->
                    <ul
                        class="flex flex-col divide-y text-sm"
                        data-test="addresses"
                    >
                        <li
                            v-for="address in server.addresses"
                            :key="address.address"
                            class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2 first:pt-0 last:pb-0"
                        >
                            <div
                                class="flex min-w-0 flex-1 basis-48 flex-col gap-0.5"
                            >
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="inline-flex items-center">
                                        <span class="font-mono break-all">{{
                                            address.address
                                        }}</span>
                                        <CopyButton
                                            :value="address.address"
                                            label="Copy IP address"
                                        />
                                    </span>
                                    <StatusBadge
                                        v-if="address.primary"
                                        tone="neutral"
                                        label="Primary"
                                    />
                                    <Link
                                        :href="showPool(address.pool.uuid)"
                                        class="text-xs text-muted-foreground underline-offset-4 hover:underline"
                                        >{{ address.pool.name }}</Link
                                    >
                                </div>
                                <div
                                    v-if="address.ptr || address.ptr_pending"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{ $t('Reverse DNS') }}:
                                    <span
                                        v-if="address.ptr"
                                        class="font-mono break-words"
                                        >{{ address.ptr }}</span
                                    >
                                    <span
                                        v-if="address.ptr_pending"
                                        class="text-muted-foreground"
                                    >
                                        ({{ $t('pending') }})</span
                                    >
                                </div>
                            </div>
                            <div
                                v-if="active"
                                class="flex shrink-0 items-center gap-1"
                            >
                                <RdnsDialog
                                    :action="rdns(server.uuid)"
                                    :address="address.address"
                                    :ptr="address.ptr"
                                />
                                <RemoveAddressButton
                                    v-if="!address.primary"
                                    :action="changeAddresses(server.uuid)"
                                    :address="address.address"
                                    :disabled="vmBlocked"
                                />
                                <!-- Keeps Reverse DNS aligned on rows that cannot be removed. -->
                                <span
                                    v-else
                                    class="size-8"
                                    aria-hidden="true"
                                />
                            </div>
                        </li>
                        <li
                            v-if="server.addresses.length === 0"
                            class="text-muted-foreground"
                        >
                            {{ $t('No IP addresses.') }}
                        </li>
                    </ul>
                </section>

                <div class="grid gap-4 lg:grid-cols-3">
                    <section class="flex flex-col gap-3 rounded-xl border p-4">
                        <div class="flex items-center justify-between gap-2">
                            <h2 class="font-medium">{{ $t('Resources') }}</h2>
                            <ResourcesDialog
                                v-if="active"
                                :action="resources(server.uuid)"
                                :options="resourceOptions"
                                :disabled="vmBlocked"
                            />
                        </div>
                        <dl class="grid gap-2 text-sm">
                            <div>
                                <dt class="text-muted-foreground">
                                    {{ $t('Package') }}
                                </dt>
                                <dd class="font-medium">
                                    {{ server.package ?? $t('Custom') }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">
                                    {{ $t('CPU, memory and disk') }}
                                </dt>
                                <dd>
                                    {{ server.cpu_cores }} vCPU ·
                                    {{ formatMib(server.memory_mib) }} ·
                                    {{ formatMib(server.disk_mib) }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">
                                    {{ $t('Port speed and traffic') }}
                                </dt>
                                <dd>
                                    {{
                                        server.port_speed_mbps
                                            ? `${server.port_speed_mbps} Mbps`
                                            : $t('unlimited')
                                    }}
                                    · {{ formatTraffic(server.traffic_bytes) }}
                                </dd>
                            </div>
                        </dl>
                    </section>

                    <section class="flex flex-col gap-3 rounded-xl border p-4">
                        <h2 class="font-medium">{{ $t('Access') }}</h2>
                        <dl class="grid gap-2 text-sm">
                            <div>
                                <dt class="text-muted-foreground">
                                    {{ $t('Root password') }}
                                </dt>
                                <dd
                                    v-if="revealedPassword"
                                    class="flex items-center gap-1"
                                >
                                    <span
                                        class="min-w-0 font-mono text-sm break-all select-all"
                                        data-test="root-password"
                                        >{{ revealedPassword }}</span
                                    >
                                    <CopyButton
                                        :value="revealedPassword"
                                        label="Copy root password"
                                    />
                                </dd>
                                <dd
                                    v-else-if="server.has_password"
                                    class="flex flex-col items-start gap-1"
                                >
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        :disabled="passwordRequest.processing"
                                        data-test="reveal-password"
                                        @click="revealPassword"
                                    >
                                        <Eye class="h-4 w-4" />
                                        {{ $t('Show') }}
                                    </Button>
                                    <span
                                        v-if="passwordFailed"
                                        class="text-xs text-destructive"
                                        >{{
                                            $t(
                                                'The password could not be shown.',
                                            )
                                        }}</span
                                    >
                                </dd>
                                <dd v-else>—</dd>
                            </div>
                            <div v-if="active">
                                <dt class="text-muted-foreground">
                                    {{ $t('Guest agent') }}
                                </dt>
                                <dd class="font-medium">
                                    <template v-if="vmAway || vmStopped">{{
                                        $t('Server not running')
                                    }}</template>
                                    <template v-else-if="agent === undefined">{{
                                        $t('Checking…')
                                    }}</template>
                                    <template v-else-if="agent === true">{{
                                        $t('Reachable')
                                    }}</template>
                                    <template v-else-if="agent === false">{{
                                        $t('Not reachable')
                                    }}</template>
                                    <template v-else>{{
                                        $t('Unknown')
                                    }}</template>
                                </dd>
                            </div>
                        </dl>
                    </section>

                    <section class="flex flex-col gap-3 rounded-xl border p-4">
                        <h2 class="font-medium">
                            {{ $t('Placement and billing') }}
                        </h2>
                        <dl class="grid gap-2 text-sm">
                            <div>
                                <dt class="text-muted-foreground">
                                    {{ $t('Location') }}
                                </dt>
                                <dd class="font-medium">
                                    {{ server.location }}
                                </dd>
                                <dd class="text-xs">
                                    <Link
                                        :href="showCluster(server.cluster.uuid)"
                                        class="hover:underline"
                                        >{{ server.cluster.name }}</Link
                                    >
                                    ·
                                    <span class="font-mono">{{
                                        server.node
                                    }}</span>
                                    <template v-if="server.storage">
                                        · {{ server.storage }}</template
                                    >
                                </dd>
                            </div>
                            <div
                                v-if="server.storage_disks"
                                data-test="server-physical-disks"
                            >
                                <dt class="text-muted-foreground">
                                    {{ $t('Physical disk') }}
                                </dt>
                                <dd
                                    v-if="
                                        server.storage_disks.backing ===
                                        'network'
                                    "
                                    class="font-medium"
                                >
                                    {{ $t('Network storage') }}
                                </dd>
                                <template v-else>
                                    <dd
                                        v-for="disk in server.storage_disks
                                            .disks"
                                        :key="disk.devpath"
                                        class="font-medium"
                                    >
                                        <span class="font-mono">{{
                                            disk.devpath
                                        }}</span>
                                        <template v-if="disk.model">
                                            · {{ disk.model }}</template
                                        >
                                        <template v-if="disk.type">
                                            ·
                                            {{
                                                disk.type.toUpperCase()
                                            }}</template
                                        >
                                        <template v-if="disk.size_bytes">
                                            ·
                                            {{
                                                formatBytes(disk.size_bytes)
                                            }}</template
                                        >
                                        <StatusBadge
                                            v-if="disk.health !== 'ok'"
                                            class="ml-1"
                                            :tone="healthTone[disk.health]"
                                            :label="healthLabel[disk.health]"
                                        />
                                    </dd>
                                    <dd class="text-xs text-muted-foreground">
                                        {{
                                            backingName(
                                                server.storage_disks.backing,
                                            )
                                        }}
                                        <template
                                            v-if="server.storage_disks.guessed"
                                        >
                                            ({{ $t('estimated') }})</template
                                        >
                                    </dd>
                                </template>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">
                                    {{ $t('Billing service ID') }}
                                </dt>
                                <dd class="font-mono font-medium">
                                    {{ server.external_id ?? '—' }}
                                </dd>
                                <dd
                                    v-if="server.billing_system"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{ server.billing_system }}
                                </dd>
                                <dd
                                    v-if="server.external_client_id"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{
                                        $t('Client ID: :id', {
                                            id: server.external_client_id,
                                        })
                                    }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">
                                    {{ $t('Created') }}
                                </dt>
                                <dd>
                                    {{
                                        formatDateTime(
                                            server.provisioned_at ??
                                                server.created_at,
                                        )
                                    }}
                                </dd>
                            </div>
                        </dl>
                        <!-- Moving to another node, cluster or location (docs/adr/0037). -->
                        <MoveHistory
                            v-if="moveOptions.moves.length"
                            :moves="moveOptions.moves"
                            :finish="(move) => finishMove([server.uuid, move])"
                            :disabled="busy"
                        />
                    </section>
                </div>

                <!-- Live figures from Proxmox while its VM exists (docs/adr/0036). -->
                <ServerStatsCards
                    v-if="
                        ['active', 'suspended'].includes(server.status) &&
                        !vmAway
                    "
                    :server-uuid="server.uuid"
                    :port-speed-mbps="server.port_speed_mbps"
                />

                <UsageSection
                    v-if="['active', 'suspended'].includes(server.status)"
                    :usage="usage"
                    :exempt="server.usage_exempt"
                    :exempt-action="usageExempt(server.uuid)"
                />

                <!-- Administrators' tools rather than everyday support, folded away until needed. -->
                <ServerToolsSection
                    v-if="toolsContents.length"
                    :contents="toolsContents"
                    :attention="toolsAttention"
                >
                    <ServerChecks
                        v-if="active || server.verification"
                        :verification="server.verification"
                        :action="active ? verify(server.uuid) : undefined"
                        :disabled="vmBlocked"
                    />

                    <ServerScripts
                        v-if="scripts.length || scriptRuns.length"
                        :server-uuid="server.uuid"
                        :hostname="server.hostname"
                        :scripts="scripts"
                        :runs="scriptRuns"
                        :disabled="!active || vmBlocked || agentDown"
                    />

                    <!-- Only the billing system's reinstalls are limited (docs/adr/0045). -->
                    <ReinstallLimitSection
                        v-if="hasReinstallLimit"
                        :limit="reinstallLimit"
                        :action="updateReinstallLimit(server.uuid)"
                        :reset-action="resetReinstalls(server.uuid)"
                    />

                    <!-- Moving to another node, cluster or location (docs/adr/0037). -->
                    <section
                        v-if="canMove"
                        class="flex flex-col gap-3 rounded-xl border p-4"
                        data-test="server-move-section"
                    >
                        <div>
                            <h2 class="font-medium">{{ $t('Move') }}</h2>
                            <p class="text-sm text-muted-foreground">
                                {{
                                    $t(
                                        'Moves the server to another node, or its disk to another storage of its node. With moves to other clusters turned on, also to another cluster or location.',
                                    )
                                }}
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <MoveDialog
                                :action="moveServer(server.uuid)"
                                :options="moveOptions"
                                :hostname="server.hostname"
                                :disabled="vmBlocked"
                            />
                            <DiskMoveDialog
                                v-if="server.guest_type !== 'lxc'"
                                :action="moveDisk(server.uuid)"
                                :options="diskMove"
                                :disabled="vmBlocked"
                            />
                        </div>
                    </section>
                </ServerToolsSection>

                <!-- Operations that interrupt or remove the server. -->
                <section
                    v-if="
                        ['active', 'suspended', 'error'].includes(server.status)
                    "
                    class="flex flex-col gap-3 rounded-xl border border-destructive/30 p-4"
                    data-test="server-lifecycle"
                >
                    <div>
                        <h2 class="font-medium">
                            {{ $t('Suspend or delete') }}
                        </h2>
                        <p class="text-sm text-muted-foreground">
                            {{
                                $t(
                                    'Billing systems usually do this for you. Deleting cannot be undone.',
                                )
                            }}
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <SuspendDialog
                            v-if="active"
                            :paused="server.suspends_paused"
                            :action="suspend(server.uuid)"
                            :disabled="vmBlocked"
                        />
                        <!-- Suspended by the panel itself: an administrator may make it theirs (docs/adr/0039 §8). -->
                        <SuspendDialog
                            v-if="
                                server.status === 'suspended' &&
                                server.suspension_cause
                            "
                            take-over
                            :action="suspend(server.uuid)"
                            :disabled="busy"
                        />
                        <UnsuspendDialog
                            v-if="server.status === 'suspended'"
                            :action="unsuspend(server.uuid)"
                            :disabled="busy"
                        />
                    </div>
                    <!-- Kept apart from Reinstall, and confirmed by typing the hostname. Deleting would leave a VM moved to another node running there. -->
                    <div
                        v-if="!['elsewhere', 'moving'].includes(vmState)"
                        class="flex flex-wrap items-center justify-between gap-3 border-t pt-3"
                    >
                        <p class="text-sm text-muted-foreground">
                            {{
                                $t(
                                    'Deleting removes the VM, its disks and its IP addresses for good.',
                                )
                            }}
                        </p>
                        <TypedConfirmDialog
                            :action="destroy(server.uuid)"
                            :hostname="server.hostname"
                            :icon="Trash2"
                            label="Delete server"
                            title="Delete this server?"
                            description="The VM and its disks are deleted on Proxmox and its IP addresses are released. This cannot be undone, also for a server of a billing system."
                            submit-label="Delete server"
                            destructive
                            data-test="server-delete"
                        />
                    </div>
                </section>
            </template>

            <template v-else-if="tab === 'apps'">
                <Notice
                    v-if="active && agent === false && !vmAway && !vmStopped"
                    data-test="apps-agent-unreachable"
                >
                    {{
                        $t(
                            'The guest agent (qemu-guest-agent) in the server does not answer, so apps cannot be installed or run.',
                        )
                    }}
                </Notice>
                <AppList
                    :apps="apps"
                    :options="appOptions"
                    :unavailable="unavailableApps"
                    :action="installApp(server.uuid)"
                    :disabled="!active || agentDown"
                    :revealed="revealedAppOutputs"
                />

                <section
                    v-if="entitlements.length || entitlementOptions.length"
                    class="flex flex-col gap-4"
                >
                    <Heading variant="small" title="Paid apps" />
                    <AppEntitlementList
                        :entitlements="entitlements"
                        :options="entitlementOptions"
                        :action="grantEntitlement(server.uuid)"
                        :disabled="server.status === 'terminated'"
                    />
                </section>

                <!-- Trial runs of app drafts (docs/adr/0018 §7); never on a billing system's server. -->
                <section
                    v-if="
                        !server.billing_system && server.status !== 'terminated'
                    "
                    class="flex flex-wrap items-center justify-between gap-3 rounded-xl border p-4"
                    data-test="test-server"
                >
                    <div>
                        <h2 class="font-medium">{{ $t('Test server') }}</h2>
                        <p class="text-sm text-muted-foreground">
                            {{
                                $t(
                                    'Drafts of apps can be tried on test servers from the app editor. Only use a server nobody depends on. Reset after trial reinstalls it from its template, removing every app.',
                                )
                            }}
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <!-- It wipes the disks: typed hostname, like a reinstall. -->
                        <TypedConfirmDialog
                            v-if="server.is_test && active"
                            :action="trialReset(server.uuid)"
                            :hostname="server.hostname"
                            :disabled="vmBlocked"
                            :icon="RotateCcw"
                            label="Reset after trial"
                            title="Reset after trial?"
                            description="The server is rolled back to its trial base snapshot, or reinstalled from its template when it has none. Everything written since is lost and every app installed since is removed. IP addresses and SSH keys stay."
                            submit-label="Reset after trial"
                            destructive
                            data-test="trial-reset"
                        />
                        <Button
                            variant="outline"
                            size="sm"
                            @click="toggleTestServer"
                        >
                            {{
                                server.is_test
                                    ? $t('Stop using as a test server')
                                    : $t('Use as a test server')
                            }}
                        </Button>
                    </div>
                </section>
            </template>

            <UsageHistorySection
                v-else-if="tab === 'usage'"
                :server-uuid="server.uuid"
            />

            <SshKeysSection
                v-else-if="tab === 'ssh-keys'"
                :server="server.uuid"
                :ssh-keys="sshKeys"
                :changing="changingSshKeys"
                :disabled="vmBlocked || agentDown"
            />

            <div v-else-if="tab === 'snapshots'" class="flex flex-col gap-4">
                <SnapshotsSection
                    v-if="server.status !== 'terminated'"
                    :server="server.uuid"
                    :hostname="server.hostname"
                    :snapshots="snapshots"
                    :busy="snapshotBusy"
                    :disabled="vmBlocked || backupBusy"
                />
                <BackupsSection
                    :server="server.uuid"
                    :hostname="server.hostname"
                    :backups="backups"
                    :busy="backupBusy"
                    :disabled="vmBlocked || snapshotBusy"
                    :terminated="server.status === 'terminated'"
                />
            </div>

            <TaskList v-else-if="tab === 'tasks'" :tasks="tasks" />
        </div>
    </div>
</template>
