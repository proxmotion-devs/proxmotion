<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    Eye,
    LoaderCircle,
    Monitor,
    Play,
    RotateCcw,
    RotateCw,
    Trash2,
} from '@lucide/vue';

import { ref } from 'vue';
import CopyButton from '@/components/admin/CopyButton.vue';
import ServerConfirmation from '@/components/servers/ServerConfirmation.vue';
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
import InternalNotes from '@/components/admin/InternalNotes.vue';
import ObservedAddressesCard from '@/components/servers/ObservedAddressesCard.vue';
import ServerLimitsSection from '@/components/servers/ServerLimitsSection.vue';
import TaskList from '@/components/servers/TaskList.vue';
import UnsuspendDialog from '@/components/servers/UnsuspendDialog.vue';
import UsageHistorySection from '@/components/servers/UsageHistorySection.vue';
import UsageSection from '@/components/servers/UsageSection.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    screenLinks,
    useServerActions,
    useServerAccess,
    useServerDetails,
    useServerPower,
    type ServerDetailsProps,
} from '@proxmotion/theme-sdk';

const props = withDefaults(
    defineProps<ServerDetailsProps>(),
    // Vue turns a missing Boolean prop into false, which showed the agent as
    // unreachable while the deferred prop was still loading.
    { agent: undefined },
);
const {
    title,
    formatDateTime,
    hasReinstallLimit,
    canMove,
    toolsContents,
    toolsAttention,
    busy,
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
    changingSshKeys,
    snapshotBusy,
    backupBusy,
    active,
    verifying,
    checkAgain,
    vmState,
    vmAway,
    vmStopped,
    vmBlocked,
    suspending,
    noticePending,
    noticeBusy,
    finishPendingMove,
    clusterUrl,
    formatBytes,
    formatMib,
    formatTraffic,
    healthTone,
    healthLabel,
    backingName,
    finishableMove,
    vmBadge,
    agentDown,
    everydayBlocked,
    applyingAddresses,
    firewallDrift,
    cardDrift,
    offerAntiSpoofing,
    antiSpoofingOn,
    toggleTestServer,
    revealedAppOutputs,
} = { ...useServerDetails(props), ...useServerActions(props) };
const addressesDialog = ref<InstanceType<typeof AddressesDialog>>();
const {
    consoleUrl,
    revealedPassword,
    revealing,
    passwordFailed,
    revealPassword,
    hidePassword,
} = useServerAccess(props, tab);
const controller = useServerPower(() => ({
    server: props.server,
    power: props.power,
    vm: props.vm?.state,
    busy: busy.value || noticePending.value !== null,
}));
const { choose, processing, submitting } = controller;
</script>

