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
                    'Directories, LVM volume groups and thin pools on the Proxmox nodes.',
                )
            }}
        </p>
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
                        </td>
                        <td class="px-3 py-2 font-mono text-xs">
                            {{ pool.devices.join(', ') || $t('Not reported') }}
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
                                    : pool.storages.join(', ') ||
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
