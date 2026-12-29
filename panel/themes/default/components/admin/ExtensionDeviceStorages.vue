<script setup lang="ts">
import {
    useDeviceStorages,
    useFormatters,
    type DeviceStoragesProps,
} from '@proxmotion/theme-sdk';
import Heading from '@/components/Heading.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';

/** Which storages of Proxmox lie on the device (docs/adr/0109 §16). */
const props = defineProps<DeviceStoragesProps>();
const { rows, editing, form, edit, toggle, save } = useDeviceStorages(props);
const { formatBytes, formatPercent } = useFormatters();
</script>

<template>
    <section class="grid gap-3">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                variant="small"
                title="Storages on this device"
                description="NFS and SMB storages of Proxmox at the address of this device, and those chosen by hand."
            />
            <Button
                v-if="choices?.length"
                type="button"
                variant="outline"
                size="sm"
                data-test="choose-storages"
                @click="edit"
            >
                {{ $t('Choose storages') }}
            </Button>
        </div>
        <p v-if="!rows.length" class="text-sm text-muted-foreground">
            {{ $t('No storage of Proxmox uses this device.') }}
        </p>
        <ul v-else class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            <li
                v-for="row in rows"
                :key="row.id"
                class="grid content-start gap-1 rounded-lg border p-4 text-sm"
            >
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <h3 class="min-w-0 font-medium wrap-anywhere">
                        {{ row.name }}
                    </h3>
                    <StatusBadge v-bind="row.badge" />
                </div>
                <p class="text-muted-foreground">
                    {{ row.cluster }} · {{ row.protocol }}
                </p>
                <p class="font-mono text-xs wrap-anywhere">
                    {{ row.server ?? '—' }} {{ row.target }}
                </p>
                <p
                    v-if="row.unreachable.length"
                    class="wrap-anywhere text-status-danger-text"
                >
                    {{
                        $t('Not reachable from: :nodes', {
                            nodes: row.unreachable.join(', '),
                        })
                    }}
                </p>
                <p v-if="row.total_bytes !== null" class="tabular-nums">
                    {{ formatBytes(row.used_bytes ?? 0) }} /
                    {{ formatBytes(row.total_bytes) }}
                    <template v-if="row.percent !== null">
                        ({{ formatPercent(row.percent) }})
                    </template>
                </p>
                <p>
                    {{ $t('Servers: :count', { count: String(row.servers) }) }}
                    ·
                    {{ $t('Backups: :count', { count: String(row.backups) }) }}
                    ·
                    {{ $t('Backup jobs: :count', { count: String(row.jobs) }) }}
                </p>
                <p v-if="row.chosen" class="text-xs text-muted-foreground">
                    {{ $t('Chosen by hand') }}
                </p>
            </li>
        </ul>

        <FormDialog
            v-if="editing && choices"
            :open="editing"
            title="Choose storages"
            description="Tick the storages that lie on this device under another address, such as a second network card. Those at its own address are found by themselves."
            submit-label="Save"
            :processing="form.processing"
            @update:open="editing = $event"
            @submit="save"
        >
            <label
                v-for="choice in choices"
                :key="choice.id"
                class="flex items-start gap-2 text-sm"
            >
                <Checkbox
                    class="mt-0.5"
                    :model-value="form.storages.includes(choice.id)"
                    @update:model-value="toggle(choice.id, $event === true)"
                />
                <span class="min-w-0 wrap-anywhere">{{ choice.label }}</span>
            </label>
            <p
                v-if="form.errors.storages"
                role="alert"
                class="text-sm text-destructive"
            >
                {{ form.errors.storages }}
            </p>
        </FormDialog>
    </section>
</template>
