<script setup lang="ts">
import {
    overview,
    useDeviceLimits,
    type DeviceLimitsProps,
} from '@proxmotion/theme-sdk';
import Heading from '@/components/Heading.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

/** Limits of the figures of a device (docs/adr/0109 §15). */
const props = defineProps<DeviceLimitsProps>();
const {
    bounds,
    editing,
    form,
    figures,
    unit,
    choose,
    edit,
    cancel,
    submit,
    remove,
    shown,
} = useDeviceLimits(props);
const { healthLabel, healthTone } = overview;
</script>

<template>
    <section class="grid gap-3">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <Heading
                variant="small"
                title="Limits"
                description="A figure beyond its limit changes the health of the device and sends the usual alert."
            />
            <Button
                v-if="manage && figures.length"
                type="button"
                size="sm"
                variant="outline"
                data-test="add-limit"
                @click="edit(figures[0].key)"
            >
                {{ $t('Set limits') }}
            </Button>
        </div>
        <p v-if="!device.limits.length" class="text-sm text-muted-foreground">
            {{ $t('No limits are set.') }}
        </p>
        <ul v-else class="divide-y rounded-lg border">
            <li
                v-for="limit in device.limits"
                :key="limit.key"
                class="flex flex-wrap items-center justify-between gap-3 p-3 text-sm"
            >
                <div class="min-w-0">
                    <p
                        class="flex flex-wrap items-center gap-2 font-medium wrap-anywhere"
                    >
                        {{ limit.label }}
                        <StatusBadge
                            v-if="limit.health"
                            :tone="healthTone[limit.health]"
                            :label="healthLabel[limit.health]"
                        />
                        <StatusBadge
                            v-if="!limit.reported"
                            tone="neutral"
                            label="Not reported"
                        />
                    </p>
                    <p class="text-muted-foreground">
                        <span
                            v-for="bound in shown(limit)"
                            :key="bound.key"
                            class="mr-3 inline-block"
                        >
                            {{ $t(bound.label) }}: {{ bound.value }}
                        </span>
                    </p>
                </div>
                <div v-if="manage" class="flex gap-2">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        @click="edit(limit.key)"
                    >
                        {{ $t('Edit') }}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        :disabled="form.processing"
                        @click="remove(limit.key)"
                    >
                        {{ $t('Remove') }}
                    </Button>
                </div>
            </li>
        </ul>

        <FormDialog
            :open="editing"
            title="Set limits"
            description="Leave a field empty to not watch it. The limits apply from the next reading on."
            :processing="form.processing"
            submit-label="Save"
            @update:open="(open) => open || cancel()"
            @submit="submit"
        >
            <FormField
                label="Figure"
                for="limit-metric"
                :error="form.errors.metric"
            >
                <NativeSelect
                    id="limit-metric"
                    :model-value="form.metric"
                    :options="
                        figures.map(({ key, label }) => ({ value: key, label }))
                    "
                    @update:model-value="(key) => choose(String(key))"
                />
            </FormField>
            <div class="grid gap-4 sm:grid-cols-2">
                <FormField
                    v-for="bound in bounds"
                    :key="bound.key"
                    :label="bound.label"
                    :for="`limit-${bound.key}`"
                    :error="form.errors[bound.key]"
                >
                    <div class="flex items-center gap-2">
                        <Input
                            :id="`limit-${bound.key}`"
                            v-model.number="form[bound.key]"
                            type="number"
                            step="any"
                        />
                        <span
                            v-if="unit"
                            class="text-sm text-muted-foreground"
                            >{{ unit }}</span
                        >
                    </div>
                </FormField>
            </div>
        </FormDialog>
    </section>
</template>
