<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    overview,
    screenLinks,
    useFormatters,
    useLocale,
    useSan,
    usePagination,
    usePermissions,
    type SanProps,
} from '@proxmotion/theme-sdk';
import { ref } from 'vue';
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Clusters', href: screenLinks.clusters() },
            { title: 'SAN storage', href: screenLinks.san() },
        ],
    },
});
const props = defineProps<SanProps>();
const {
    rows,
    form,
    apply,
    show,
    stateLabels,
    sessionLabels,
    transportName,
    forget,
} = useSan(props);
const { t } = useLocale();
const { can } = usePermissions();
const { formatBytes, formatDateTime } = useFormatters();
const bytes = (value: number | null) =>
    value === null ? t('Not reported') : formatBytes(value);
const { visible, current, previous, next } = usePagination(() => props.luns);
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
    <Head :title="$t('SAN storage')" />
    <section data-compass="san/Index" class="compass-panel grid gap-4">
        <h1>{{ $t('SAN storage') }}</h1>
        <p>
            {{
                $t(
                    'In Proxmox, open Datacenter → Storage → Add → iSCSI and turn on Multipath when the storage has several paths. Then add LVM on the LUN with Shared ticked, so every node can use it. The panel only reads.',
                )
            }}
        </p>

        <p v-if="!supported" role="status" class="rounded-lg border p-4">
            {{
                $t(
                    'The panel reads SAN storage from Proxmox VE 9.3 or newer. None of the nodes reports that version yet.',
                )
            }}
        </p>

        <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <div
                v-for="(value, label) in {
                    LUNs: counts.all,
                    'Needs attention': counts.attention,
                    'Without redundancy': summary.single_path,
                    'Total size': bytes(summary.size_bytes),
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
            {{
                $t(
                    'Each LUN of a cluster counts once, whatever the number of nodes and paths.',
                )
            }}
        </p>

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
                >{{ $t('LUN') }}
                <input
                    v-model="form.search"
                    type="search"
                    :placeholder="
                        $t('WWID, alias, target, storage or volume group')
                    "
                />
            </label>
            <label>
                {{ $t('Connection') }}
                <select v-model="form.transport" @change="apply">
                    <option value="">{{ $t('Any') }}</option>
                    <option
                        v-for="transport in transports"
                        :key="transport"
                        :value="transport"
                    >
                        {{ transportName(transport) }}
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
            </div>
        </form>
        <p
            v-if="!rows.length"
            class="rounded-lg border border-dashed p-8 text-center"
        >
            {{ $t('No LUN matches.') }}
        </p>
        <div v-else class="overflow-x-auto rounded-lg border">
            <table class="w-full text-left text-sm whitespace-nowrap">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th class="px-3 py-2">{{ $t('LUN') }}</th>
                        <th class="px-3 py-2">{{ $t('Size') }}</th>
                        <th class="px-3 py-2">{{ $t('Usage') }}</th>
                        <th class="px-3 py-2">{{ $t('Paths per node') }}</th>
                        <th class="px-3 py-2">{{ $t('Health') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="row in rows"
                        :key="row.id"
                        class="border-t align-top tabular-nums"
                    >
                        <td class="min-w-52 px-3 py-2 whitespace-normal">
                            <strong class="break-all">{{ row.title }}</strong>
                            <p v-if="row.alias" class="font-mono break-all">
                                {{ row.wwid }}
                            </p>
                            <p>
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
                            <p>
                                {{
                                    row.transport
                                        ? transportName(row.transport)
                                        : $t('Not reported')
                                }}
                                {{ row.hardware }}
                            </p>
                            <p
                                v-if="row.target"
                                class="text-xs break-all text-muted-foreground"
                            >
                                {{ row.target }}
                                <template v-if="row.unit !== null">
                                    · LUN {{ row.unit }}
                                </template>
                            </p>
                        </td>
                        <td class="px-3 py-2">{{ bytes(row.size_bytes) }}</td>
                        <td class="min-w-36 px-3 py-2 whitespace-normal">
                            <p>
                                {{
                                    row.usage === 'lvm'
                                        ? 'LVM'
                                        : row.in_use
                                          ? $t('In use')
                                          : $t('Unused')
                                }}
                            </p>
                            <p v-if="row.volume_group" class="break-words">
                                {{
                                    $t('Volume group :name', {
                                        name: row.volume_group,
                                    })
                                }}
                            </p>
                            <p v-if="row.storages.length" class="break-words">
                                {{
                                    $t('Storage :name', {
                                        name: row.storages.join(', '),
                                    })
                                }}
                            </p>
                            <p
                                v-if="row.detail"
                                class="text-xs break-words text-muted-foreground"
                            >
                                {{ row.detail }}
                            </p>
                        </td>
                        <td class="min-w-56 px-3 py-2 whitespace-normal">
                            <div v-for="node in row.nodes" :key="node.id">
                                <Link
                                    :href="screenLinks.showNode(node.uuid)"
                                    class="font-medium hover:underline"
                                    >{{ node.name }}</Link
                                >
                                ·
                                <span
                                    v-if="node.state === 'missing'"
                                    class="text-destructive"
                                >
                                    {{ $t('Not seen by this node') }}
                                </span>
                                <span
                                    v-else
                                    :class="{ 'text-destructive': node.short }"
                                >
                                    {{
                                        $t(':active of :wanted paths', {
                                            active: String(node.active ?? '?'),
                                            wanted: String(node.wanted ?? '?'),
                                        })
                                    }}
                                </span>
                                <span v-if="node.state === 'offline'">
                                    · {{ $t('Node offline') }}
                                </span>
                                <span v-else-if="node.state === 'stale'">
                                    · {{ $t('Not read lately') }}
                                </span>
                                <p v-if="node.missing_since" class="text-xs">
                                    {{
                                        $t('Missing since :time', {
                                            time: formatDateTime(
                                                node.missing_since,
                                            ),
                                        })
                                    }}
                                </p>
                                <button
                                    v-if="
                                        node.forgettable && can('nodes.manage')
                                    "
                                    type="button"
                                    :disabled="removing"
                                    @click="
                                        confirmRemoval(row.title, (done) =>
                                            forget(node, done),
                                        )
                                    "
                                >
                                    {{ $t('Delete') }}
                                </button>
                                <details v-if="node.paths.length">
                                    <summary class="cursor-pointer text-xs">
                                        {{ $t('Show paths') }}
                                    </summary>
                                    <p
                                        v-for="path in node.paths"
                                        :key="path"
                                        class="font-mono text-xs break-words"
                                    >
                                        {{ path }}
                                    </p>
                                </details>
                            </div>
                        </td>
                        <td class="min-w-44 px-3 py-2 whitespace-normal">
                            <span>{{ $t(healthLabel[row.health]) }}</span>
                            <p
                                v-for="problem in row.health_problems"
                                :key="problemText(problem)"
                                role="status"
                            >
                                {{ problemText(problem) }}
                            </p>
                            <p v-if="row.single_path" class="text-xs">
                                {{ $t('No redundancy') }}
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

        <section v-if="sessions.length" class="grid gap-3">
            <h2 class="text-lg font-semibold">{{ $t('iSCSI sessions') }}</h2>
            <div class="overflow-x-auto rounded-lg border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th class="px-3 py-2">{{ $t('Target') }}</th>
                            <th class="px-3 py-2">{{ $t('Portal') }}</th>
                            <th class="px-3 py-2">{{ $t('Storage') }}</th>
                            <th class="px-3 py-2">{{ $t('Nodes') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="session in sessions"
                            :key="session.key"
                            class="border-t align-top"
                        >
                            <td class="min-w-44 px-3 py-2">
                                <p class="font-mono break-all">
                                    {{ session.target }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ session.cluster }}
                                </p>
                            </td>
                            <td class="min-w-32 px-3 py-2 font-mono break-all">
                                {{ session.portal }}
                            </td>
                            <td class="px-3 py-2 break-words">
                                {{ session.storage ?? '—' }}
                            </td>
                            <td class="min-w-44 px-3 py-2">
                                <p
                                    v-for="node in session.nodes"
                                    :key="node.uuid"
                                >
                                    {{ node.name }} ·
                                    <span
                                        class="whitespace-nowrap"
                                        :class="{
                                            'text-destructive':
                                                node.state === 'failed' ||
                                                node.state === 'recovering',
                                        }"
                                        >{{
                                            $t(sessionLabels[node.state])
                                        }}</span
                                    >
                                </p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </section>
</template>
