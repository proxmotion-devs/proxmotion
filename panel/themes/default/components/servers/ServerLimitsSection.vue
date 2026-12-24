<script setup lang="ts">
import { RotateCcw } from '@lucide/vue';
import { useServerLimits, type ServerLimitsProps } from '@proxmotion/theme-sdk';
import FormDialog from '@/components/admin/FormDialog.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

/** Every limit of the server next to its package's (docs/adr/0090). */
const props = defineProps<ServerLimitsProps>();
const { rows, follow, pending, busy, open, form, canReset, reset } =
    useServerLimits(props);
</script>

<template>
    <section
        class="flex flex-col gap-3 rounded-xl border p-4"
        data-test="server-limits"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="font-medium">{{ $t('Rights and limits') }}</h2>
                <p class="text-xs text-muted-foreground">
                    {{ $t('Package') }}: {{ limits.package ?? $t('Custom') }} ·
                    {{ $t('Billing system') }}:
                    {{ limits.billing_system ?? '—' }}
                    <template v-if="limits.external_id">
                        ({{ limits.external_id }})</template
                    >
                </p>
            </div>
            <Button
                v-if="canReset"
                variant="outline"
                size="sm"
                :disabled="disabled"
                data-test="limits-reset"
                @click="open = true"
            >
                <RotateCcw class="h-4 w-4" />
                {{ $t('Reset to the package') }}
            </Button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-xs text-muted-foreground">
                    <tr class="border-b">
                        <th class="py-2 pr-4 font-medium">{{ $t('Limit') }}</th>
                        <th class="py-2 pr-4 font-medium">
                            {{ $t('This server') }}
                        </th>
                        <th class="py-2 pr-4 font-medium">
                            {{ $t('Package') }}
                        </th>
                        <th class="py-2 font-medium">{{ $t('Source') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="row in rows"
                        :key="row.key"
                        :data-test="`limit-${row.key}`"
                    >
                        <td class="py-2 pr-4">{{ row.label }}</td>
                        <td class="py-2 pr-4 font-medium tabular-nums">
                            {{ row.value }}
                        </td>
                        <td
                            class="py-2 pr-4 text-muted-foreground tabular-nums"
                        >
                            {{ row.packageValue }}
                        </td>
                        <td class="py-2">
                            <span
                                class="flex flex-wrap items-center gap-2 whitespace-nowrap"
                            >
                                <StatusBadge
                                    :tone="row.custom ? 'warning' : 'neutral'"
                                    :label="row.sourceLabel"
                                />
                                <Button
                                    v-if="row.canFollow"
                                    variant="ghost"
                                    size="sm"
                                    :disabled="pending !== null"
                                    @click="follow(row.key)"
                                >
                                    <Spinner v-if="busy(row.key)" />
                                    {{ $t('Follow the package') }}
                                </Button>
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <FormDialog
            v-model:open="open"
            title="Reset to the package?"
            description="The server gets the package's CPU, memory, speeds, traffic, limits and slots again. Its IP addresses are kept, a smaller disk grows for good while a larger one stays, and no snapshot or backup is deleted. CPU and memory change at the next restart."
            submit-label="Reset to the package"
            :processing="form.processing"
            :submit-disabled="disabled"
            @submit="reset"
        />
    </section>
</template>
