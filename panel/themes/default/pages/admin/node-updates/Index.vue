<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useFormatters,
    useNodeUpdates,
    usePermissions,
    type NodeUpdatesProps,
} from '@proxmotion/theme-sdk';
import GuideBox from '@/components/admin/GuideBox.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Node updates', href: screenLinks.nodeUpdates() },
        ],
    },
});

const props = defineProps<NodeUpdatesProps>();
const {
    selectCluster,
    nodeLink,
    closeLink,
    readAgain,
    reading,
    totals,
    origins,
} = useNodeUpdates(props);
const { can } = usePermissions();
const { formatDateTime } = useFormatters();
</script>

<template>
    <Head title="Node updates" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Node updates"
                description="Updates waiting on the Proxmox nodes. The panel lists them and never installs one or restarts a node."
            />
            <div class="flex flex-wrap gap-2">
                <Button variant="outline" as-child>
                    <Link :href="screenLinks.disks()">{{
                        $t('Physical disks')
                    }}</Link>
                </Button>
                <Button variant="outline" as-child>
                    <Link :href="screenLinks.maintenanceWindows()">{{
                        $t('Maintenance windows')
                    }}</Link>
                </Button>
                <Button
                    v-if="can('clusters.sync')"
                    variant="outline"
                    data-test="read-again"
                    :disabled="reading"
                    @click="readAgain"
                >
                    <Spinner v-if="reading" />
                    {{ $t('Read again') }}
                </Button>
            </div>
        </div>

        <GuideBox id="node-updates" title="How to update a node">
            <ol class="list-decimal space-y-1 ps-5">
                <li>
                    {{
                        $t(
                            'Move its servers to another node first: open the node here and choose to empty it.',
                        )
                    }}
                </li>
                <li>
                    {{
                        $t(
                            'In Proxmox open the node, then Updates. Refresh fetches the newest package lists, Upgrade installs them.',
                        )
                    }}
                </li>
                <li>
                    {{
                        $t(
                            'Restart the node when a newer kernel was installed. Update the nodes of a cluster one after the other, until all run the same versions.',
                        )
                    }}
                </li>
            </ol>
        </GuideBox>

        <div class="flex flex-wrap items-end justify-between gap-4">
            <p class="text-sm text-muted-foreground" data-test="totals">
                {{
                    $t(
                        'Nodes: :nodes · With updates: :updates · Newer kernel waits for a restart: :restart',
                        {
                            nodes: String(totals.nodes),
                            updates: String(totals.withUpdates),
                            restart: String(totals.waitingForRestart),
                        },
                    )
                }}
            </p>
            <NativeSelect
                v-if="options.length > 1"
                class="w-full sm:w-64"
                :model-value="cluster ?? ''"
                :aria-label="$t('Cluster')"
                :options="[
                    { value: '', label: $t('All clusters') },
                    ...options.map((c) => ({ value: c.uuid, label: c.name })),
                ]"
                @update:model-value="selectCluster($event ?? '')"
            />
        </div>

        <section
            v-if="node"
            class="flex flex-col gap-4 rounded-xl border p-4"
            data-test="node-details"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-medium">
                    {{ $t('Updates of :node', { node: node.name }) }}
                </h2>
                <Button variant="outline" size="sm" as-child>
                    <Link :href="closeLink" preserve-scroll>{{
                        $t('Close')
                    }}</Link>
                </Button>
            </div>
            <ul
                v-if="node.problems.length > 0"
                class="list-disc ps-5 text-sm text-status-warning-text"
            >
                <li v-for="problem in node.problems" :key="problem">
                    {{ problem }}
                </li>
            </ul>
            <p
                v-if="node.updates.length === 0"
                class="text-sm text-muted-foreground"
            >
                {{ $t('No updates are waiting.') }}
            </p>
            <div v-else class="max-h-96 overflow-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-start">
                        <tr>
                            <th class="p-2 text-start font-medium">
                                {{ $t('Package') }}
                            </th>
                            <th class="p-2 text-start font-medium">
                                {{ $t('Installed') }}
                            </th>
                            <th class="p-2 text-start font-medium">
                                {{ $t('Available') }}
                            </th>
                            <th class="p-2 text-start font-medium">
                                {{ $t('Publisher') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="update in node.updates"
                            :key="update.name"
                            class="border-t"
                        >
                            <td class="p-2">
                                <span class="font-mono text-xs break-all">{{
                                    update.name
                                }}</span>
                                <span
                                    v-if="update.title"
                                    class="block text-xs text-muted-foreground"
                                    >{{ update.title }}</span
                                >
                            </td>
                            <td class="p-2 font-mono text-xs break-all">
                                {{ update.from ?? $t('New') }}
                            </td>
                            <td class="p-2 font-mono text-xs break-all">
                                {{ update.to ?? '—' }}
                            </td>
                            <td class="p-2">{{ update.origin ?? '—' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <h3 class="text-sm font-medium">
                {{ $t('Package repositories') }}
            </h3>
            <ul class="flex flex-col gap-2 text-sm">
                <li
                    v-for="(repository, i) in node.repositories"
                    :key="i"
                    class="flex flex-wrap items-center gap-2"
                >
                    <StatusBadge
                        :tone="repository.is_enabled ? 'success' : 'neutral'"
                        :label="repository.is_enabled ? 'Enabled' : 'Disabled'"
                    />
                    <span class="font-medium">{{ repository.name }}</span>
                    <span class="text-xs break-all text-muted-foreground">
                        {{ repository.uris.join(', ') }} ·
                        {{ repository.suites.join(', ') }} ·
                        {{ repository.components.join(', ') }}
                    </span>
                </li>
            </ul>
        </section>

        <p
            v-if="clusters.length === 0"
            class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
        >
            {{ $t('There are no nodes yet.') }}
        </p>

        <section
            v-for="c in clusters"
            :key="c.uuid"
            class="flex flex-col gap-3"
        >
            <h2 class="font-medium">
                <Link
                    :href="screenLinks.showCluster(c.uuid)"
                    class="hover:underline"
                    >{{ c.name }}</Link
                >
            </h2>
            <div class="grid gap-3 lg:grid-cols-2">
                <article
                    v-for="n in c.nodes"
                    :key="n.uuid"
                    class="flex flex-col gap-2 rounded-xl border p-4 text-sm"
                    data-test="node"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <Link
                            :href="screenLinks.showNode(n.uuid)"
                            class="font-medium hover:underline"
                            >{{ n.name }}</Link
                        >
                        <StatusBadge
                            v-if="n.pending === null"
                            tone="neutral"
                            label="Not read yet"
                        />
                        <StatusBadge
                            v-else-if="n.pending === 0"
                            tone="success"
                            label="No updates"
                        />
                        <Link
                            v-else
                            :href="nodeLink(n.uuid)"
                            class="rounded-md bg-status-warning px-2 py-0.5 text-xs font-medium text-status-warning-foreground hover:underline"
                            >{{
                                $t('Updates: :count', {
                                    count: String(n.pending),
                                })
                            }}</Link
                        >
                    </div>
                    <p class="text-muted-foreground">
                        {{ $t('Proxmox VE') }} {{ n.manager ?? '—' }} ·
                        {{ n.debian ?? '—' }} · {{ n.kernel ?? '—' }}
                    </p>
                    <p v-if="(n.pending ?? 0) > 0">{{ origins(n) }}</p>
                    <p v-if="n.newer_kernel" class="text-status-warning-text">
                        {{
                            $t('Restart needed for the kernel :kernel.', {
                                kernel: n.newer_kernel,
                            })
                        }}
                    </p>
                    <p v-if="n.refresh_failed" class="text-status-warning-text">
                        {{
                            $t(
                                'The node could not fetch its package lists the last time.',
                            )
                        }}
                    </p>
                    <p v-if="n.has_problems" class="text-status-warning-text">
                        {{
                            $t(
                                'Proxmox reports a problem with its repositories.',
                            )
                        }}
                    </p>
                    <p v-if="n.error" class="text-status-warning-text">
                        {{
                            $t('Could not be read at the last sync: :error', {
                                error: n.error,
                            })
                        }}
                    </p>
                    <div
                        v-if="n.read_at"
                        class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground"
                    >
                        <span>
                            {{
                                $t('Package lists of :time', {
                                    time: n.refreshed_at
                                        ? formatDateTime(n.refreshed_at)
                                        : '—',
                                })
                            }}
                            ·
                            {{
                                $t('Read from Proxmox: :time', {
                                    time: formatDateTime(n.read_at),
                                })
                            }}
                        </span>
                        <Link
                            :href="nodeLink(n.uuid)"
                            class="text-foreground underline"
                            >{{ $t('Details') }}</Link
                        >
                    </div>
                </article>
            </div>
            <details
                v-if="c.differences.length > 0"
                class="rounded-xl border p-4 text-sm"
                data-test="differences"
            >
                <summary class="cursor-pointer font-medium">
                    {{
                        $t('Packages in different versions: :count', {
                            count: String(c.differences.length),
                        })
                    }}
                </summary>
                <ul class="mt-3 flex flex-col gap-2">
                    <li v-for="d in c.differences" :key="d.name">
                        <span class="font-mono text-xs">{{ d.name }}</span>
                        <span
                            v-for="v in d.versions"
                            :key="v.version"
                            class="block text-xs text-muted-foreground"
                            >{{ v.version }}: {{ v.nodes.join(', ') }}</span
                        >
                    </li>
                </ul>
            </details>
        </section>
    </div>
</template>
