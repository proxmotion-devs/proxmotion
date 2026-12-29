<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    overview,
    screenLinks,
    useFormatters,
    useLocale,
    useNetworkStorages,
    usePermissions,
    type NetworkStoragesProps,
} from '@proxmotion/theme-sdk';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import DeletePrompt from '@/components/admin/DeletePrompt.vue';
import HealthProblems from '@/components/admin/HealthProblems.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Pagination from '@/components/admin/Pagination.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Clusters', href: screenLinks.clusters() },
            { title: 'Network storage', href: screenLinks.networkStorages() },
        ],
    },
});
const props = defineProps<NetworkStoragesProps>();
const { rows, form, apply, show, stateLabels, protocols, forget } =
    useNetworkStorages(props);
const { t } = useLocale();
const { healthLabel, healthTone } = overview;
const { can } = usePermissions();
const { formatBytes, formatDateTime, formatPercent } = useFormatters();
const bytes = (value: number | null) =>
    value === null ? t('Not reported') : formatBytes(value);
</script>

<template>
    <Head title="Network storage" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                title="Network storage"
                description="In Proxmox, open Datacenter → Storage → Add and choose NFS or SMB/CIFS. Every node that uses the storage must reach the server. On the cluster page, tick Use for backups or Use for servers."
            />
            <Button variant="outline" as-child>
                <Link :href="screenLinks.san()">{{ $t('SAN storage') }}</Link>
            </Button>
        </div>

        <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <div
                v-for="(value, label) in {
                    Storages: counts.all,
                    Unreachable: summary.unreachable,
                    'Total capacity': bytes(summary.total_bytes),
                    Used: bytes(summary.used_bytes),
                }"
                :key="label"
                class="rounded-lg border p-3"
            >
                <dt class="text-sm text-muted-foreground">{{ $t(label) }}</dt>
                <dd
                    class="text-xl font-semibold whitespace-nowrap tabular-nums"
                >
                    {{ value }}
                </dd>
            </div>
        </dl>
        <p class="text-sm text-muted-foreground">
            {{ $t('Capacity counts each reachable share once.') }}
        </p>

        <form class="flex flex-col gap-3" @submit.prevent="apply">
            <div
                class="flex flex-wrap gap-1"
                role="group"
                :aria-label="$t('State')"
            >
                <Button
                    v-for="(label, state) in stateLabels"
                    :key="state"
                    type="button"
                    size="sm"
                    :variant="filters.state === state ? 'default' : 'outline'"
                    :aria-pressed="filters.state === state"
                    :data-test="`state-${state}`"
                    @click="show(state)"
                >
                    {{ $t(label) }} ({{ counts[state] }})
                </Button>
            </div>
            <div class="flex flex-wrap items-end gap-3">
                <div class="grid w-full gap-1.5 sm:w-72">
                    <Label for="storage-search">{{ $t('Storage') }}</Label>
                    <Input
                        id="storage-search"
                        v-model="form.search"
                        type="search"
                        :placeholder="$t('Name, server or target')"
                    />
                </div>
                <div class="grid w-full gap-1.5 sm:w-52">
                    <Label for="storage-type">{{ $t('Type') }}</Label>
                    <select
                        id="storage-type"
                        v-model="form.type"
                        class="native-select h-9 rounded-md border px-3 text-sm"
                        @change="apply"
                    >
                        <option value="">{{ $t('Any') }}</option>
                        <option
                            v-for="(label, key) in protocols"
                            :key="key"
                            :value="key"
                        >
                            {{ $t(label) }}
                        </option>
                    </select>
                </div>
                <div
                    v-if="clusters.length > 1"
                    class="grid w-full gap-1.5 sm:w-52"
                >
                    <Label for="storage-cluster">{{ $t('Cluster') }}</Label>
                    <NativeSelect
                        id="storage-cluster"
                        v-model="form.cluster"
                        :options="[
                            { value: '', label: $t('Any') },
                            ...clusters,
                        ]"
                        @update:model-value="apply"
                    />
                </div>
                <Button type="submit" variant="outline">{{
                    $t('Search')
                }}</Button>
            </div>
        </form>
        <p
            v-if="!rows.length"
            class="rounded-lg border border-dashed p-8 text-center"
        >
            {{ $t('No network storage matches.') }}
        </p>
        <div v-else class="overflow-x-auto rounded-lg border">
            <table class="w-full text-left text-sm whitespace-nowrap">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th class="px-3 py-2">{{ $t('Storage') }}</th>
                        <th class="px-3 py-2">{{ $t('Server') }}</th>
                        <th class="px-3 py-2">{{ $t('Capacity') }}</th>
                        <th class="px-3 py-2">{{ $t('Nodes') }}</th>
                        <th class="px-3 py-2">{{ $t('Servers') }}</th>
                        <th class="px-3 py-2">{{ $t('Backups') }}</th>
                        <th class="px-3 py-2">{{ $t('Health') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="row in rows"
                        :key="row.id"
                        class="border-t align-top tabular-nums"
                    >
                        <td class="px-3 py-2">
                            <strong class="break-words whitespace-normal">
                                {{ row.name }}
                            </strong>
                            <p class="whitespace-normal">
                                <Link
                                    v-if="can('clusters.view')"
                                    :href="
                                        screenLinks.showCluster(
                                            row.cluster.uuid,
                                        )
                                    "
                                    class="hover:underline"
                                    >{{ row.cluster.name }}</Link
                                >
                                <span v-else>{{ row.cluster.name }}</span>
                            </p>
                            <p>{{ protocols[row.type] }} {{ row.version }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ row.content.join(', ') }}
                            </p>
                        </td>
                        <td class="min-w-40 px-3 py-2">
                            <p class="font-mono break-all whitespace-normal">
                                {{ row.server ?? '—' }}
                            </p>
                            <p class="font-mono break-all whitespace-normal">
                                {{ row.target ?? '—' }}
                            </p>
                            <p
                                v-for="device in row.devices"
                                :key="device.uuid"
                                class="flex flex-wrap items-center gap-1 whitespace-normal"
                            >
                                <Link
                                    :href="
                                        screenLinks.extensionDevice(
                                            device.extension_key,
                                            device.uuid,
                                        )
                                    "
                                    class="wrap-anywhere underline"
                                    >{{ device.name }}</Link
                                >
                                <StatusBadge
                                    :tone="healthTone[device.health]"
                                    :label="healthLabel[device.health]"
                                />
                            </p>
                            <p
                                v-if="row.aliases.length"
                                class="text-xs whitespace-normal text-muted-foreground"
                            >
                                {{
                                    $t('Also used as :names', {
                                        names: row.aliases.join(', '),
                                    })
                                }}
                            </p>
                        </td>
                        <td class="min-w-36 px-3 py-2">
                            <template v-if="row.total_bytes !== null">
                                {{ bytes(row.used_bytes) }} /
                                {{ bytes(row.total_bytes) }}
                                <template v-if="row.percent !== null">
                                    <div
                                        class="my-1 h-1.5 overflow-hidden rounded-full bg-muted"
                                    >
                                        <div
                                            class="h-full rounded-full bg-primary"
                                            :style="{
                                                width:
                                                    Math.min(100, row.percent) +
                                                    '%',
                                            }"
                                        />
                                    </div>
                                    {{ formatPercent(row.percent) }}
                                </template>
                            </template>
                            <span v-else>{{ $t('Not reported') }}</span>
                        </td>
                        <td class="min-w-52 px-3 py-2 whitespace-normal">
                            <p v-for="node in row.nodes" :key="node.uuid">
                                <Link
                                    :href="screenLinks.showNode(node.uuid)"
                                    class="font-medium hover:underline"
                                    >{{ node.name }}</Link
                                >
                                ·
                                <span
                                    :class="{
                                        'text-destructive':
                                            node.state === 'unreachable',
                                    }"
                                >
                                    {{
                                        node.since
                                            ? $t(node.label, {
                                                  time: formatDateTime(
                                                      node.since,
                                                  ),
                                              })
                                            : $t(node.label)
                                    }}
                                </span>
                            </p>
                        </td>
                        <td class="px-3 py-2">
                            <Link
                                v-if="row.server_uuid"
                                :href="screenLinks.showServer(row.server_uuid)"
                                class="underline"
                                >{{ row.servers }}</Link
                            >
                            <span v-else>{{ row.servers }}</span>
                        </td>
                        <td class="px-3 py-2">
                            <Link
                                v-if="row.backup_server_uuid"
                                :href="
                                    screenLinks.serverBackups(
                                        row.backup_server_uuid,
                                    )
                                "
                                class="underline"
                                >{{ row.backups }}</Link
                            >
                            <span v-else>{{ row.backups }}</span>
                        </td>
                        <td class="min-w-40 px-3 py-2 whitespace-normal">
                            <span v-if="!row.is_present">
                                {{ $t('Missing') }}
                            </span>
                            <span v-else-if="row.disabled">
                                {{ $t('Disabled') }}
                            </span>
                            <StatusBadge
                                v-else
                                :tone="healthTone[row.health]"
                                :label="healthLabel[row.health]"
                            />
                            <DeletePrompt
                                v-if="!row.is_present && can('nodes.manage')"
                                :submit="(finish) => forget(row, finish)"
                                :name="row.name"
                                description="Only the panel forgets this network storage. Nothing is changed on Proxmox."
                            />
                            <HealthProblems :problems="row.health_problems" />
                            <p v-if="row.missing_since" class="mt-1 text-xs">
                                {{
                                    $t('Missing since :time', {
                                        time: formatDateTime(row.missing_since),
                                    })
                                }}
                            </p>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <Pagination :paginator="storages" />
    </div>
</template>
