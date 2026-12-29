<script setup lang="ts">
import {
    useDeviceStorages,
    useFormatters,
    type DeviceStoragesProps,
} from '@proxmotion/theme-sdk';
import StatusBadge from './StatusBadge.vue';

const props = defineProps<DeviceStoragesProps>();
const { rows, editing, form, edit, toggle, save } = useDeviceStorages(props);
const { formatBytes, formatPercent } = useFormatters();
</script>

<template>
    <section class="grid gap-3">
        <h2>{{ $t('Storages on this device') }}</h2>
        <p>
            {{
                $t(
                    'NFS and SMB storages of Proxmox at the address of this device, and those chosen by hand.',
                )
            }}
        </p>
        <p v-if="!rows.length">
            {{ $t('No storage of Proxmox uses this device.') }}
        </p>
        <article
            v-for="row in rows"
            :key="row.id"
            class="grid gap-1 border-t pt-3"
        >
            <h3 class="flex flex-wrap items-center gap-2 wrap-anywhere">
                {{ row.name }}
                <StatusBadge v-bind="row.badge" />
            </h3>
            <p>{{ row.cluster }} · {{ row.protocol }}</p>
            <p class="font-mono text-xs wrap-anywhere">
                {{ row.server ?? '—' }} {{ row.target }}
            </p>
            <p v-if="row.unreachable.length" class="wrap-anywhere">
                {{
                    $t('Not reachable from: :nodes', {
                        nodes: row.unreachable.join(', '),
                    })
                }}
            </p>
            <p v-if="row.total_bytes !== null">
                {{ formatBytes(row.used_bytes ?? 0) }} /
                {{ formatBytes(row.total_bytes) }}
                <template v-if="row.percent !== null">
                    ({{ formatPercent(row.percent) }})
                </template>
            </p>
            <p>
                {{ $t('Servers: :count', { count: String(row.servers) }) }} ·
                {{ $t('Backups: :count', { count: String(row.backups) }) }} ·
                {{ $t('Backup jobs: :count', { count: String(row.jobs) }) }}
            </p>
            <p v-if="row.chosen">{{ $t('Chosen by hand') }}</p>
        </article>

        <template v-if="choices?.length">
            <form v-if="editing" class="grid gap-2" @submit.prevent="save">
                <p>
                    {{
                        $t(
                            'Tick the storages that lie on this device under another address, such as a second network card. Those at its own address are found by themselves.',
                        )
                    }}
                </p>
                <label
                    v-for="choice in choices"
                    :key="choice.id"
                    class="flex items-start gap-2"
                >
                    <input
                        type="checkbox"
                        :checked="form.storages.includes(choice.id)"
                        @change="
                            toggle(
                                choice.id,
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />
                    <span class="min-w-0 wrap-anywhere">{{
                        choice.label
                    }}</span>
                </label>
                <p v-if="form.errors.storages" role="alert">
                    {{ form.errors.storages }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <button type="submit" :disabled="form.processing">
                        {{ $t('Save') }}
                    </button>
                    <button type="button" @click="editing = false">
                        {{ $t('Cancel') }}
                    </button>
                </div>
            </form>
            <div v-else>
                <button type="button" data-test="choose-storages" @click="edit">
                    {{ $t('Choose storages') }}
                </button>
            </div>
        </template>
    </section>
</template>
