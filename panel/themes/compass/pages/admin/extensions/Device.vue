<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    deviceStatus,
    eventSeverities,
    overview,
    screenLinks,
    useExtensionDevice,
    useFormatters,
    type ExtensionDeviceProps,
} from '@proxmotion/theme-sdk';
import { computed } from 'vue';
import ExtensionDeviceForm from '../../../components/admin/ExtensionDeviceForm.vue';
import ExtensionDeviceLimits from '../../../components/admin/ExtensionDeviceLimits.vue';
import ExtensionDeviceStorages from '../../../components/admin/ExtensionDeviceStorages.vue';
import ExtensionDeviceTroubles from '../../../components/admin/ExtensionDeviceTroubles.vue';
import StatusBadge from '../../../components/admin/StatusBadge.vue';

const props = defineProps<ExtensionDeviceProps>();
const {
    pending,
    editing,
    removing,
    metric,
    range,
    ranges,
    shown,
    loading,
    failed,
    load,
    from,
    to,
    gapMs,
    points,
    extremes,
    about,
    availability,
    kinds,
    formatMetric,
    readable,
    readNow,
    edit,
    askRemove,
    remove,
} = useExtensionDevice(props);
const { healthLabel, healthTone, linePath } = overview;
const { formatDateTime, formatNumber, formatPercent } = useFormatters();
const line = computed(() => {
    const { low, high } = extremes.value ?? { low: 0, high: 1 };
    const span = high - low || 1;

    return linePath(
        points.value,
        (point) => point.values.value,
        (time) => ((time - from.value) / (to.value - from.value)) * 600,
        (value) => 116 - ((value - low) / span) * 112,
        gapMs.value,
    );
});
</script>

