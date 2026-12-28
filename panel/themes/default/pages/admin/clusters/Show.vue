<script setup lang="ts">
import BackupDestination from '@/components/admin/BackupDestination.vue';
import { useFormatters, overview } from '@proxmotion/theme-sdk';
import {
    screenLinks,
    usePermissions,
    type ClusterDetailsProps,
    useClusterDetails,
    infrastructureRemoval,
} from '@proxmotion/theme-sdk';

import { Head, Link } from '@inertiajs/vue3';
import { Copy, Gauge, Pencil, RefreshCw, ShieldCheck } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { TabsContent, TabsList, TabsRoot, TabsTrigger } from 'reka-ui';
import ClusterFormDialog from '@/components/admin/ClusterFormDialog.vue';
import ClusterHaSection from '@/components/admin/ClusterHaSection.vue';
import IncomingMovesSection from '@/components/admin/IncomingMovesSection.vue';
import PermissionList from '@/components/admin/PermissionList.vue';
import DeletePrompt from '@/components/admin/DeletePrompt.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import HealthProblems from '@/components/admin/HealthProblems.vue';
import InternalNotes from '@/components/admin/InternalNotes.vue';
import NodeDisksTable from '@/components/admin/NodeDisksTable.vue';
import OvercommitFields from '@/components/admin/OvercommitFields.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import LiveIndicator from '@/components/admin/dashboard/LiveIndicator.vue';
import NodeHealthTable from '@/components/admin/dashboard/NodeHealthTable.vue';
import ResourceCharts from '@/components/admin/dashboard/ResourceCharts.vue';
import ScopeBar from '@/components/admin/dashboard/ScopeBar.vue';

const props = defineProps<ClusterDetailsProps>();
const { can } = usePermissions();
const {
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
    copyForm,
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
    nodeForm,
    editNode,
    submitNode,
    overcommitOpen,
    overcommitForm,
    editOvercommit,
    submitOvercommit,
    clusterOvercommitCapacity,
    cephLabel,
} = useClusterDetails(props);
const { formatBytes, formatPercent, percentage } = useFormatters();
const { nodeCapacity, toPercent, healthTone, storageView } = overview;
const removeCluster = infrastructureRemoval.cluster;
const removeNode = infrastructureRemoval.node;
</script>