<template>
    <Head :title="title" />

    <div class="flex flex-col gap-6 p-4">
        <!-- Whatever tab is open, a task that starts or ends is read out. -->
        <TaskAnnouncer :key="server.uuid" :tasks="tasks" />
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
                <Button v-if="consoleUrl" size="sm" as-child>
                    <a :href="consoleUrl" target="_blank" rel="noopener">
                        <Monitor class="h-4 w-4" />
                        {{ $t('Console') }}
                    </a>
                </Button>
                <PowerControls
                    :power="power"
                    :busy="busy"
                    :controller="controller"
                    :server="server.uuid"
                    :hostname="server.hostname"
                    :can-suspend="server.guest_type !== 'lxc' && !vmBlocked"
                    @suspend="suspending = true"
                />
            </div>
            <!-- Suspend from the power menu: during an incident it is at hand, not at the bottom of the page. -->
            <SuspendDialog
                :key="server.uuid + '-suspend-menu'"
                v-if="active"
                v-model:open="suspending"
                :trigger="false"
                :disabled="vmBlocked"
                :paused="server.suspends_paused"
                :server="server.uuid"
            />
        </div>

        <!-- Why the server is in error and what to do about it, before anything else. -->
        <FailedTaskNotice
            v-if="server.can_retry || server.can_rebuild"
            :tasks="tasks"
            :hostname="server.hostname"
            :can-retry="server.can_retry"
            :server="server.uuid"
            :rebuild="server.can_rebuild"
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
                        :disabled="busy || processing"
                        data-test="reboot-required-reboot"
                        @click="choose('reboot')"
                    >
                        <RotateCw class="h-4 w-4" />
                        {{ $t('Reboot now') }}
                    </Button>
                    <Button
                        v-else-if="power === 'stopped'"
                        variant="outline"
                        size="sm"
                        class="bg-background"
                        :disabled="busy || processing"
                        data-test="reboot-required-start"
                        @click="choose('start')"
                    >
                        <Play class="h-4 w-4" />
                        {{ $t('Start now') }}
                    </Button>
                </template>
            </div>
        </Notice>
        <Notice v-if="server.throttled_mbps !== null" data-test="throttled">
            {{
                $t(
                    'Its traffic quota is used up: the panel lowered its port speed to :speed Mbps. It gets its own speed back when the next period starts or its quota is raised.',
                    { speed: String(server.throttled_mbps) },
                )
            }}
        </Notice>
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
                    :disabled="busy || processing || noticePending !== null"
                    data-test="vm-moving-finish"
                    @click="finishPendingMove(finishableMove.uuid)"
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
                    :disabled="busy || processing || noticePending !== null"
                    data-test="vm-stopped-start"
                    @click="choose('start')"
                >
                    <Spinner v-if="submitting === 'start'" />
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
                :key="server.uuid + '-FirewallSection'"
                v-if="hasFirewall"
                v-show="tab === 'firewall'"
                :server="server.uuid"
                :firewall="firewall"
                :disabled="vmBlocked"
            />

            <template v-if="tab === 'overview'">
                <TaskList v-if="runningTasks.length" :tasks="runningTasks" />
                <p
                    v-for="note in (notes ?? []).filter((n) => n.is_pinned)"
                    :key="note.uuid"
                    class="rounded-xl border bg-muted/40 p-3 text-sm"
                    data-test="pinned-note"
                >
                    <span class="break-words whitespace-pre-wrap">{{
                        note.body
                    }}</span>
                    <span class="block text-xs text-muted-foreground">{{
                        note.author
                    }}</span>
                </p>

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
                            :key="server.uuid + '-ResetPasswordButton'"
                            :server="server.uuid"
                            :disabled="busy || agentDown"
                        />
                        <ReinstallDialog
                            :key="server.uuid + '-ReinstallDialog'"
                            :server="server.uuid"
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
                            :key="server.uuid + '-HostnameDialog'"
                            :server="server.uuid"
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
                            <StatusBadge
                                v-else-if="cardDrift"
                                class="ml-2 align-middle"
                                tone="warning"
                                label="Network card differs"
                            />
                        </h2>
                        <div
                            v-if="active || offerAntiSpoofing"
                            class="flex flex-wrap gap-2"
                        >
                            <AntiSpoofingButton
                                :key="server.uuid + '-AntiSpoofingButton'"
                                v-if="offerAntiSpoofing"
                                :server="server.uuid"
                                :addresses="
                                    server.addresses.map(
                                        (address) => address.address,
                                    )
                                "
                                :disabled="busy"
                            />
                            <ReapplyAddressesButton
                                :key="server.uuid + '-ReapplyAddressesButton'"
                                v-if="active"
                                :server="server.uuid"
                                :disabled="
                                    vmBlocked || server.addresses.length === 0
                                "
                            />
                            <AddressesDialog
                                :key="server.uuid + '-AddressesDialog'"
                                v-if="active"
                                ref="addressesDialog"
                                :server="server.uuid"
                                :addresses="server.addresses"
                                :pools="addressPools"
                                :refused="refusedPools"
                                :firewall-note="server.firewall_note"
                                :guest="
                                    vmStopped
                                        ? 'stopped'
                                        : agentDown
                                          ? 'silent'
                                          : null
                                "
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
                            :key="server.uuid + ':' + address.address"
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
                                        :href="poolUrl(address)"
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
                                    v-if="canEditRdns(address)"
                                    :server="server.uuid"
                                    :address="address.address"
                                    :ptr="address.ptr"
                                />
                                <RemoveAddressButton
                                    v-if="!address.primary"
                                    :server="server.uuid"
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
                    <Notice
                        v-if="server.addresses.length === 0 && active"
                        tone="warning"
                        data-test="no-address"
                    >
                        {{
                            $t(
                                'Without an address the network inside the server does not work, and the firewall lets none of its traffic through. Add one from a pool of the location.',
                            )
                        }}
                        <ul
                            v-if="addressPools.length === 0"
                            class="mt-2 flex list-disc flex-col gap-1 pl-4"
                        >
                            <li v-for="pool in refusedPools" :key="pool.label">
                                {{ pool.label }}: {{ pool.reason }}
                            </li>
                            <li v-if="!refusedPools?.length">
                                {{ $t('The location has no IP pool.') }}
                            </li>
                        </ul>
                    </Notice>
                    <p
                        v-if="applyingAddresses"
                        class="text-sm text-muted-foreground"
                        role="status"
                        data-test="applying-addresses"
                    >
                        {{
                            $t(
                                'The addresses are being applied: firewall first, then inside the server. The task list shows each step.',
                            )
                        }}
                    </p>
                </section>

                <ObservedAddressesCard
                    v-if="active"
                    :key="server.uuid + '-ObservedAddressesCard'"
                    :observed="observed"
                    :can-assign="!vmBlocked"
                    @assign="addressesDialog?.openDialog($event)"
                />

                <div class="grid gap-4 lg:grid-cols-3">
                    <section class="flex flex-col gap-3 rounded-xl border p-4">
                        <div class="flex items-center justify-between gap-2">
                            <h2 class="font-medium">{{ $t('Resources') }}</h2>
                            <ResourcesDialog
                                :key="server.uuid + '-ResourcesDialog'"
                                v-if="active"
                                :server="server.uuid"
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
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        @click="hidePassword"
                                        >{{ $t('Hide password') }}</Button
                                    >
                                </dd>
                                <dd
                                    v-else-if="server.has_password"
                                    class="flex flex-col items-start gap-1"
                                >
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        :disabled="revealing"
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
                                    <span
                                        v-if="server.password_unverified"
                                        class="text-xs text-muted-foreground"
                                        >{{
                                            $t(
                                                'Entered when the VM was adopted, not checked.',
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
                                        :href="clusterUrl"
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
                                    {{ formatDateTime(server.created_at) }}
                                </dd>
                            </div>
                        </dl>
                        <!-- Moving to another node, cluster or location (docs/adr/0037). -->
                        <MoveHistory
                            :key="server.uuid + '-MoveHistory'"
                            v-if="moveOptions.moves.length"
                            :moves="moveOptions.moves"
                            :server="server.uuid"
                            :disabled="busy"
                        />
                    </section>
                </div>

                <!-- Live figures from Proxmox while its VM exists (docs/adr/0036). -->
                <ServerStatsCards
                    :disk-mib="server.disk_mib"
                    v-if="
                        ['active', 'suspended'].includes(server.status) &&
                        !vmAway
                    "
                    :server-uuid="server.uuid"
                    :port-speed-mbps="
                        server.throttled_mbps ?? server.port_speed_mbps
                    "
                />

                <UsageSection
                    :key="server.uuid + '-UsageSection'"
                    v-if="['active', 'suspended'].includes(server.status)"
                    :usage="usage"
                    :exempt="server.usage_exempt"
                    :server="server.uuid"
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
                        :action="active ? checkAgain : undefined"
                        :processing="verifying"
                        :disabled="vmBlocked"
                    />

                    <ServerScripts
                        :key="server.uuid + '-ServerScripts'"
                        v-if="scripts.length || scriptRuns.length"
                        :server-uuid="server.uuid"
                        :hostname="server.hostname"
                        :scripts="scripts"
                        :runs="scriptRuns"
                        :disabled="!active || vmBlocked || agentDown"
                    />

                    <!-- Only the billing system's reinstalls are limited (docs/adr/0045). -->
                    <ReinstallLimitSection
                        :key="server.uuid + '-ReinstallLimitSection'"
                        v-if="hasReinstallLimit"
                        :limit="reinstallLimit"
                        :server="server.uuid"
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
                                :key="server.uuid + '-MoveDialog'"
                                :server="server.uuid"
                                :options="moveOptions"
                                :hostname="server.hostname"
                                :disabled="vmBlocked"
                            />
                            <DiskMoveDialog
                                :key="server.uuid + '-DiskMoveDialog'"
                                v-if="server.guest_type !== 'lxc'"
                                :server="server.uuid"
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
                            :key="server.uuid + '-suspend'"
                            v-if="active"
                            :paused="server.suspends_paused"
                            :server="server.uuid"
                            :disabled="vmBlocked"
                        />
                        <!-- Suspended by the panel itself: an administrator may make it theirs (docs/adr/0039 §8). -->
                        <SuspendDialog
                            :key="server.uuid + '-take-over'"
                            v-if="
                                server.status === 'suspended' &&
                                server.suspension_cause
                            "
                            take-over
                            :server="server.uuid"
                            :disabled="busy"
                        />
                        <UnsuspendDialog
                            :key="server.uuid + '-UnsuspendDialog'"
                            v-if="server.status === 'suspended'"
                            :server="server.uuid"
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
                        <ServerConfirmation
                            :server="server.uuid"
                            operation="terminate"
                            :node-lost="server.node_lost"
                            :disabled="busy"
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
                    :key="server.uuid + '-AppList'"
                    :apps="apps"
                    :options="appOptions"
                    :unavailable="unavailableApps"
                    :server="server.uuid"
                    :disabled="!active || agentDown"
                    :revealed="revealedAppOutputs"
                />

                <section
                    v-if="entitlements.length || entitlementOptions.length"
                    class="flex flex-col gap-4"
                >
                    <Heading variant="small" title="Paid apps" />
                    <AppEntitlementList
                        :key="server.uuid + '-AppEntitlementList'"
                        :entitlements="entitlements"
                        :options="entitlementOptions"
                        :server="server.uuid"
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
                        <ServerConfirmation
                            v-if="server.is_test && active"
                            :server="server.uuid"
                            operation="trial-reset"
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
                :key="server.uuid + '-SshKeysSection'"
                v-else-if="tab === 'ssh-keys'"
                :server="server.uuid"
                :ssh-keys="sshKeys"
                :changing="changingSshKeys"
                :disabled="vmBlocked || agentDown"
            />

            <div v-else-if="tab === 'snapshots'" class="flex flex-col gap-4">
                <SnapshotsSection
                    :key="server.uuid + '-SnapshotsSection'"
                    v-if="server.status !== 'terminated'"
                    :server="server.uuid"
                    :hostname="server.hostname"
                    :snapshots="snapshots"
                    :busy="snapshotBusy"
                    :disabled="vmBlocked || backupBusy"
                />
                <BackupsSection
                    :key="server.uuid + '-BackupsSection'"
                    :server="server.uuid"
                    :hostname="server.hostname"
                    :backups="backups"
                    :busy="backupBusy"
                    :disabled="vmBlocked || snapshotBusy"
                    :terminated="server.status === 'terminated'"
                />
            </div>

            <ServerLimitsSection
                v-else-if="tab === 'limits' && limits"
                :key="server.uuid + '-ServerLimitsSection'"
                :server="server.uuid"
                :limits="limits"
                :disabled="vmBlocked || !active"
            />
            <InternalNotes
                v-else-if="tab === 'notes' && notes"
                :key="server.uuid + '-InternalNotes'"
                subject="server"
                :uuid="server.uuid"
                :notes="notes"
            />
            <template v-else-if="tab === 'tasks'">
                <TaskList :tasks="tasks" />
                <Link
                    v-if="tasks.length >= 25"
                    :href="screenLinks.allServerTasks(server.uuid)"
                    class="w-fit text-sm underline underline-offset-4"
                    >{{ $t('All tasks of this server') }}</Link
                >
            </template>
        </div>
    </div>
</template>
