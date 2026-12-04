<script setup lang="ts">
import { Head, router, setLayoutProps, useForm } from '@inertiajs/vue3';
import { Pencil, RefreshCw, ShieldCheck } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { TabsContent, TabsList, TabsRoot, TabsTrigger } from 'reka-ui';
import { computed, ref } from 'vue';
import ClusterFormDialog from '@/components/admin/ClusterFormDialog.vue';
import ClusterHaSection from '@/components/admin/ClusterHaSection.vue';
import IncomingMovesSection from '@/components/admin/IncomingMovesSection.vue';
import PermissionList from '@/components/admin/PermissionList.vue';
import ConfirmDelete from '@/components/admin/ConfirmDelete.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import HealthProblems from '@/components/admin/HealthProblems.vue';
import NodeDisksTable from '@/components/admin/NodeDisksTable.vue';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { useClusterSync } from '@/composables/useClusterSync';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useDateTime } from '@/composables/useDateTime';
import { formatBytes, formatPercent, percentage } from '@/lib/format';
import { optionalNumber } from '@/lib/forms';
import { usePendingVisit } from '@/lib/pendingVisit';
import type { OptionalNumber } from '@/lib/forms';
import { healthLabel, healthTone } from '@/lib/storageHealth';
import { destroy, index, permissions, show } from '@/routes/admin/clusters';
import {
    destroy as destroyNode,
    update as updateNode,
} from '@/routes/admin/nodes';
import { update as updateStorage } from '@/routes/admin/storages';
import type {
    Cluster,
    ClusterHaSnapshot,
    LocationOption,
    Node,
    NodeStatus,
    PermissionCheck,
    Storage,
} from '@/types/admin';

const props = defineProps<{
    cluster: Cluster;
    ha: ClusterHaSnapshot | null;
    haSyncError: string | null;
    locations: LocationOption[];
    nodes: Node[];
    templates: { vmid: number; name: string | null; node: string }[];
    permissionCheck: PermissionCheck | null;
    /** The check of the incoming move token (docs/adr/0037 §5). */
    incomingPermissionCheck: PermissionCheck | null;
}>();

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

const toggleStorage = (storage: Storage, value: boolean | 'indeterminate') => {
    router.visit(updateStorage(storage.id), {
        data: { use_for_servers: value === true },
        preserveScroll: true,
    });
};
// Backups go to the ticked storage with the most free room the server's node reaches (docs/adr/0051 §4).
const toggleBackups = (storage: Storage, value: boolean | 'indeterminate') => {
    router.visit(updateStorage(storage.id), {
        data: { use_for_backups: value === true },
        preserveScroll: true,
    });
};

// Node placement settings
const nodeDialogOpen = ref(false);
const editingNode = ref<Node | null>(null);
const nodeForm = useForm({
    is_maintenance: false,
    lxc_provisioning_enabled: false,
    cpu_overcommit: 4,
    memory_overcommit: 1,
    disk_overcommit: 1,
    max_servers: '' as OptionalNumber,
    api_host: '',
});

const editNode = (node: Node) => {
    editingNode.value = node;
    nodeForm.clearErrors();
    nodeForm.defaults({
        is_maintenance: node.is_maintenance,
        lxc_provisioning_enabled: node.lxc_provisioning_enabled,
        cpu_overcommit: node.cpu_overcommit,
        memory_overcommit: node.memory_overcommit,
        disk_overcommit: node.disk_overcommit,
        max_servers: node.max_servers ?? '',
        api_host: node.api_host ?? '',
    });
    nodeForm.reset();
    nodeDialogOpen.value = true;
};

const submitNode = () => {
    if (!editingNode.value) {
        return;
    }

    nodeForm
        .transform((data) => ({
            ...data,
            max_servers: optionalNumber(data.max_servers),
            api_host: data.api_host.trim() || null,
        }))
        .submit(updateNode(editingNode.value.uuid), {
            preserveScroll: true,
            onSuccess: () => (nodeDialogOpen.value = false),
        });
};