<template>
    <Head :title="cluster.name" />

    <TabsRoot default-value="overview" class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="flex flex-col gap-2">
                <Heading
                    :title="cluster.name"
                    description="Nodes, storages, bridges and templates are read from Proxmox every five minutes."
                />
            </div>
            <div class="flex flex-wrap gap-2">
                <Button v-if="can('nodes.view')" variant="outline" as-child>
                    <Link :href="screenLinks.san(cluster.uuid)">{{
                        $t('SAN storage')
                    }}</Link>
                </Button>
                <Button v-if="can('nodes.view')" variant="outline" as-child>
                    <Link :href="screenLinks.networkStorages(cluster.uuid)">{{
                        $t('Network storage')
                    }}</Link>
                </Button>
                <Button
                    variant="outline"
                    :disabled="syncing"
                    @click="startSync"
                >
                    <RefreshCw
                        class="h-4 w-4"
                        :class="{ 'animate-spin': syncing }"
                    />
                    {{ $t('Sync now') }}
                </Button>
                <Button
                    variant="outline"
                    data-test="cluster-overcommit"
                    @click="editOvercommit"
                >
                    <Gauge class="h-4 w-4" />
                    {{ $t('Over-commit') }}
                </Button>
                <Button variant="outline" @click="editOpen = true">
                    <Pencil class="h-4 w-4" />
                    {{ $t('Edit') }}
                </Button>
                <DeletePrompt
                    with-label
                    :submit="(finish) => removeCluster(cluster.uuid, finish)"
                    :name="cluster.name"
                    description="The cluster is removed from the panel with all its nodes. Nothing is changed on Proxmox. Deleted servers keep it as history; their backups are no longer listed."
                />
            </div>
        </div>

        <Notice v-if="cluster.last_sync_error" tone="danger">
            <div class="font-medium">{{ $t('The last sync failed') }}</div>
            <div class="break-all">{{ cluster.last_sync_error }}</div>
        </Notice>

        <TabsList
            v-if="cluster.type === 'cluster'"
            :aria-label="$t('Cluster')"
            class="flex gap-4 border-b"
        >
            <TabsTrigger
                value="overview"
                class="border-b-2 border-transparent px-1 py-2 text-sm data-[state=active]:border-primary"
            >
                {{ $t('Overview') }}
            </TabsTrigger>
            <TabsTrigger
                value="ha"
                class="border-b-2 border-transparent px-1 py-2 text-sm data-[state=active]:border-primary"
            >
                {{ $t('High Availability') }}
            </TabsTrigger>
        </TabsList>

        <TabsContent v-if="cluster.type === 'cluster'" value="ha">
            <ClusterHaSection
                :snapshot="ha"
                :sync-error="haSyncError"
                :cluster-sync-failed="Boolean(cluster.last_sync_error)"
            />
        </TabsContent>

        <TabsContent value="overview" class="flex flex-col gap-6">
            <Notice v-if="cluster.firewall_problem">
                <div class="flex flex-col gap-1">
                    <div class="font-medium">
                        {{ $t('Anti-spoofing does not work on this cluster') }}
                    </div>
                    <div>{{ $t(cluster.firewall_problem) }}</div>
                    <div>
                        {{
                            $t(
                                'No new servers are placed here until it is fixed. In Proxmox, open Datacenter → Firewall → Options and turn on Firewall and ebtables, then sync. Check the input policy first: with DROP, allow the API (8006) and SSH to the nodes.',
                            )
                        }}
                    </div>
                </div>
            </Notice>

            <dl
                class="grid gap-4 rounded-xl border p-4 text-sm sm:grid-cols-2 lg:grid-cols-4"
            >
                <div>
                    <dt class="text-muted-foreground">{{ $t('Location') }}</dt>
                    <dd class="font-medium">{{ cluster.location.name }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ $t('Type') }}</dt>
                    <dd class="font-medium">
                        <template v-if="cluster.type === 'cluster'">
                            {{ $t('Cluster') }} ({{
                                cluster.proxmox_cluster_name
                            }})
                        </template>
                        <template v-else-if="cluster.type">{{
                            $t('Standalone node')
                        }}</template>
                        <template v-else>—</template>
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ $t('Proxmox VE') }}
                    </dt>
                    <dd class="font-medium">
                        {{ cluster.pve_version ?? '—' }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ $t('Last sync') }}</dt>
                    <dd class="font-medium">
                        {{ formatDateTime(cluster.last_synced_at) }}
                    </dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-muted-foreground">{{ $t('API hosts') }}</dt>
                    <dd class="font-mono text-xs">
                        {{
                            cluster.hosts
                                .map((host) => `${host}:${cluster.port}`)
                                .join(', ')
                        }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ $t('API token ID') }}
                    </dt>
                    <dd class="font-mono text-xs">{{ cluster.token_id }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ $t('TLS') }}</dt>
                    <dd>
                        <StatusBadge
                            :tone="cluster.verify_tls ? 'success' : 'warning'"
                            :label="
                                cluster.verify_tls ? 'Verified' : 'Not verified'
                            "
                        />
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ $t('Resource pool') }}
                    </dt>
                    <dd class="font-mono text-xs">
                        {{ cluster.resource_pool ?? '/vms' }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ $t('Storage warnings') }}
                    </dt>
                    <dd>
                        <span
                            v-if="
                                storageSummary.problems.length +
                                    storageSummary.unavailable.length +
                                    storageSummary.full.length ===
                                0
                            "
                            class="text-muted-foreground"
                            data-test="storage-summary-none"
                            >{{ $t('None') }}</span
                        >
                        <p
                            v-if="storageSummary.problems.length > 0"
                            class="mt-1 text-xs text-muted-foreground"
                            data-test="storage-summary-problems"
                        >
                            {{
                                $t('Needs attention: :names', {
                                    names: storageSummary.problems.join(', '),
                                })
                            }}
                        </p>
                        <p
                            v-if="storageSummary.unavailable.length > 0"
                            class="mt-1 text-xs text-status-danger-text"
                            data-test="storage-summary-unavailable"
                        >
                            {{
                                $t('Unavailable: :names', {
                                    names: storageSummary.unavailable.join(
                                        ', ',
                                    ),
                                })
                            }}
                        </p>
                        <p
                            v-if="storageSummary.full.length > 0"
                            class="mt-1 text-xs text-status-warning-text"
                            data-test="storage-summary-full"
                        >
                            {{
                                $t('Nearly full: :names', {
                                    names: storageSummary.full.join(', '),
                                })
                            }}
                        </p>
                    </dd>
                </div>
            </dl>

            <section
                v-if="live.nodes.length > 0"
                class="flex flex-col gap-4"
                data-test="cluster-live"
            >
                <div
                    class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between"
                >
                    <Heading
                        variant="small"
                        title="Live figures"
                        description="What the nodes are doing now, read at the interval of Panel settings → Monitoring."
                    />
                    <LiveIndicator
                        :collected-at="live.collected_at"
                        :interval-seconds="refreshSeconds"
                        :reloading="reloading"
                        @refresh="reload"
                    />
                </div>
                <NodeHealthTable :nodes="live.nodes" :thresholds="thresholds" />
                <ScopeBar :range="range" @update:range="showRange" />
                <ResourceCharts :history="history" :range="range" />
            </section>

            <section
                v-if="cluster.ceph_health"
                class="flex flex-col gap-2 rounded-xl border p-4 text-sm"
                data-test="ceph-health"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-medium">{{ $t('Ceph') }}</span>
                    <StatusBadge
                        :tone="
                            cluster.ceph_health === 'HEALTH_OK'
                                ? 'success'
                                : cluster.ceph_health === 'HEALTH_ERR'
                                  ? 'danger'
                                  : 'warning'
                        "
                        :label="cephLabel(cluster.ceph_health)"
                        :title="cluster.ceph_health"
                    />
                    <Link
                        v-if="can('nodes.view')"
                        :href="screenLinks.ceph(cluster.uuid)"
                        class="underline underline-offset-4"
                        >{{ $t('OSDs, pools and services') }}</Link
                    >
                </div>
                <ul
                    v-if="cluster.ceph_checks.length > 0"
                    class="flex flex-col gap-0.5 text-xs"
                >
                    <li
                        v-for="(check, index) in cluster.ceph_checks"
                        :key="index"
                        :class="
                            check.severity === 'HEALTH_ERR'
                                ? 'text-status-danger-text'
                                : 'text-status-warning-text'
                        "
                    >
                        {{ check.message }}
                    </li>
                </ul>
            </section>

            <section class="flex flex-col gap-4">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        variant="small"
                        title="API token permissions"
                        description="Checks on Proxmox whether the token has every privilege the panel needs."
                    />
                    <Button
                        variant="outline"
                        :disabled="pending !== null"
                        @click="checkPermissions"
                    >
                        <Spinner v-if="busy('permissions')" />
                        <ShieldCheck v-else class="h-4 w-4" />
                        {{ $t('Check permissions') }}
                    </Button>
                </div>
                <PermissionList
                    v-if="permissionCheck"
                    :entries="permissionCheck"
                />
            </section>

            <IncomingMovesSection
                :cluster="cluster"
                :permission-check="incomingPermissionCheck"
            />

            <section class="flex flex-col gap-4">
                <Heading variant="small" title="Nodes" />

                <p
                    v-if="nodes.length === 0"
                    class="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground"
                >
                    {{
                        $t(
                            'No nodes yet. They appear after the first successful sync.',
                        )
                    }}
                </p>

                <article
                    v-for="node in nodes"
                    :key="node.uuid"
                    class="flex flex-col gap-4 rounded-xl border p-4"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-3"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <h3 class="font-mono text-base font-semibold">
                                <Link
                                    :href="screenLinks.showNode(node.uuid)"
                                    class="hover:underline"
                                    >{{ node.name }}</Link
                                >
                            </h3>
                            <StatusBadge
                                :tone="statusTone[node.status]"
                                :label="statusLabel[node.status]"
                            />
                            <StatusBadge
                                v-if="node.is_maintenance"
                                tone="warning"
                                label="Maintenance"
                            />
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <Button
                                variant="outline"
                                size="sm"
                                @click="editNode(node)"
                            >
                                <Pencil class="h-4 w-4" />
                                {{ $t('Placement settings') }}
                            </Button>
                            <!-- Offline nodes and ones Proxmox no longer reports (docs/adr/0057). -->
                            <DeletePrompt
                                v-if="node.status !== 'online'"
                                with-label
                                :submit="(finish) => removeNode(node, finish)"
                                :name="node.name"
                                description="The node is only removed from the panel, with its storages and bridges; nothing is changed on Proxmox. Its history stays, and it comes back once Proxmox reports it online again."
                            />
                        </div>
                    </div>
                    <Notice v-if="node.status === 'offline'">
                        {{
                            $t(
                                'This node is offline. Its servers cannot be reached. If it is gone for good, remove it from the panel once no servers are left on it.',
                            )
                        }}
                    </Notice>
                    <Notice v-if="node.status === 'unknown'">
                        {{
                            $t(
                                'Proxmox no longer reports this node, e.g. because it was removed from the cluster. Its storages and bridges are not used. Once no servers are left on it, remove it from the panel.',
                            )
                        }}
                    </Notice>

                    <dl
                        class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4"
                    >
                        <div>
                            <dt class="text-muted-foreground">
                                {{ $t('CPU cores') }}
                            </dt>
                            <dd>
                                {{ node.cpu_cores ?? '—' }}
                                <span class="text-muted-foreground"
                                    >·
                                    {{ toPercent(node.cpu_overcommit) }} %</span
                                >
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{ $t('Memory') }}
                            </dt>
                            <dd>
                                {{ formatBytes(node.memory_bytes) }}
                                <span class="text-muted-foreground"
                                    >·
                                    {{ toPercent(node.memory_overcommit) }}
                                    %</span
                                >
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{ $t('Disk over-commit') }}
                            </dt>
                            <dd>{{ toPercent(node.disk_overcommit) }} %</dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{ $t('Max servers') }}
                            </dt>
                            <dd>{{ node.max_servers ?? $t('No limit') }}</dd>
                        </div>
                    </dl>

                    <div class="overflow-x-auto rounded-lg border">
                        <table class="w-full text-sm">
                            <thead
                                class="bg-muted/50 text-left text-muted-foreground"
                            >
                                <tr>
                                    <th class="px-3 py-2 font-medium">
                                        {{ $t('Storage') }}
                                    </th>
                                    <th class="px-3 py-2 font-medium">
                                        {{ $t('Type') }}
                                    </th>
                                    <th class="px-3 py-2 font-medium">
                                        {{ $t('Content') }}
                                    </th>
                                    <th class="px-3 py-2 font-medium">
                                        {{ $t('Usage') }}
                                    </th>
                                    <th class="px-3 py-2 font-medium">
                                        {{ $t('Use for servers') }}
                                    </th>
                                    <th class="px-3 py-2 font-medium">
                                        {{ $t('Use for backups') }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="storage in node.storages"
                                    :key="storage.id"
                                    class="border-t"
                                    :class="{
                                        'opacity-50': !storage.is_available,
                                    }"
                                >
                                    <td class="px-3 py-2 font-mono text-xs">
                                        {{ storage.name }}
                                        <StatusBadge
                                            v-if="storage.is_shared"
                                            tone="neutral"
                                            label="Shared"
                                            class="ml-1"
                                        />
                                        <StatusBadge
                                            v-if="!storage.is_available"
                                            tone="danger"
                                            label="Unavailable"
                                            :title="
                                                $t(
                                                    'Proxmox reports this storage as not available.',
                                                )
                                            "
                                            class="ml-1"
                                        />
                                        <!-- Only a ZFS pool or Ceph has a state Proxmox reports (docs/adr/0047). -->
                                        <StatusBadge
                                            v-if="storage.pool_state"
                                            :tone="
                                                healthTone[
                                                    storageView(storage).health
                                                ]
                                            "
                                            :label="storage.pool_state"
                                            :title="
                                                $t(
                                                    'State of its ZFS pool or of Ceph',
                                                )
                                            "
                                            class="ml-1"
                                        />
                                        <HealthProblems
                                            :problems="
                                                storageView(storage).problems
                                            "
                                        />
                                    </td>
                                    <td class="px-3 py-2">
                                        {{ storage.type }}
                                    </td>
                                    <td
                                        class="px-3 py-2 text-xs text-muted-foreground"
                                    >
                                        {{ storage.content.join(', ') }}
                                    </td>
                                    <td class="px-3 py-2 whitespace-nowrap">
                                        {{ formatBytes(storage.used_bytes) }} /
                                        {{ formatBytes(storage.total_bytes) }}
                                        <span
                                            v-if="
                                                percentage(
                                                    storage.used_bytes,
                                                    storage.total_bytes,
                                                ) !== null
                                            "
                                            :class="
                                                spaceTone(storage) ??
                                                'text-muted-foreground'
                                            "
                                        >
                                            ({{
                                                formatPercent(
                                                    percentage(
                                                        storage.used_bytes,
                                                        storage.total_bytes,
                                                    ) ?? 0,
                                                )
                                            }})
                                        </span>
                                        <div
                                            v-if="
                                                storage.metadata_total_bytes !==
                                                null
                                            "
                                            class="text-xs text-muted-foreground"
                                        >
                                            {{
                                                $t('Metadata: :used / :total', {
                                                    used: formatBytes(
                                                        storage.metadata_used_bytes,
                                                    ),
                                                    total: formatBytes(
                                                        storage.metadata_total_bytes,
                                                    ),
                                                })
                                            }}
                                        </div>
                                        <HealthProblems
                                            :problems="spaceProblems(storage)"
                                        />
                                    </td>
                                    <td class="px-3 py-2">
                                        <Checkbox
                                            v-if="storage.supports_vm_disks"
                                            :model-value="
                                                storage.use_for_servers
                                            "
                                            :disabled="
                                                !storage.is_available &&
                                                !storage.use_for_servers
                                            "
                                            :title="
                                                storage.is_available
                                                    ? undefined
                                                    : $t(
                                                          'Proxmox reports this storage as not available.',
                                                      )
                                            "
                                            :aria-label="
                                                $t(
                                                    'Use :name for server disks',
                                                    {
                                                        name: storage.name,
                                                    },
                                                )
                                            "
                                            @update:model-value="
                                                (value) =>
                                                    toggleStorage(
                                                        storage,
                                                        value,
                                                    )
                                            "
                                        />
                                        <span
                                            v-else
                                            class="text-xs text-muted-foreground"
                                        >
                                            {{ $t('No VM disks') }}
                                        </span>
                                    </td>
                                    <td class="px-3 py-2">
                                        <Checkbox
                                            v-if="storage.supports_backups"
                                            :model-value="
                                                storage.use_for_backups
                                            "
                                            :disabled="
                                                !storage.is_available &&
                                                !storage.use_for_backups
                                            "
                                            :title="
                                                storage.is_available
                                                    ? undefined
                                                    : $t(
                                                          'Proxmox reports this storage as not available.',
                                                      )
                                            "
                                            :aria-label="
                                                $t('Use :name for backups', {
                                                    name: storage.name,
                                                })
                                            "
                                            @update:model-value="
                                                (value) =>
                                                    toggleBackups(
                                                        storage,
                                                        value,
                                                    )
                                            "
                                        />
                                        <span
                                            v-else
                                            class="text-xs text-muted-foreground"
                                        >
                                            {{ $t('No backups') }}
                                        </span>
                                        <BackupDestination
                                            v-if="
                                                storage.supports_backups &&
                                                storage.manage_reader
                                            "
                                            :storage="storage.id"
                                            :pbs="storage.type === 'pbs'"
                                            :reader="storage.reader"
                                        />
                                    </td>
                                </tr>
                                <tr v-if="node.storages.length === 0">
                                    <td
                                        colspan="6"
                                        class="px-3 py-4 text-center text-muted-foreground"
                                    >
                                        {{ $t('No storages reported.') }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <NodeDisksTable
                        :disks="node.disks"
                        :error="node.disk_health_error"
                        :temperature-warning="diskTemperature.warning"
                        :temperature-critical="diskTemperature.critical"
                    />

                    <div class="flex flex-wrap gap-2 text-xs">
                        <span class="text-muted-foreground"
                            >{{ $t('Bridges') }}:</span
                        >
                        <span
                            v-for="bridge in node.bridges"
                            :key="bridge.name"
                            class="rounded-md border px-2 py-0.5 font-mono"
                            :class="{ 'opacity-50': !bridge.is_active }"
                            :title="
                                [bridge.cidr, bridge.comments]
                                    .filter(Boolean)
                                    .join(' — ')
                            "
                        >
                            {{ bridge.name }}
                            <template v-if="bridge.is_vlan_aware">
                                · VLAN</template
                            >
                        </span>
                        <span
                            v-if="node.bridges.length === 0"
                            class="text-muted-foreground"
                            >—</span
                        >
                    </div>
                </article>
            </section>

            <section class="flex flex-col gap-4">
                <Heading
                    variant="small"
                    title="VM templates"
                    description="QEMU templates found on this cluster. Map them to OS templates on the OS templates page."
                />
                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-sm">
                        <thead
                            class="bg-muted/50 text-left text-muted-foreground"
                        >
                            <tr>
                                <th class="px-4 py-2 font-medium">VMID</th>
                                <th class="px-4 py-2 font-medium">
                                    {{ $t('Name') }}
                                </th>
                                <th class="px-4 py-2 font-medium">
                                    {{ $t('Node') }}
                                </th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="template in templates"
                                :key="template.vmid"
                                class="border-t"
                            >
                                <td class="px-4 py-2 font-mono">
                                    {{ template.vmid }}
                                </td>
                                <td class="px-4 py-2">
                                    {{ template.name ?? '—' }}
                                </td>
                                <td class="px-4 py-2 font-mono text-xs">
                                    {{ template.node }}
                                </td>
                                <td class="px-4 py-2 text-right">
                                    <Button
                                        v-if="nodes.length > 1"
                                        variant="outline"
                                        size="sm"
                                        :data-test="`copy-template-${template.vmid}`"
                                        @click="openCopy(template)"
                                    >
                                        <Copy class="h-4 w-4" />
                                        {{ $t('Copy to a node') }}
                                    </Button>
                                </td>
                            </tr>
                            <tr v-if="templates.length === 0">
                                <td
                                    colspan="4"
                                    class="px-4 py-6 text-center text-muted-foreground"
                                >
                                    {{ $t('No VM templates found.') }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <template v-if="templateCopies.length > 0">
                    <Heading
                        variant="small"
                        title="Template copies"
                        description="The latest copies of templates to other nodes (Copy to a node). A finished copy appears in the list above as a template of its own node."
                    />
                    <div
                        class="overflow-x-auto rounded-xl border"
                        data-test="template-copies"
                    >
                        <table class="w-full text-sm">
                            <thead
                                class="bg-muted/50 text-left text-muted-foreground"
                            >
                                <tr>
                                    <th class="px-4 py-2 font-medium">
                                        {{ $t('Template') }}
                                    </th>
                                    <th class="px-4 py-2 font-medium">
                                        {{ $t('Source node') }}
                                    </th>
                                    <th class="px-4 py-2 font-medium">
                                        {{ $t('Target node') }}
                                    </th>
                                    <th class="px-4 py-2 font-medium">
                                        {{ $t('Status') }}
                                    </th>
                                    <th class="px-4 py-2 font-medium">
                                        {{ $t('Started') }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="copy in templateCopies"
                                    :key="copy.uuid"
                                    class="border-t align-top"
                                >
                                    <td class="px-4 py-2">
                                        <div class="font-medium">
                                            {{ copy.name ?? '—' }}
                                        </div>
                                        <div
                                            class="font-mono text-xs text-muted-foreground"
                                        >
                                            {{ copy.source_vmid }} →
                                            {{ copy.vmid ?? '—' }}
                                        </div>
                                    </td>
                                    <td class="px-4 py-2 font-mono text-xs">
                                        {{ copy.from }}
                                    </td>
                                    <td class="px-4 py-2 font-mono text-xs">
                                        {{ copy.to }}
                                        <div class="text-muted-foreground">
                                            {{ copy.storage }}
                                        </div>
                                    </td>
                                    <td class="max-w-md px-4 py-2">
                                        <StatusBadge
                                            :label="copyStatusLabel(copy)"
                                            :tone="copyStatusTone[copy.status]"
                                        />
                                        <p
                                            v-if="copy.error"
                                            class="mt-1 text-xs break-words text-destructive"
                                        >
                                            {{ copy.error }}
                                        </p>
                                    </td>
                                    <td
                                        class="px-4 py-2 whitespace-nowrap text-muted-foreground"
                                    >
                                        {{ formatDateTime(copy.created_at) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </section>
            <InternalNotes
                v-if="notes"
                :key="cluster.uuid"
                subject="cluster"
                :uuid="cluster.uuid"
                :notes="notes"
            />
        </TabsContent>
    </TabsRoot>

    <FormDialog
        v-model:open="copyOpen"
        title="Copy the template to a node"
        description="The template is cloned on its own node, moved to the chosen node's storage and made a template there, serving the same OS templates. Proxmox clones a template to another node only onto shared storage; this gives every node its own copy."
        submit-label="Copy"
        :submit-disabled="!canCopy"
        :processing="copyForm.processing"
        @submit="submitCopy"
    >
        <Notice v-if="copyErrors.copy" tone="danger">
            {{ copyErrors.copy }}
        </Notice>
        <p v-if="copying" class="text-sm">
            <span class="font-mono">{{ copying.vmid }}</span>
            {{ copying.name ?? '' }} ·
            <span class="font-mono text-xs">{{ copying.node }}</span>
        </p>
        <FormField label="Node" for="copy_node" :error="copyForm.errors.node">
            <NativeSelect
                id="copy_node"
                v-model="copyForm.node"
                :options="copyNodeOptions"
                placeholder="Choose a node"
            />
        </FormField>
        <FormField
            label="Storage"
            for="copy_storage"
            :error="copyForm.errors.storage"
            hint="A local storage of the node that takes VM disks and that Proxmox can copy the template's disks to (the same type, or LVM-thin and file storages into each other): servers' disks are cloned onto the same storage."
        >
            <NativeSelect
                id="copy_storage"
                v-model="copyForm.storage"
                :options="copyStorageOptions"
                placeholder="Choose a storage"
            />
        </FormField>
    </FormDialog>

    <ClusterFormDialog
        v-model:open="editOpen"
        :cluster="cluster"
        :locations="locations"
    />

    <FormDialog
        v-model:open="overcommitOpen"
        title="Over-commit"
        description="How much of the hardware servers may book. 100 % sells exactly what the nodes have."
        :processing="overcommitForm.processing"
        @submit="submitOvercommit"
    >
        <OvercommitFields
            v-model:cpu="overcommitForm.cpu_overcommit"
            v-model:memory="overcommitForm.memory_overcommit"
            v-model:disk="overcommitForm.disk_overcommit"
            :capacity="clusterOvercommitCapacity"
            :errors="{
                cpu: overcommitForm.errors.cpu_overcommit,
                memory: overcommitForm.errors.memory_overcommit,
                disk: overcommitForm.errors.disk_overcommit,
            }"
        />
        <Label class="flex items-start gap-3 font-normal">
            <Checkbox
                v-model="overcommitForm.apply_to_nodes"
                data-test="overcommit-apply"
            />
            <span>{{
                $t(
                    'Set it on every node of the cluster now. Otherwise only nodes the sync adds later start with it.',
                )
            }}</span>
        </Label>
    </FormDialog>

    <FormDialog
        v-model:open="nodeDialogOpen"
        title="Placement settings"
        description="Over-commit decides how much of a node's capacity new servers may book: 100 % sells exactly what it has."
        :processing="nodeForm.processing"
        @submit="submitNode"
    >
        <Label class="flex items-center gap-3 font-normal">
            <Checkbox v-model="nodeForm.is_maintenance" />
            {{ $t('Maintenance mode (no new servers are placed here)') }}
        </Label>
        <Label class="flex items-center gap-3 font-normal">
            <Checkbox v-model="nodeForm.lxc_provisioning_enabled" />
            {{ $t('Enable LXC provisioning on this node') }}
        </Label>
        <OvercommitFields
            v-if="editingNode"
            v-model:cpu="nodeForm.cpu_overcommit"
            v-model:memory="nodeForm.memory_overcommit"
            v-model:disk="nodeForm.disk_overcommit"
            :capacity="nodeCapacity(editingNode)"
            :errors="{
                cpu: nodeForm.errors.cpu_overcommit,
                memory: nodeForm.errors.memory_overcommit,
                disk: nodeForm.errors.disk_overcommit,
            }"
        />
        <FormField
            label="Max servers"
            for="max_servers"
            :error="nodeForm.errors.max_servers"
            hint="Leave empty for no limit."
        >
            <Input
                id="max_servers"
                v-model.number="nodeForm.max_servers"
                type="number"
                min="0"
            />
        </FormField>
        <FormField
            label="API address"
            for="api_host"
            :error="nodeForm.errors.api_host"
            :hint="
                editingNode?.address
                    ? trans(
                          'Servers moved in from other clusters land on the node behind this address. Empty: :address, from the cluster.',
                          { address: editingNode.address },
                      )
                    : 'Servers moved in from other clusters land on the node behind this address.'
            "
        >
            <Input
                id="api_host"
                v-model="nodeForm.api_host"
                class="font-mono"
                :placeholder="editingNode?.address ?? ''"
            />
        </FormField>
    </FormDialog>
</template>
