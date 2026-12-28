<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    diskCounters,
    lifeLabel,
    overview,
    screenLinks,
    smartLabel,
    useFormatters,
    forgetMissingDisk,
    type ListedDisk,
    type NodeDisk,
    type NodeStorage,
} from '@proxmotion/theme-sdk';
import DeletePrompt from '@/components/admin/DeletePrompt.vue';
import HealthProblems from '@/components/admin/HealthProblems.vue';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
const { healthLabel, healthTone, serverCount, storagesOn } = overview;
const { formatBytes, formatDateTime, formatNumber, formatPercent } =
    useFormatters();

/** A node's physical disks with their SMART result, temperature and life left (docs/adr/0047, 0059). */
const props = withDefaults(
    defineProps<{
        /** With its node when the disks of several nodes are listed. */
        disks: (NodeDisk & { node?: ListedDisk['node'] })[];
        /** Why the disks could not be read at the last sync. */
        error: string | null;
        /** Panel settings → Monitoring. */
        temperatureWarning?: number;
        temperatureCritical?: number;
        /** The node's storages: each disk then lists those on it and their servers. */
        storages?: NodeStorage[];
    }>(),
    { temperatureWarning: 60, temperatureCritical: 70, storages: () => [] },
);

const temperatureTone = (celsius: number | null) =>
    celsius === null
        ? 'text-muted-foreground'
        : celsius >= props.temperatureCritical
          ? 'font-medium text-status-danger-text'
          : celsius >= props.temperatureWarning
            ? 'font-medium text-status-warning-text'
            : '';
</script>

<template>
    <div class="flex flex-col gap-2">
        <Notice v-if="error">
            {{ $t('Disks and pools could not be read: :error', { error }) }}
        </Notice>

        <div v-if="disks.length > 0" class="overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-3 py-2 font-medium">{{ $t('Disk') }}</th>
                        <th class="px-3 py-2 font-medium">{{ $t('Type') }}</th>
                        <th class="px-3 py-2 font-medium">{{ $t('Size') }}</th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Used by') }}
                        </th>
                        <th class="px-3 py-2 font-medium">SMART</th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Temperature') }}
                        </th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Life left') }}
                        </th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Health') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="disk in disks"
                        :key="disk.id"
                        class="border-t align-top"
                        :class="{ 'opacity-60': !disk.is_present }"
                    >
                        <td class="px-3 py-2">
                            <Link
                                v-if="disk.node"
                                :href="screenLinks.showNode(disk.node.uuid)"
                                class="font-medium hover:underline"
                                >{{ disk.node.name }}</Link
                            >
                            <div
                                class="flex items-center gap-1 font-mono text-xs"
                            >
                                {{ disk.devpath }}
                                <StatusBadge
                                    v-if="disk.is_new"
                                    tone="progress"
                                    label="New"
                                    data-test="disk-new"
                                />
                            </div>
                            <div class="text-xs text-muted-foreground">
                                {{
                                    [disk.vendor, disk.model, disk.serial]
                                        .filter(Boolean)
                                        .join(' · ') || '—'
                                }}
                            </div>
                        </td>
                        <td class="px-3 py-2">{{ disk.type ?? '—' }}</td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            {{ formatBytes(disk.size_bytes) }}
                        </td>
                        <td class="px-3 py-2 text-xs text-muted-foreground">
                            {{ disk.used ?? '—' }}
                            <ul
                                v-if="
                                    storagesOn(disk.devpath, storages).length >
                                    0
                                "
                                class="mt-1 flex flex-col gap-0.5"
                                :data-test="`disk-storages-${disk.devpath}`"
                            >
                                <li
                                    v-for="storage in storagesOn(
                                        disk.devpath,
                                        storages,
                                    )"
                                    :key="storage.id"
                                >
                                    <span class="text-foreground">{{
                                        storage.name
                                    }}</span>
                                    ·
                                    {{
                                        $t(':count servers', {
                                            count: String(serverCount(storage)),
                                        })
                                    }}
                                    <template v-if="storage.disk_guessed">
                                        ({{ $t('estimated') }})
                                    </template>
                                </li>
                            </ul>
                        </td>
                        <td class="px-3 py-2 text-xs" data-test="disk-smart">
                            <span
                                :class="
                                    disk.smart_state === 'unsupported'
                                        ? 'text-muted-foreground'
                                        : disk.smart_state === 'failed'
                                          ? 'text-status-warning-text'
                                          : ''
                                "
                                >{{ $t(smartLabel(disk)) }}</span
                            >
                            <ul class="text-muted-foreground">
                                <li
                                    v-for="counter in diskCounters(
                                        disk,
                                        formatBytes,
                                        formatNumber,
                                    )"
                                    :key="counter.key"
                                    :class="{
                                        'font-medium text-status-warning-text':
                                            counter.trouble,
                                    }"
                                >
                                    {{
                                        $t(counter.key, {
                                            value: counter.value,
                                        })
                                    }}
                                </li>
                                <li
                                    v-if="
                                        disk.smart_state === 'failed' &&
                                        disk.smart_read_at
                                    "
                                >
                                    {{
                                        $t('Last read :time', {
                                            time: formatDateTime(
                                                disk.smart_read_at,
                                            ),
                                        })
                                    }}
                                </li>
                            </ul>
                        </td>
                        <td
                            class="px-3 py-2 whitespace-nowrap tabular-nums"
                            :class="temperatureTone(disk.temperature_celsius)"
                            data-test="disk-temperature"
                        >
                            {{
                                disk.temperature_celsius === null
                                    ? '—'
                                    : `${disk.temperature_celsius} °C`
                            }}
                        </td>
                        <td
                            class="px-3 py-2 whitespace-nowrap tabular-nums"
                            data-test="disk-life"
                        >
                            {{
                                disk.wearout === null
                                    ? $t(lifeLabel(disk))
                                    : formatPercent(disk.wearout)
                            }}
                        </td>
                        <td class="px-3 py-2">
                            <div class="flex items-center gap-1">
                                <StatusBadge
                                    :tone="healthTone[disk.health]"
                                    :label="healthLabel[disk.health]"
                                />
                                <DeletePrompt
                                    v-if="!disk.is_present"
                                    :submit="
                                        (finish) =>
                                            forgetMissingDisk(disk, finish)
                                    "
                                    :name="disk.devpath"
                                    description="Only the panel forgets this disk, e.g. after it was replaced. Nothing is changed on Proxmox."
                                />
                            </div>
                            <HealthProblems :problems="disk.health_problems" />
                            <p
                                v-if="disk.missing_since"
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                {{
                                    $t('Missing since :time', {
                                        time: formatDateTime(
                                            disk.missing_since,
                                        ),
                                    })
                                }}
                            </p>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
