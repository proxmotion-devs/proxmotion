<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useCeph,
    useFormatters,
    useLocale,
    usePermissions,
    type CephProps,
} from '@proxmotion/theme-sdk';
import Heading from '@/components/Heading.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Clusters', href: screenLinks.clusters() },
            { title: 'Ceph', href: screenLinks.ceph() },
        ],
    },
});
const props = defineProps<CephProps>();
const {
    healthLabel,
    cephTone,
    usageTone,
    pgStates,
    usedRatio,
    recovering,
    osds,
    daemons,
    choose,
} = useCeph(props);
const { t } = useLocale();
const { can } = usePermissions();
const { formatBytes, formatDateTime, formatPercent } = useFormatters();
const bytes = (value: number | null) =>
    value === null ? t('Not reported') : formatBytes(value);
const percent = (ratio: number | null) =>
    ratio === null ? t('Not reported') : formatPercent(ratio * 100);
const text = {
    success: 'text-status-success-text',
    warning: 'text-status-warning-text',
    danger: 'text-status-danger-text',
};
</script>

<template>
    <Head title="Ceph" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Ceph"
            description="The Ceph clusters Proxmox manages, read at every sync. The panel only reads: OSDs, pools and services are changed in Proxmox under the node → Ceph."
        />

        <p v-if="ceph === null" role="status" class="rounded-lg border p-4">
            {{
                $t(
                    'No cluster has a storage on Ceph that Proxmox manages. Set Ceph up in Proxmox and add an RBD or CephFS storage; the next sync finds it.',
                )
            }}
        </p>

        <template v-else>
            <div
                v-if="clusters.length > 1"
                class="flex flex-wrap gap-2"
                role="group"
                :aria-label="$t('Cluster')"
            >
                <Button
                    v-for="cluster in clusters"
                    :key="cluster.uuid"
                    type="button"
                    size="sm"
                    :variant="
                        cluster.uuid === ceph.uuid ? 'default' : 'outline'
                    "
                    :aria-pressed="cluster.uuid === ceph.uuid"
                    @click="choose(cluster.uuid)"
                >
                    {{ cluster.name }} · {{ $t(healthLabel(cluster.health)) }}
                </Button>
            </div>

            <section class="grid gap-3 rounded-lg border p-4">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="font-medium">
                        <Link
                            v-if="can('clusters.view')"
                            :href="screenLinks.showCluster(ceph.uuid)"
                            class="hover:underline"
                            >{{ ceph.name }}</Link
                        >
                        <template v-else>{{ ceph.name }}</template>
                    </h2>
                    <StatusBadge
                        :tone="cephTone(ceph.health)"
                        :label="healthLabel(ceph.health)"
                    />
                    <span
                        v-if="ceph.versions.length > 0"
                        class="text-sm text-muted-foreground"
                        >Ceph {{ ceph.versions.join(', ') }}</span
                    >
                </div>
                <ul v-if="ceph.checks.length > 0" class="grid gap-1 text-sm">
                    <li
                        v-for="(check, index) in ceph.checks"
                        :key="index"
                        class="break-words"
                        :class="
                            check.severity === 'HEALTH_ERR'
                                ? text.danger
                                : text.warning
                        "
                    >
                        {{ check.message }}
                    </li>
                </ul>
                <p
                    v-if="ceph.stale"
                    role="status"
                    class="text-sm"
                    :class="text.warning"
                >
                    {{
                        $t('Ceph could not be read since :time.', {
                            time: formatDateTime(ceph.read_at),
                        })
                    }}
                </p>
                <p
                    v-if="!ceph.has_manager"
                    role="status"
                    class="text-sm"
                    :class="text.warning"
                >
                    {{
                        ceph.usage_read_at === null
                            ? $t(
                                  'No manager is active, so Ceph reports no usage, OSD or pool figures.',
                              )
                            : $t(
                                  'No manager is active. Usage, placement groups, OSDs and pools are shown as of :time.',
                                  { time: formatDateTime(ceph.usage_read_at) },
                              )
                    }}
                </p>
                <p
                    v-else-if="ceph.usage_stale && !ceph.stale"
                    role="status"
                    class="text-sm"
                    :class="text.warning"
                >
                    {{
                        ceph.usage_read_at === null
                            ? $t('The OSDs and pools could not be read yet.')
                            : $t(
                                  'OSDs and pools could not be read since :time.',
                                  {
                                      time: formatDateTime(ceph.usage_read_at),
                                  },
                              )
                    }}
                </p>
                <p
                    v-if="ceph.flags.length > 0"
                    class="text-sm"
                    data-test="ceph-flags"
                >
                    {{ $t('Flags set on the cluster:') }}
                    <span class="font-mono">{{ ceph.flags.join(', ') }}</span>
                </p>
                <p v-if="!ceph.complete" class="text-sm text-muted-foreground">
                    {{
                        $t(
                            'The figures are those of the whole Ceph cluster. OSDs and services are listed for your nodes only.',
                        )
                    }}
                </p>
            </section>

            <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div
                    v-for="card in [
                        {
                            label: 'OSDs up',
                            value: `${ceph.figures.osds_up ?? '—'} / ${ceph.figures.osds ?? '—'}`,
                            note: $t(':count in use', {
                                count: String(ceph.figures.osds_in ?? '—'),
                            }),
                        },
                        {
                            label: 'Raw space used',
                            value: percent(usedRatio),
                            note: $t(':used of :total', {
                                used: bytes(ceph.figures.bytes_used),
                                total: bytes(ceph.figures.bytes_total),
                            }),
                        },
                        {
                            label: 'Reads',
                            value: `${formatBytes(ceph.figures.read_bytes_sec)}/s`,
                            note: `${ceph.figures.read_op_per_sec} IOPS`,
                        },
                        {
                            label: 'Writes',
                            value: `${formatBytes(ceph.figures.write_bytes_sec)}/s`,
                            note: `${ceph.figures.write_op_per_sec} IOPS`,
                        },
                    ]"
                    :key="card.label"
                    class="rounded-lg border p-3"
                >
                    <dt class="text-sm text-muted-foreground">
                        {{ $t(card.label) }}
                    </dt>
                    <dd
                        class="text-xl font-semibold whitespace-nowrap tabular-nums"
                    >
                        {{ card.value }}
                    </dd>
                    <dd class="text-sm text-muted-foreground tabular-nums">
                        {{ card.note }}
                    </dd>
                </div>
            </dl>

            <section class="grid gap-3 rounded-lg border p-4 text-sm">
                <h2 class="text-base font-medium">
                    {{
                        $t('Placement groups (:count)', {
                            count: String(ceph.figures.pgs ?? 0),
                        })
                    }}
                </h2>
                <ul class="flex flex-wrap gap-x-6 gap-y-1">
                    <li v-for="state in pgStates" :key="state.name">
                        <span class="font-mono" :class="text[state.tone]">{{
                            state.name
                        }}</span>
                        <span class="tabular-nums"> · {{ state.count }}</span>
                    </li>
                </ul>
                <dl
                    v-if="recovering"
                    class="flex flex-wrap gap-x-6 gap-y-2"
                    data-test="ceph-recovery"
                >
                    <div v-if="ceph.figures.degraded_objects > 0">
                        <dt class="text-muted-foreground">
                            {{ $t('Objects missing a copy') }}
                        </dt>
                        <dd class="tabular-nums">
                            {{ ceph.figures.degraded_objects }} ({{
                                percent(ceph.figures.degraded_ratio)
                            }})
                        </dd>
                    </div>
                    <div v-if="ceph.figures.misplaced_objects > 0">
                        <dt class="text-muted-foreground">
                            {{ $t('Objects to move') }}
                        </dt>
                        <dd class="tabular-nums">
                            {{ ceph.figures.misplaced_objects }} ({{
                                percent(ceph.figures.misplaced_ratio)
                            }})
                        </dd>
                    </div>
                    <div v-if="ceph.figures.unfound_objects > 0">
                        <dt class="text-muted-foreground">
                            {{ $t('Objects not found') }}
                        </dt>
                        <dd class="tabular-nums" :class="text.danger">
                            {{ ceph.figures.unfound_objects }}
                        </dd>
                    </div>
                    <div v-if="ceph.figures.recovering_bytes_per_sec > 0">
                        <dt class="text-muted-foreground">
                            {{ $t('Recovery') }}
                        </dt>
                        <dd class="tabular-nums">
                            {{
                                formatBytes(
                                    ceph.figures.recovering_bytes_per_sec,
                                )
                            }}/s
                        </dd>
                    </div>
                </dl>
            </section>

            <section class="grid gap-3">
                <h2 class="font-medium">{{ $t('OSDs') }}</h2>
                <div class="overflow-x-auto rounded-lg border">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-muted text-muted-foreground">
                            <tr>
                                <th class="p-3">OSD</th>
                                <th class="p-3">{{ $t('Node') }}</th>
                                <th class="p-3">{{ $t('State') }}</th>
                                <th class="p-3">{{ $t('Used') }}</th>
                                <th class="p-3">{{ $t('Size') }}</th>
                                <th class="p-3">PG</th>
                                <th class="p-3">{{ $t('Latency') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="osd in osds"
                                :key="osd.id"
                                class="border-t align-top"
                            >
                                <td class="p-3 whitespace-nowrap">
                                    osd.{{ osd.id }}
                                    <span
                                        v-if="osd.class"
                                        class="text-muted-foreground"
                                        >· {{ osd.class }}</span
                                    >
                                </td>
                                <td class="p-3 break-words">
                                    <Link
                                        v-if="osd.node"
                                        :href="screenLinks.showNode(osd.node)"
                                        class="hover:underline"
                                        >{{ osd.host }}</Link
                                    >
                                    <template v-else>{{
                                        osd.host ?? $t('Not reported')
                                    }}</template>
                                </td>
                                <td class="p-3 whitespace-nowrap">
                                    <StatusBadge
                                        :tone="osd.tone"
                                        :label="osd.state"
                                    />
                                </td>
                                <td
                                    class="p-3 whitespace-nowrap tabular-nums"
                                    :class="
                                        usageTone(osd.ratio) !== 'success' &&
                                        text[usageTone(osd.ratio)]
                                    "
                                >
                                    {{ percent(osd.ratio) }}
                                </td>
                                <td class="p-3 whitespace-nowrap tabular-nums">
                                    {{ bytes(osd.total_bytes) }}
                                </td>
                                <td class="p-3 tabular-nums">
                                    {{ osd.pgs ?? '—' }}
                                </td>
                                <td class="p-3 whitespace-nowrap tabular-nums">
                                    {{
                                        osd.latency_ms === null
                                            ? '—'
                                            : `${osd.latency_ms} ms`
                                    }}
                                </td>
                            </tr>
                            <tr v-if="osds.length === 0">
                                <td
                                    colspan="7"
                                    class="p-6 text-center text-muted-foreground"
                                >
                                    {{ $t('No OSDs to show.') }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="grid gap-3">
                <h2 class="font-medium">{{ $t('Pools') }}</h2>
                <div class="overflow-x-auto rounded-lg border">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-muted text-muted-foreground">
                            <tr>
                                <th class="p-3">{{ $t('Pool') }}</th>
                                <th class="p-3">Storage</th>
                                <th class="p-3">{{ $t('Copies') }}</th>
                                <th class="p-3">{{ $t('Used') }}</th>
                                <th class="p-3">PG</th>
                                <th class="p-3">{{ $t('CRUSH rule') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="pool in ceph.pools"
                                :key="pool.name"
                                class="border-t align-top"
                            >
                                <td class="p-3 break-words">
                                    {{ pool.name }}
                                    <span class="block text-muted-foreground">{{
                                        pool.applications.join(', ')
                                    }}</span>
                                </td>
                                <td class="p-3 break-words">
                                    {{ pool.storages.join(', ') || '—' }}
                                </td>
                                <td class="p-3 whitespace-nowrap">
                                    <template v-if="pool.type === 'erasure'">{{
                                        $t('Erasure coded')
                                    }}</template>
                                    <template v-else>{{
                                        $t(':size (at least :min)', {
                                            size: String(pool.size ?? '—'),
                                            min: String(pool.min_size ?? '—'),
                                        })
                                    }}</template>
                                </td>
                                <td
                                    class="p-3 whitespace-nowrap tabular-nums"
                                    :class="
                                        usageTone(pool.used_ratio) !==
                                            'success' &&
                                        text[usageTone(pool.used_ratio)]
                                    "
                                >
                                    {{ bytes(pool.used_bytes) }} ({{
                                        percent(pool.used_ratio)
                                    }})
                                </td>
                                <td class="p-3 whitespace-nowrap tabular-nums">
                                    {{ pool.pgs ?? '—'
                                    }}<template
                                        v-if="
                                            pool.pgs_final !== null &&
                                            pool.pgs_final !== pool.pgs
                                        "
                                    >
                                        → {{ pool.pgs_final }}</template
                                    >
                                </td>
                                <td class="p-3 break-words">
                                    {{ pool.rule ?? '—' }}
                                </td>
                            </tr>
                            <tr v-if="ceph.pools.length === 0">
                                <td
                                    colspan="6"
                                    class="p-6 text-center text-muted-foreground"
                                >
                                    {{ $t('No pools to show.') }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section v-if="ceph.file_systems.length > 0" class="grid gap-3">
                <h2 class="font-medium">CephFS</h2>
                <ul class="grid gap-2 text-sm">
                    <li
                        v-for="fs in ceph.file_systems"
                        :key="fs.name"
                        class="rounded-lg border p-3 break-words"
                    >
                        <strong>{{ fs.name }}</strong>
                        <span class="block text-muted-foreground">
                            {{
                                $t('Data: :data · Metadata: :metadata', {
                                    data: fs.data_pool ?? '—',
                                    metadata: fs.metadata_pool ?? '—',
                                })
                            }}<template v-if="fs.storages.length > 0">
                                · Storage:
                                {{ fs.storages.join(', ') }}</template
                            >
                        </span>
                    </li>
                </ul>
            </section>

            <section class="grid gap-3">
                <h2 class="font-medium">{{ $t('Services') }}</h2>
                <div class="overflow-x-auto rounded-lg border">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-muted text-muted-foreground">
                            <tr>
                                <th class="p-3">{{ $t('Service') }}</th>
                                <th class="p-3">{{ $t('Name') }}</th>
                                <th class="p-3">{{ $t('State') }}</th>
                                <th class="p-3">{{ $t('Version') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="daemon in daemons"
                                :key="`${daemon.kind}.${daemon.name}`"
                                class="border-t align-top"
                            >
                                <td class="p-3 whitespace-nowrap">
                                    {{ $t(daemon.kindLabel) }}
                                </td>
                                <td class="p-3 break-words">
                                    <Link
                                        v-if="daemon.node"
                                        :href="
                                            screenLinks.showNode(daemon.node)
                                        "
                                        class="hover:underline"
                                        >{{ daemon.name }}</Link
                                    >
                                    <template v-else>{{
                                        daemon.name
                                    }}</template>
                                </td>
                                <td class="p-3 whitespace-nowrap">
                                    <StatusBadge
                                        :tone="daemon.tone"
                                        :label="daemon.stateLabel"
                                    />
                                </td>
                                <td class="p-3 whitespace-nowrap">
                                    {{ daemon.version ?? '—' }}
                                </td>
                            </tr>
                            <tr v-if="daemons.length === 0">
                                <td
                                    colspan="4"
                                    class="p-6 text-center text-muted-foreground"
                                >
                                    {{ $t('No services to show.') }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <p class="text-sm text-muted-foreground">
                {{
                    $t('Last read: :time', {
                        time: formatDateTime(ceph.read_at),
                    })
                }}
            </p>
        </template>
    </div>
</template>
