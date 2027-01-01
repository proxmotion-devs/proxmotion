<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    useModuleLinks,
    type NodeDetailsProps,
    useLocale,
    useFormatters,
    deviceStatus,
    useMetricFormat,
    useEnergyFormat,
    screenLinks,
    overview,
    useNodeDetails,
    usePermissions,
    forgetMissingDisk,
} from '@proxmotion/theme-sdk';
import { ref } from 'vue';
import StatusBadge from '../../../components/admin/StatusBadge.vue';
import InternalNotes from '../../../components/InternalNotes.vue';
const removing = ref(false);
function confirmRemoval(name: string, submit: (finish: () => void) => void) {
    if (removing.value || !window.confirm($tConfirm('Delete :name?', { name })))
        return;
    removing.value = true;
    submit(() => {
        removing.value = false;
    });
}
const { t: $tConfirm } = useLocale();
const props = defineProps<NodeDetailsProps>();
const { healthLabel, healthTone } = overview;
const formatMetric = useMetricFormat();
const { decimal, costs, quality } = useEnergyFormat();
const { reload, reloading, showRange, memoryPercent } = useNodeDetails(props);
const { can } = usePermissions();
const { formatDateTime } = useFormatters();
const moduleLinks = useModuleLinks();
</script>
<template>
    <Head :title="node.name" />
    <section data-compass="nodes/Show" class="compass-panel grid gap-4">
        <nav
            v-if="moduleLinks.length"
            :aria-label="$t('Modules')"
            class="flex flex-wrap gap-2"
        >
            <Link
                v-for="link in moduleLinks"
                :key="link.href"
                :href="link.href"
                class="rounded-md border px-3 py-2 text-sm font-medium wrap-anywhere hover:bg-muted"
                >{{ link.title }}</Link
            >
        </nav>
        <h1>{{ node.name }}</h1>
        <div>
            <button :disabled="reloading" @click="reload">
                {{ $t('Refresh') }}
            </button>
            <button
                v-for="(label, key) in overview.RANGE_LABELS"
                :key="key"
                :aria-pressed="key === range"
                @click="showRange(key)"
            >
                {{ $t(label) }}
            </button>
        </div>
        <Link :href="screenLinks.showCluster(node.cluster.uuid)">{{
            node.cluster.name
        }}</Link>
        <p>
            {{ node.address }} · {{ node.status }} · {{ node.cpu_cores }} CPU ·
            {{ memoryPercent ?? '—' }} % {{ $t('Memory') }} ·
            {{ node.is_maintenance ? $t('Maintenance') : '' }}
        </p>
        <Link :href="screenLinks.storage({ node: node.uuid })">{{
            $t('Storage')
        }}</Link>
        <Link :href="screenLinks.disks(node.uuid)">{{
            $t('Physical disks')
        }}</Link>
        <Link :href="screenLinks.maintenanceWindows(node.uuid)">{{
            $t('Maintenance windows')
        }}</Link>
        <section v-if="system" data-test="node-system">
            <h2>{{ $t('System') }}</h2>
            <Link
                v-if="system.pending_updates != null"
                :href="screenLinks.nodeUpdates({ node: node.uuid })"
                class="text-sm underline"
                data-test="node-updates-link"
                >{{
                    $t('Updates: :count', {
                        count: String(system.pending_updates),
                    })
                }}</Link
            >
            <p v-if="system.error">
                {{
                    $t('Could not be read at the last sync: :error', {
                        error: system.error,
                    })
                }}
            </p>
            <p v-if="!system.read_at">
                {{ $t('Not read yet. The next sync reads it.') }}
            </p>
            <template v-else>
                <p>
                    {{ $t('Proxmox VE') }} {{ system.manager ?? '—' }} ·
                    {{ $t('Debian release') }} {{ system.debian ?? '—' }}
                </p>
                <p>
                    {{ $t('Running kernel') }} {{ system.kernel ?? '—' }} ·
                    {{
                        $t('Installed: :names', {
                            names: system.kernels.join(', ') || '—',
                        })
                    }}
                </p>
                <p v-if="system.newer_kernel">
                    {{
                        $t(
                            'A newer kernel is installed: :kernel. The node uses it after a restart, unless another one is pinned there.',
                            { kernel: system.newer_kernel },
                        )
                    }}
                </p>
                <p>
                    {{ $t('Last start') }}
                    {{
                        system.booted_at
                            ? formatDateTime(system.booted_at)
                            : '—'
                    }}
                    · {{ $t('Started with') }}
                    {{
                        system.boot_mode === 'efi'
                            ? 'UEFI'
                            : system.boot_mode === 'legacy-bios'
                              ? $t('Legacy BIOS')
                              : '—'
                    }}
                    <template v-if="system.secure_boot !== null">
                        ·
                        {{
                            system.secure_boot
                                ? $t('Secure Boot is on')
                                : $t('Secure Boot is off')
                        }}
                    </template>
                </p>
                <p>
                    {{ system.cpu_model ?? '—' }} · {{ system.architecture }} ·
                    {{
                        $t(
                            'Sockets: :sockets · Cores: :cores · Threads: :threads',
                            {
                                sockets: String(system.sockets ?? '—'),
                                cores: String(system.cores ?? '—'),
                                threads: String(system.threads ?? '—'),
                            },
                        )
                    }}
                </p>
            </template>
        </section>
        <p v-if="energy" class="text-sm tabular-nums" data-test="node-energy">
            <Link
                :href="screenLinks.energy()"
                class="font-medium hover:underline"
            >
                {{ $t('Energy') }}
            </Link>
            · {{ $t('This month') }} · {{ decimal(energy.kwh) }} kWh
            <span v-if="energy.amounts.length">
                ·
                <template
                    v-if="energy.amounts.some((amount) => amount.currency)"
                    >{{ $t('Gross') }}</template
                >
                {{ costs(energy) }}
            </span>
            <span v-if="quality(energy)"> · {{ quality(energy) }} </span>
        </p>

        <section
            v-if="hardware?.length"
            class="grid gap-3"
            data-test="hardware"
        >
            <h2 class="font-medium">{{ $t('Hardware') }}</h2>
            <article
                v-for="device in hardware"
                :key="device.uuid"
                class="grid gap-2 border-t pt-3"
            >
                <header class="flex flex-wrap items-center gap-2">
                    <h3 class="font-medium wrap-anywhere">
                        <Link
                            v-if="device.extension_key"
                            :href="
                                screenLinks.extensionDevice(
                                    device.extension_key,
                                    device.uuid,
                                )
                            "
                            class="underline-offset-4 hover:underline"
                        >
                            {{ device.name }}
                        </Link>
                        <template v-else>{{ device.name }}</template>
                    </h3>
                    <StatusBadge
                        :tone="healthTone[device.health]"
                        :label="healthLabel[device.health]"
                    />
                    <StatusBadge v-bind="deviceStatus(device)" />
                    <span class="text-xs text-muted-foreground sm:ml-auto">
                        {{
                            device.read_at
                                ? $t('Read :time', {
                                      time: formatDateTime(device.read_at),
                                  })
                                : $t('Not read yet')
                        }}
                    </span>
                </header>
                <ul v-if="device.parts.length" class="grid gap-2">
                    <li
                        v-for="(part, i) in device.parts"
                        :key="i"
                        class="flex flex-wrap items-center gap-2 wrap-anywhere"
                    >
                        <StatusBadge
                            :tone="healthTone[part.health]"
                            :label="healthLabel[part.health]"
                        />
                        {{ part.label }}
                        <span v-if="part.problem">{{ part.problem }}</span>
                    </li>
                </ul>
                <dl
                    v-if="device.metrics.length"
                    class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6"
                >
                    <div v-for="(metric, i) in device.metrics" :key="i">
                        <dt class="wrap-anywhere text-muted-foreground">
                            {{ metric.label }}
                        </dt>
                        <dd class="font-medium tabular-nums">
                            {{ formatMetric(metric.value, metric.unit) }}
                        </dd>
                    </div>
                </dl>
            </article>
        </section>

        <Link :href="screenLinks.servers()"
            >{{ $t('Guests') }} · {{ servers.active }}</Link
        >
        <p v-for="s in storages" :key="s.name">{{ s.name }} · {{ s.health }}</p>
        <p>{{ node.disk_health_error }}</p>
        <template v-for="disk in disks" :key="disk.id"
            ><span>{{ disk.devpath }} · {{ disk.health }}</span>
            <button
                v-if="!disk.is_present"
                :disabled="removing"
                @click="
                    confirmRemoval(disk.devpath, (done) =>
                        forgetMissingDisk(disk, done),
                    )
                "
            >
                {{ $t('Delete') }}
            </button></template
        >
        <p v-for="task in recentTasks" :key="task.id">
            {{ task.type }} · {{ task.status }} {{ task.error
            }}<Link
                v-if="task.server && !task.server.terminated"
                :href="screenLinks.showServer(task.server.uuid)"
                >{{ task.server.hostname }}</Link
            >
        </p>
        <Link
            v-if="evacuation.servers.length && can('nodes.evacuate')"
            :href="screenLinks.emptyNode(node.uuid)"
            >{{ $t('Move all servers off this node') }}</Link
        >
        <template v-if="can('servers.disk_move')">
            <template v-for="s in storages" :key="s.id">
                <Link
                    v-if="s.servers?.length"
                    :href="screenLinks.emptyStorage(node.uuid, s.name)"
                    >{{
                        $t('Move all disks off :storage', { storage: s.name })
                    }}</Link
                >
            </template>
        </template>
        <InternalNotes
            v-if="notes"
            :key="node.uuid"
            subject="node"
            :uuid="node.uuid"
            :notes="notes"
        />
    </section>
</template>
