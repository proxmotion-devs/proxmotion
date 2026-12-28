<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    overview,
    screenLinks,
    useFormatters,
    useLocale,
    useNodePools,
    usePermissions,
    type NodePoolsProps,
} from '@proxmotion/theme-sdk';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import DeletePrompt from '@/components/admin/DeletePrompt.vue';
import HealthProblems from '@/components/admin/HealthProblems.vue';
import PoolCommandDialog from '@/components/admin/PoolCommandDialog.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Pagination from '@/components/admin/Pagination.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/** Storage pools of all nodes (docs/adr/0102). */
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Clusters', href: screenLinks.clusters() },
            { title: 'Storage pools', href: screenLinks.nodePools() },
        ],
    },
});
const props = defineProps<NodePoolsProps>();
const { rows, form, apply, show, clearNode, stateLabels, kinds, forget } =
    useNodePools(props);
const { t } = useLocale();
const { healthLabel, healthTone } = overview;
const { can } = usePermissions();
const { formatBytes, formatDateTime, formatPercent } = useFormatters();
const bytes = (value: number | null) =>
    value === null ? t('Not reported') : formatBytes(value);
</script>

<template>
    <Head title="Storage pools" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                title="Storage pools"
                description="Directories, LVM volume groups, thin pools and ZFS pools on the Proxmox nodes. ZFS shows raw sizes including parity."
            />
            <Button variant="outline" as-child>
                <Link :href="screenLinks.storageCapabilities()">{{
                    $t('Storage capabilities')
                }}</Link>
            </Button>
            <Button variant="outline" as-child>
                <Link :href="screenLinks.ceph()">Ceph</Link>
            </Button>
            <Button variant="outline" as-child>
                <Link :href="screenLinks.san()">{{ $t('SAN storage') }}</Link>
            </Button>
            <Button variant="outline" as-child>
                <Link :href="screenLinks.networkStorages()">{{
                    $t('Network storage')
                }}</Link>
            </Button>
            <PoolCommandDialog :nodes="nodes" :node="node" />
        </div>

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
                    <Label for="pool-search">{{ $t('Pool') }}</Label>
                    <Input
                        id="pool-search"
                        v-model="form.search"
                        type="search"
                        :placeholder="$t('Name, group, device or storage')"
                    />
                </div>
                <div class="grid w-full gap-1.5 sm:w-52">
                    <Label for="pool-kind">{{ $t('Type') }}</Label>
                    <select
                        id="pool-kind"
                        v-model="form.kind"
                        class="native-select h-9 rounded-md border px-3 text-sm"
                        @change="apply"
                    >
                        <option value="">{{ $t('Any') }}</option>
                        <option
                            v-for="(label, key) in kinds"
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
                    <Label for="pool-cluster">{{ $t('Cluster') }}</Label>
                    <NativeSelect
                        id="pool-cluster"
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
                <Button
                    v-if="node"
                    type="button"
                    variant="ghost"
                    data-test="clear-node"
                    @click="clearNode"
                    >{{ $t('Only :name', { name: node.name }) }} ✕</Button
                >
            </div>
        </form>

        <p
            v-if="pools.data.length === 0"
            class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
        >
            {{ $t('No pool matches.') }}
        </p>
        <div v-else class="overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-3 py-2 font-medium">{{ $t('Node') }}</th>
                        <th class="px-3 py-2 font-medium">{{ $t('Pool') }}</th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Devices') }}
                        </th>
                        <th class="px-3 py-2 font-medium">{{ $t('Size') }}</th>
                        <th class="px-3 py-2 font-medium">{{ $t('Used') }}</th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Metadata') }}
                        </th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Storages') }}
                        </th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Health') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="pool in rows"
                        :key="pool.id"
                        class="border-t align-top"
                    >
                        <td class="px-3 py-2">
                            <Link
                                :href="screenLinks.showNode(pool.node.uuid)"
                                class="font-medium hover:underline"
                                >{{ pool.node.name }}</Link
                            >
                            <p class="text-xs text-muted-foreground">
                                {{ pool.node.cluster }}
                            </p>
                        </td>
                        <td class="px-3 py-2">
                            <strong class="font-mono break-all">
                                {{ pool.label }}
                            </strong>
                            <p>{{ $t(kinds[pool.kind]) }}</p>
                            <p v-if="pool.kind === 'directory'">
                                {{
                                    pool.details.filesystem ??
                                    $t('Not reported')
                                }}
                            </p>
                            <p v-if="pool.kind === 'lvm'">
                                {{ $t('Logical volumes') }} ·
                                {{ pool.details.volumes ?? $t('Not reported') }}
                            </p>
                            <p v-if="pool.kind === 'lvmthin'">
                                {{ $t(pool.activation) }}
                            </p>
                            <div v-if="pool.kind === 'zfs'" class="text-xs">
                                <p>{{ pool.details.state }}</p>
                                <p>
                                    {{ $t('Fragmentation') }} ·
                                    {{
                                        pool.details.frag == null
                                            ? $t('Not reported')
                                            : formatPercent(pool.details.frag)
                                    }}
                                </p>
                                <p>
                                    {{ $t('Deduplication') }} ·
                                    {{
                                        pool.details.dedup == null
                                            ? $t('Not reported')
                                            : `${pool.details.dedup}×`
                                    }}
                                </p>
                            </div>
                        </td>
                        <td class="px-3 py-2 text-xs">
                            <div
                                v-if="pool.kind === 'zfs'"
                                class="grid min-w-56 gap-1 wrap-anywhere"
                            >
                                <p v-if="pool.details.stale" role="status">
                                    {{
                                        $t(
                                            'The last attempt to read ZFS details failed.',
                                        )
                                    }}
                                </p>
                                <strong>{{ $t('Last scan') }}</strong>
                                <p class="max-w-sm whitespace-pre-line">
                                    {{
                                        pool.details.scan || $t('Not reported')
                                    }}
                                </p>
                                <p>{{ pool.details.errors }}</p>
                                <details v-if="pool.details.vdevs?.length">
                                    <summary class="cursor-pointer font-medium">
                                        {{ $t('Devices and errors') }}
                                    </summary>
                                    <table
                                        class="mt-2 w-full border-separate border-spacing-x-2 text-right whitespace-nowrap tabular-nums"
                                    >
                                        <thead>
                                            <tr>
                                                <th class="text-left">
                                                    {{ $t('Device') }}
                                                </th>
                                                <th>{{ $t('State') }}</th>
                                                <th>{{ $t('Read') }}</th>
                                                <th>{{ $t('Write') }}</th>
                                                <th>{{ $t('Checksum') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr
                                                v-for="(v, i) in pool.details
                                                    .vdevs"
                                                :key="i"
                                                class="border-t"
                                            >
                                                <td
                                                    class="min-w-40 text-left font-mono whitespace-normal"
                                                    :class="{
                                                        'font-semibold':
                                                            !v.disk,
                                                    }"
                                                    :style="{
                                                        paddingLeft: `${v.depth}em`,
                                                    }"
                                                >
                                                    {{ v.name }}
                                                </td>
                                                <td>{{ v.state ?? '—' }}</td>
                                                <td>{{ v.read ?? '—' }}</td>
                                                <td>{{ v.write ?? '—' }}</td>
                                                <td>{{ v.cksum ?? '—' }}</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </details>
                            </div>
                            <span v-else class="font-mono">
                                {{
                                    pool.devices.join(', ') ||
                                    $t('Not reported')
                                }}
                            </span>
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            {{ bytes(pool.size_bytes) }}
                        </td>
                        <td class="min-w-32 px-3 py-2 tabular-nums">
                            {{ bytes(pool.used_bytes) }}
                            <template v-if="pool.percent !== null">
                                {{ formatPercent(pool.percent) }}
                                <div
                                    class="mt-1 h-1.5 overflow-hidden rounded-full bg-muted"
                                >
                                    <div
                                        class="h-full rounded-full bg-primary"
                                        :style="{
                                            width:
                                                Math.min(100, pool.percent) +
                                                '%',
                                        }"
                                    />
                                </div>
                            </template>
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            <template v-if="pool.kind === 'lvmthin'">
                                {{ bytes(pool.metadata_used_bytes) }} /
                                {{ bytes(pool.metadata_size_bytes) }}
                            </template>
                            <template v-else>—</template>
                        </td>
                        <td class="px-3 py-2">
                            {{
                                pool.storages === null
                                    ? $t('Not reported')
                                    : pool.storageLabels?.join(', ') ||
                                      $t('Not used by a storage')
                            }}
                        </td>
                        <td class="px-3 py-2">
                            <StatusBadge
                                :tone="healthTone[pool.health]"
                                :label="healthLabel[pool.health]"
                            />
                            <DeletePrompt
                                v-if="!pool.is_present && can('nodes.manage')"
                                :submit="(finish) => forget(pool, finish)"
                                :name="pool.label"
                                description="Only the panel forgets this pool. Nothing is changed on Proxmox."
                            />
                            <HealthProblems :problems="pool.health_problems" />
                            <p v-if="pool.missing_since" class="mt-1 text-xs">
                                {{
                                    $t('Missing since :time', {
                                        time: formatDateTime(
                                            pool.missing_since,
                                        ),
                                    })
                                }}
                            </p>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <Pagination :paginator="pools" />
    </div>
</template>
