<script setup lang="ts">
import {
    useFormatters,
    overview,
    type OvercommitCapacity,
} from '@proxmotion/theme-sdk';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import FormField from '@/components/admin/FormField.vue';
import Notice from '@/components/admin/Notice.vue';
import { Input } from '@/components/ui/input';

/**
 * Over-commit as percentages (100 % = what the hardware has), with what the
 * node or cluster then offers next to what its servers already booked.
 */
const props = defineProps<{
    capacity: OvercommitCapacity;
    errors?: { cpu?: string; memory?: string; disk?: string };
}>();

const cpu = defineModel<number>('cpu', { required: true });
const memory = defineModel<number>('memory', { required: true });
const disk = defineModel<number>('disk', { required: true });

const rows = computed(() =>
    overcommitRows(props.capacity, {
        cpu: cpu.value,
        memory: memory.value,
        disk: disk.value,
    }),
);

const format = (key: 'cpu' | 'memory' | 'disk', value: number | null) =>
    value === null
        ? '—'
        : key === 'cpu'
          ? trans(':count vCPU', {
                count: formatNumber(Math.round(value * 10) / 10),
            })
          : formatMib(Math.max(0, value));

const labels = {
    cpu: 'CPU',
    memory: 'Memory',
    disk: 'Disk',
} as const;

const overbooked = computed(() =>
    rows.value.filter((row) => row.free !== null && row.free < 0),
);
const { formatMib, formatNumber } = useFormatters();
const { overcommitRows } = overview;
</script>

<template>
    <div class="grid gap-4 sm:grid-cols-3">
        <FormField
            label="CPU (%)"
            for="cpu_overcommit"
            :error="errors?.cpu"
            hint="100 % = one vCPU per core."
        >
            <Input
                id="cpu_overcommit"
                v-model.number="cpu"
                type="number"
                min="10"
                max="3200"
                step="10"
                required
            />
        </FormField>
        <FormField
            label="Memory (%)"
            for="memory_overcommit"
            :error="errors?.memory"
            hint="Keep at 100 % unless you know why."
        >
            <Input
                id="memory_overcommit"
                v-model.number="memory"
                type="number"
                min="10"
                max="400"
                step="5"
                required
            />
        </FormField>
        <FormField
            label="Disk (%)"
            for="disk_overcommit"
            :error="errors?.disk"
            hint="Above 100 % only with thin storage."
        >
            <Input
                id="disk_overcommit"
                v-model.number="disk"
                type="number"
                min="10"
                max="1000"
                step="10"
                required
            />
        </FormField>
    </div>

    <div class="overflow-x-auto rounded-lg border">
        <table class="w-full text-sm" data-test="overcommit-preview">
            <thead class="bg-muted/50 text-left text-muted-foreground">
                <tr>
                    <th class="px-3 py-2 font-medium"></th>
                    <th class="px-3 py-2 font-medium">
                        {{ $t('Hardware') }}
                    </th>
                    <th class="px-3 py-2 font-medium">
                        {{ $t('Can be sold') }}
                    </th>
                    <th class="px-3 py-2 font-medium">{{ $t('Booked') }}</th>
                    <th class="px-3 py-2 font-medium">{{ $t('Left') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in rows" :key="row.key" class="border-t">
                    <td class="px-3 py-2 font-medium">
                        {{ $t(labels[row.key]) }}
                    </td>
                    <td class="px-3 py-2">
                        {{ format(row.key, row.hardware) }}
                    </td>
                    <td class="px-3 py-2">
                        {{ format(row.key, row.sellable) }}
                    </td>
                    <td class="px-3 py-2">{{ format(row.key, row.booked) }}</td>
                    <td
                        class="px-3 py-2"
                        :class="
                            row.free !== null && row.free < 0
                                ? 'font-medium text-destructive'
                                : ''
                        "
                    >
                        {{ format(row.key, row.free) }}
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <Notice v-if="memory > 100" data-test="overcommit-memory-warning">
        {{
            $t(
                'Memory above 100 % sells more than the node has: when servers use what they were sold, Proxmox stops some of them.',
            )
        }}
    </Notice>
    <Notice
        v-if="overbooked.length > 0"
        tone="danger"
        data-test="overcommit-overbooked"
    >
        {{
            $t(
                'More is booked than this allows: no new servers are placed here, the existing ones keep running.',
            )
        }}
    </Notice>
</template>
