<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useFormatters,
    useNodeUpdates,
    usePermissions,
    type NodeUpdatesProps,
} from '@proxmotion/theme-sdk';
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
    <Head :title="$t('Node updates')" />
    <section data-compass="node-updates/Index" class="compass-panel grid gap-4">
        <h1>{{ $t('Node updates') }}</h1>
        <p>
            {{
                $t(
                    'Updates waiting on the Proxmox nodes. The panel lists them and never installs one or restarts a node.',
                )
            }}
        </p>
        <Link :href="screenLinks.disks()">{{ $t('Physical disks') }}</Link>
        <Link :href="screenLinks.maintenanceWindows()">{{
            $t('Maintenance windows')
        }}</Link>
        <button
            v-if="can('clusters.sync')"
            type="button"
            data-test="read-again"
            :disabled="reading"
            @click="readAgain"
        >
            {{ $t('Read again') }}
        </button>
        <details>
            <summary>{{ $t('How to update a node') }}</summary>
            <ol>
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
        </details>
        <p>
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
        <select
            v-if="options.length > 1"
            :value="cluster ?? ''"
            :aria-label="$t('Cluster')"
            @change="selectCluster(($event.target as HTMLSelectElement).value)"
        >
            <option value="">{{ $t('All clusters') }}</option>
            <option v-for="c in options" :key="c.uuid" :value="c.uuid">
                {{ c.name }}
            </option>
        </select>
        <article v-if="node">
            <h2>{{ $t('Updates of :node', { node: node.name }) }}</h2>
            <Link :href="closeLink">{{ $t('Close') }}</Link>
            <p v-for="problem in node.problems" :key="problem">{{ problem }}</p>
            <p v-if="node.updates.length === 0">
                {{ $t('No updates are waiting.') }}
            </p>
            <ul v-else>
                <li
                    v-for="update in node.updates"
                    :key="update.name"
                    class="break-all"
                >
                    <strong>{{ update.name }}</strong>
                    {{ update.from ?? $t('New') }} → {{ update.to ?? '—' }} ·
                    {{ update.origin ?? '—' }}
                </li>
            </ul>
            <h3>{{ $t('Package repositories') }}</h3>
            <ul>
                <li
                    v-for="(repository, i) in node.repositories"
                    :key="i"
                    class="break-all"
                >
                    {{ repository.name }} ·
                    {{ repository.is_enabled ? $t('Enabled') : $t('Disabled') }}
                    · {{ repository.uris.join(', ') }} ·
                    {{ repository.suites.join(', ') }} ·
                    {{ repository.components.join(', ') }}
                </li>
            </ul>
        </article>
        <p v-if="clusters.length === 0">{{ $t('There are no nodes yet.') }}</p>
        <section v-for="c in clusters" :key="c.uuid">
            <h2>
                <Link :href="screenLinks.showCluster(c.uuid)">{{
                    c.name
                }}</Link>
            </h2>
            <article v-for="n in c.nodes" :key="n.uuid" data-test="node">
                <h3>
                    <Link :href="screenLinks.showNode(n.uuid)">{{
                        n.name
                    }}</Link>
                </h3>
                <p>
                    {{ $t('Proxmox VE') }} {{ n.manager ?? '—' }} ·
                    {{ n.debian ?? '—' }} · {{ n.kernel ?? '—' }}
                </p>
                <p v-if="n.pending === null">{{ $t('Not read yet') }}</p>
                <p v-else-if="n.pending === 0">{{ $t('No updates') }}</p>
                <p v-else>
                    {{ $t('Updates: :count', { count: String(n.pending) }) }} ·
                    {{ origins(n) }}
                </p>
                <p v-if="n.newer_kernel">
                    {{
                        $t('Restart needed for the kernel :kernel.', {
                            kernel: n.newer_kernel,
                        })
                    }}
                </p>
                <p v-if="n.refresh_failed">
                    {{
                        $t(
                            'The node could not fetch its package lists the last time.',
                        )
                    }}
                </p>
                <p v-if="n.has_problems">
                    {{ $t('Proxmox reports a problem with its repositories.') }}
                </p>
                <p v-if="n.error">
                    {{
                        $t('Could not be read at the last sync: :error', {
                            error: n.error,
                        })
                    }}
                </p>
                <p v-if="n.read_at">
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
                    · <Link :href="nodeLink(n.uuid)">{{ $t('Details') }}</Link>
                </p>
            </article>
            <details v-if="c.differences.length > 0">
                <summary>
                    {{
                        $t('Packages in different versions: :count', {
                            count: String(c.differences.length),
                        })
                    }}
                </summary>
                <p v-for="d in c.differences" :key="d.name">
                    <strong>{{ d.name }}</strong>
                    <template v-for="v in d.versions" :key="v.version">
                        · {{ v.version }}: {{ v.nodes.join(', ') }}</template
                    >
                </p>
            </details>
        </section>
    </section>
</template>
