<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    overview,
    screenLinks,
    useFormatters,
    useLocale,
    useSan,
    usePermissions,
    type SanProps,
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
const { healthLabel, healthTone } = overview;
const { can } = usePermissions();
const { formatBytes, formatDateTime } = useFormatters();
const bytes = (value: number | null) =>
    value === null ? t('Not reported') : formatBytes(value);
</script>

<template>
    <Head title="SAN storage" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="SAN storage"
            description="In Proxmox, open Datacenter → Storage → Add → iSCSI and turn on Multipath when the storage has several paths. Then add LVM on the LUN with Shared ticked, so every node can use it. The panel only reads."
        />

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
                    <Label for="lun-search">{{ $t('LUN') }}</Label>
                    <Input
                        id="lun-search"
                        v-model="form.search"
                        type="search"
                        :placeholder="
                            $t('WWID, alias, target, storage or volume group')
                        "
                    />
                </div>
                <div class="grid w-full gap-1.5 sm:w-52">
                    <Label for="lun-transport">{{ $t('Connection') }}</Label>
                    <select
                        id="lun-transport"
                        v-model="form.transport"
                        class="native-select h-9 rounded-md border px-3 text-sm"
                        @change="apply"
                    >
                        <option value="">{{ $t('Any') }}</option>
                        <option
                            v-for="transport in transports"
                            :key="transport"
                            :value="transport"
                        >
                            {{ transportName(transport) }}
                        </option>
                    </select>
                </div>
                <div
                    v-if="clusters.length > 1"
                    class="grid w-full gap-1.5 sm:w-52"
                >
                    <Label for="lun-cluster">{{ $t('Cluster') }}</Label>
                    <NativeSelect
                        id="lun-cluster"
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
                                <DeletePrompt
                                    v-if="
                                        node.forgettable && can('nodes.manage')
                                    "
                                    :submit="(finish) => forget(node, finish)"
                                    :name="row.title"
                                    description="Only the panel forgets this LUN of the node. Nothing is changed on Proxmox."
                                />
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
                            <StatusBadge
                                :tone="healthTone[row.health]"
                                :label="healthLabel[row.health]"
                            />
                            <HealthProblems :problems="row.health_problems" />
                            <p v-if="row.single_path" class="text-xs">
                                {{ $t('No redundancy') }}
                            </p>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <Pagination :paginator="luns" />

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
    </div>
</template>
