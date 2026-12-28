<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    overview,
    screenLinks,
    useFormatters,
    useLocale,
    useNodePools,
    usePagination,
    usePermissions,
    type NodePoolsProps,
} from '@proxmotion/theme-sdk';
import { ref } from 'vue';
import PoolCommandDialog from '../../../components/admin/PoolCommandDialog.vue';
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
const { can } = usePermissions();
const { formatBytes, formatDateTime, formatPercent } = useFormatters();
const bytes = (value: number | null) =>
    value === null ? t('Not reported') : formatBytes(value);
const { visible, current, previous, next } = usePagination(() => props.pools);
const { healthLabel, problemText } = overview;
const removing = ref(false);
function confirmRemoval(name: string, submit: (finish: () => void) => void) {
    if (removing.value || !window.confirm(t('Delete :name?', { name }))) return;
    removing.value = true;
    submit(() => {
        removing.value = false;
    });
}
</script>
<template>
    <Head :title="$t('Storage pools')" />
    <section data-compass="pools/Index" class="compass-panel grid gap-4">
        <h1>{{ $t('Storage pools') }}</h1>
        <p>
            {{
                $t(
                    'Directories, LVM volume groups, thin pools and ZFS pools on the Proxmox nodes. ZFS shows raw sizes including parity.',
                )
            }}
        </p>
        <Link :href="screenLinks.storageCapabilities()">{{
            $t('Storage capabilities')
        }}</Link>
        <Link :href="screenLinks.ceph()">Ceph</Link>
        <Link :href="screenLinks.san()">{{ $t('SAN storage') }}</Link>
        <Link :href="screenLinks.networkStorages()">{{
            $t('Network storage')
        }}</Link>
        <PoolCommandDialog :nodes="nodes" :node="node" />
        <form class="grid gap-3" @submit.prevent="apply">
            <div
                role="group"
                class="flex flex-wrap gap-2"
                :aria-label="$t('State')"
            >
                <button
                    v-for="(label, state) in stateLabels"
                    :key="state"
                    type="button"
                    :aria-pressed="filters.state === state"
                    :data-test="`state-${state}`"
                    @click="show(state)"
                >
                    {{ $t(label) }} ({{ counts[state] }})
                </button>
            </div>
            <label
                >{{ $t('Pool') }}
                <input
                    v-model="form.search"
                    type="search"
                    :placeholder="$t('Name, group, device or storage')"
                />
            </label>
            <label>
                {{ $t('Type') }}
                <select v-model="form.kind" @change="apply">
                    <option value="">{{ $t('Any') }}</option>
                    <option
                        v-for="(label, key) in kinds"
                        :key="key"
                        :value="key"
                    >
                        {{ $t(label) }}
                    </option>
                </select>
            </label>
            <label v-if="clusters.length > 1"
                >{{ $t('Cluster') }}
                <select v-model="form.cluster" @change="apply">
                    <option value="">{{ $t('Any') }}</option>
                    <option
                        v-for="c in clusters"
                        :key="c.value"
                        :value="c.value"
                    >
                        {{ c.label }}
                    </option>
                </select>
            </label>
            <div class="flex gap-2">
                <button type="submit">{{ $t('Search') }}</button>
                <button
                    v-if="node"
                    type="button"
                    data-test="clear-node"
                    @click="clearNode"
                >
                    {{ $t('Only :name', { name: node.name }) }} ✕
                </button>
            </div>
        </form>
        <p v-if="pools.data.length === 0" role="status">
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
                                        class="h-full rounded-full bg-current"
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
                            {{ $t(healthLabel[pool.health]) }}
                            <button
                                v-if="!pool.is_present && can('nodes.manage')"
                                type="button"
                                :disabled="removing"
                                @click="
                                    confirmRemoval(pool.label, (done) =>
                                        forget(pool, done),
                                    )
                                "
                            >
                                {{ $t('Delete') }}
                            </button>
                            <p
                                v-for="problem in pool.health_problems"
                                :key="problem.message"
                                role="status"
                            >
                                {{ problemText(problem) }}
                            </p>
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
        <nav
            v-if="visible"
            class="compass-pager"
            data-compass="pager"
            :aria-label="$t('Pagination')"
        >
            <template v-for="link in [previous, next]" :key="link.label">
                <span v-if="link === next" aria-current="page">{{
                    $t('Page :page', { page: String(current) })
                }}</span>
                <Link v-if="link.url" :href="link.url">{{
                    $t(link.label)
                }}</Link>
                <span v-else aria-disabled="true">{{ $t(link.label) }}</span>
            </template>
        </nav>
    </section>
</template>