<template>
    <Head :title="device.name" />
    <section data-compass="extensions/Device" class="compass-panel grid gap-4">
        <h1 class="flex flex-wrap items-center gap-2 wrap-anywhere">
            {{ device.name }}
            <StatusBadge
                v-if="device.read_at"
                :tone="healthTone[device.health]"
                :label="healthLabel[device.health]"
            />
            <StatusBadge v-bind="deviceStatus(device)" />
        </h1>
        <p class="wrap-anywhere">
            {{ device.host }}:{{ device.port }}
            <template v-if="device.node"> · {{ device.node.name }}</template>
            <template v-else-if="device.location">
                · {{ device.location.name }}</template
            >
            <template v-if="device.responsible">
                ·
                {{
                    $t('Responsible: :name', { name: device.responsible.name })
                }}
            </template>
        </p>
        <p>
            {{
                device.read_at
                    ? $t('Read :time', { time: formatDateTime(device.read_at) })
                    : $t('Not read yet')
            }}
        </p>
        <p v-if="availability.length">
            {{ $t('Answered readings') }}:
            <template v-for="(item, index) in availability" :key="item.label"
                ><template v-if="index"> · </template>{{ $t(item.label) }}
                {{ formatPercent(item.value) }}</template
            >
        </p>
        <p v-if="extension.state !== 'ready'">
            {{
                $t(
                    extension.state === 'disabled'
                        ? 'The extension is disabled: its devices are not read.'
                        : 'The extension is uninstalled: this is what it read last.',
                )
            }}
        </p>
        <div v-if="device.error" role="alert" class="wrap-anywhere">
            <p class="text-destructive">{{ device.error }}</p>
            <p v-if="device.read_at">
                {{ $t('What is shown below is from the last good reading.') }}
            </p>
        </div>

        <template v-if="manage">
            <div v-if="removing" class="grid gap-2">
                <p role="alert">
                    {{
                        $t(
                            'Delete :name with everything read from it? This cannot be undone. Nothing is changed on the device.',
                            { name: device.name },
                        )
                    }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" @click="remove">
                        {{ $t('Delete') }}
                    </button>
                    <button type="button" @click="removing = false">
                        {{ $t('Cancel') }}
                    </button>
                </div>
            </div>
            <ExtensionDeviceForm
                v-else-if="editing && form"
                :extension="extension.key"
                :options="form"
                :certificate="certificate"
                :device="device"
                @close="editing = false"
            />
            <div v-else class="flex flex-wrap gap-2">
                <button
                    type="button"
                    :disabled="!readable || pending !== null"
                    @click="readNow"
                >
                    {{ $t(device.reading ? 'Reading…' : 'Read now') }}
                </button>
                <button v-if="form" type="button" @click="edit">
                    {{ $t('Edit') }}
                </button>
                <button
                    type="button"
                    :disabled="pending !== null"
                    @click="askRemove"
                >
                    {{ $t('Delete') }}
                </button>
            </div>
        </template>

        <dl v-if="about.length" class="grid gap-2 sm:grid-cols-2">
            <div v-for="fact in about" :key="fact.label">
                <dt>{{ $t(fact.label) }}</dt>
                <dd class="wrap-anywhere">{{ fact.value }}</dd>
            </div>
        </dl>

        <template v-if="device.components.length">
            <h2>{{ $t('Parts') }}</h2>
            <article
                v-for="part in device.components"
                :key="`${part.kind}/${part.id}`"
                class="grid gap-1 border-t pt-3"
            >
                <h3 class="flex flex-wrap items-center gap-2 wrap-anywhere">
                    {{ part.label }}
                    <StatusBadge
                        :tone="healthTone[part.health]"
                        :label="healthLabel[part.health]"
                    />
                </h3>
                <p>{{ $t(kinds[part.kind] ?? 'Other') }}</p>
                <p v-if="part.problem" class="wrap-anywhere">
                    {{ part.problem }}
                </p>
                <p
                    v-for="(detail, index) in part.details"
                    :key="index"
                    class="wrap-anywhere"
                >
                    {{ detail.label }}:
                    {{
                        typeof detail.value === 'boolean'
                            ? $t(detail.value ? 'Yes' : 'No')
                            : typeof detail.value === 'number'
                              ? formatNumber(detail.value)
                              : detail.value
                    }}
                </p>
            </article>
        </template>

        <template v-if="device.metrics.length">
            <h2>{{ $t('Figures') }}</h2>
            <dl class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                <div v-for="item in device.metrics" :key="item.key">
                    <dt class="wrap-anywhere">{{ item.label }}</dt>
                    <dd>{{ formatMetric(item.value, item.unit) }}</dd>
                </div>
            </dl>
            <div class="flex flex-wrap gap-2">
                <select v-model="metric" :aria-label="$t('Figure')">
                    <option
                        v-for="item in device.metrics"
                        :key="item.key"
                        :value="item.key"
                    >
                        {{ item.label }}
                    </option>
                </select>
                <select v-model="range" :aria-label="$t('Range')">
                    <option
                        v-for="item in ranges"
                        :key="item.value"
                        :value="item.value"
                    >
                        {{ $t(item.label) }}
                    </option>
                </select>
            </div>
            <p v-if="failed" role="alert">
                {{ $t('The history could not be loaded.') }}
                <button type="button" @click="load">{{ $t('Retry') }}</button>
            </p>
            <p v-else-if="points.length === 0" role="status">
                {{
                    $t(loading ? 'Loading…' : 'Nothing was read in this range.')
                }}
            </p>
            <template v-else-if="shown && extremes">
                <svg
                    viewBox="0 0 600 120"
                    preserveAspectRatio="none"
                    class="h-32 w-full"
                    role="img"
                    :aria-label="shown.label"
                >
                    <path
                        :d="line"
                        fill="none"
                        stroke="var(--series-1)"
                        stroke-width="2"
                        vector-effect="non-scaling-stroke"
                    />
                </svg>
                <p>
                    {{
                        $t('Lowest :low, highest :high', {
                            low: formatMetric(extremes.low, shown.unit),
                            high: formatMetric(extremes.high, shown.unit),
                        })
                    }}
                </p>
            </template>
        </template>
        <ExtensionDeviceLimits
            v-if="device.metrics.length || device.limits.length"
            :extension="extension.key"
            :device="device"
            :manage="manage"
        />

        <ExtensionDeviceStorages
            v-if="storages"
            :extension="extension.key"
            :device="device.uuid"
            :storages="storages"
            :choices="storage_choices"
        />
        <ExtensionDeviceTroubles v-if="troubles.length" :troubles="troubles" />
        <template v-if="device.events">
            <h2>{{ $t('Event log of the device') }}</h2>
            <p>
                {{
                    $t(
                        'The newest entries in the words and by the clock of the device. They do not change its health.',
                    )
                }}
            </p>
            <p v-if="!device.events.length">{{ $t('The log is empty.') }}</p>
            <article
                v-for="(event, index) in device.events"
                :key="index"
                class="grid gap-1 border-t pt-3"
            >
                <p class="flex flex-wrap items-center gap-2">
                    <StatusBadge v-bind="eventSeverities[event.severity]" />
                    {{
                        event.time
                            ? formatDateTime(event.time)
                            : $t('Time unknown')
                    }}
                </p>
                <p class="wrap-anywhere">{{ event.message }}</p>
            </article>
        </template>
    </section>
</template>
