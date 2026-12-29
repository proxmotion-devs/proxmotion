<script setup lang="ts">
import {
    overview,
    useDeviceLimits,
    type DeviceLimitsProps,
} from '@proxmotion/theme-sdk';
import StatusBadge from './StatusBadge.vue';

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
    <h2>{{ $t('Limits') }}</h2>
    <p>
        {{
            $t(
                'A figure beyond its limit changes the health of the device and sends the usual alert.',
            )
        }}
    </p>
    <p v-if="!device.limits.length">{{ $t('No limits are set.') }}</p>
    <article
        v-for="limit in device.limits"
        :key="limit.key"
        class="grid gap-1 border-t pt-3"
    >
        <h3 class="flex flex-wrap items-center gap-2 wrap-anywhere">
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
        </h3>
        <p v-for="bound in shown(limit)" :key="bound.key">
            {{ $t(bound.label) }}: {{ bound.value }}
        </p>
        <div v-if="manage" class="flex flex-wrap gap-2">
            <button type="button" @click="edit(limit.key)">
                {{ $t('Edit') }}
            </button>
            <button
                type="button"
                :disabled="form.processing"
                @click="remove(limit.key)"
            >
                {{ $t('Remove') }}
            </button>
        </div>
    </article>
    <form
        v-if="editing"
        class="grid gap-3 border-t pt-4"
        @submit.prevent="submit"
    >
        <p>
            {{
                $t(
                    'Leave a field empty to not watch it. The limits apply from the next reading on.',
                )
            }}
        </p>
        <label class="grid gap-1">
            {{ $t('Figure') }}
            <select
                :value="form.metric"
                @change="choose(($event.target as HTMLSelectElement).value)"
            >
                <option
                    v-for="figure in figures"
                    :key="figure.key"
                    :value="figure.key"
                >
                    {{ figure.label }}
                </option>
            </select>
        </label>
        <label v-for="bound in bounds" :key="bound.key" class="grid gap-1">
            {{ $t(bound.label) }} {{ unit ? `(${unit})` : '' }}
            <input v-model.number="form[bound.key]" type="number" step="any" />
            <span v-if="form.errors[bound.key]" role="alert">{{
                form.errors[bound.key]
            }}</span>
        </label>
        <div class="flex flex-wrap gap-2">
            <button type="submit" :disabled="form.processing">
                {{ $t('Save') }}
            </button>
            <button type="button" @click="cancel">{{ $t('Cancel') }}</button>
        </div>
    </form>
    <div v-else-if="manage && figures.length">
        <button type="button" @click="edit(figures[0].key)">
            {{ $t('Set limits') }}
        </button>
    </div>
</template>