// Ceph's own health words in plain ones (English keys); the raw value stays in the title.
const cephLabel = (health: string) =>
    ({
        HEALTH_OK: 'Healthy',
        HEALTH_WARN: 'Warning',
        HEALTH_ERR: 'Error',
    })[health] ?? health;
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
                <Button variant="outline" @click="editOpen = true">
                    <Pencil class="h-4 w-4" />
                    {{ $t('Edit') }}
                </Button>
                <ConfirmDelete
                    with-label
                    :action="destroy(cluster.uuid)"
                    :name="cluster.name"
                    description="The cluster is only removed from the panel. Nothing is changed on Proxmox."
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
                        {{ $t('Storage health') }}
                    </dt>
                    <dd>
                        <StatusBadge
                            :tone="healthTone[cluster.storage_health]"
                            :label="healthLabel[cluster.storage_health]"
                        />
                    </dd>
                </div>
            </dl>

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
                                {{ node.name }}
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
                            <!-- Only nodes Proxmox no longer reports (docs/adr/0057). -->
                            <ConfirmDelete
                                v-if="node.status === 'unknown'"
                                :action="destroyNode(node.uuid)"
                                :name="node.name"
                                description="Proxmox no longer reports this node. It is only removed from the panel, with its storages and bridges; nothing is changed on Proxmox. It comes back if Proxmox reports it again."
                            />
                        </div>
                    </div>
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
                                    >× {{ node.cpu_overcommit }}</span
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
                                    >× {{ node.memory_overcommit }}</span
                                >
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{ $t('Disk over-commit') }}
                            </dt>
                            <dd>× {{ node.disk_overcommit }}</dd>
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
                                        {{ $t('Health') }}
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
                                            class="ml-1"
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
                                            class="text-muted-foreground"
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
                                    </td>
                                    <td class="px-3 py-2">
                                        <div
                                            class="flex flex-wrap items-center gap-1"
                                        >
                                            <StatusBadge
                                                :tone="
                                                    healthTone[storage.health]
                                                "
                                                :label="
                                                    healthLabel[storage.health]
                                                "
                                            />
                                            <span
                                                v-if="storage.pool_state"
                                                class="font-mono text-xs text-muted-foreground"
                                                >{{ storage.pool_state }}</span
                                            >
                                        </div>
                                        <HealthProblems
                                            :problems="storage.health_problems"
                                        />
                                    </td>
                                    <td class="px-3 py-2">
                                        <Checkbox
                                            v-if="storage.supports_vm_disks"
                                            :model-value="
                                                storage.use_for_servers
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
                                    </td>
                                </tr>
                                <tr v-if="node.storages.length === 0">
                                    <td
                                        colspan="7"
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
                            </tr>
                            <tr v-if="templates.length === 0">
                                <td
                                    colspan="3"
                                    class="px-4 py-6 text-center text-muted-foreground"
                                >
                                    {{ $t('No VM templates found.') }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </TabsContent>
    </TabsRoot>

    <ClusterFormDialog
        v-model:open="editOpen"
        :cluster="cluster"
        :locations="locations"
    />

    <FormDialog
        v-model:open="nodeDialogOpen"
        title="Placement settings"
        description="Over-commit ratios decide how much of a node's capacity new servers may book."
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
        <div class="grid gap-4 sm:grid-cols-3">
            <FormField
                label="CPU over-commit"
                for="cpu_overcommit"
                :error="nodeForm.errors.cpu_overcommit"
            >
                <Input
                    id="cpu_overcommit"
                    v-model.number="nodeForm.cpu_overcommit"
                    type="number"
                    step="0.1"
                    min="0.1"
                    required
                />
            </FormField>
            <FormField
                label="Memory over-commit"
                for="memory_overcommit"
                :error="nodeForm.errors.memory_overcommit"
            >
                <Input
                    id="memory_overcommit"
                    v-model.number="nodeForm.memory_overcommit"
                    type="number"
                    step="0.1"
                    min="0.1"
                    required
                />
            </FormField>
            <FormField
                label="Disk over-commit"
                for="disk_overcommit"
                :error="nodeForm.errors.disk_overcommit"
            >
                <Input
                    id="disk_overcommit"
                    v-model.number="nodeForm.disk_overcommit"
                    type="number"
                    step="0.1"
                    min="0.1"
                    required
                />
            </FormField>
        </div>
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
