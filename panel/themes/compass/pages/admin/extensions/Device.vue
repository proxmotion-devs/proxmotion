<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    deviceStatus,
    eventSeverities,
    overview,
    useExtensionDevice,
    useFormatters,
    type ExtensionDeviceProps,
} from '@proxmotion/theme-sdk';
import { computed } from 'vue';
import ExtensionDeviceForm from '../../../components/admin/ExtensionDeviceForm.vue';
import ExtensionDeviceLimits from '../../../components/admin/ExtensionDeviceLimits.vue';
import ExtensionDeviceParts from '../../../components/admin/ExtensionDeviceParts.vue';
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
    timeFormat,
    gaps,
    scale,
    points,
    extremes,
    about,
    availability,
    parts,
    formatMetric,
    readable,
    readNow,
    edit,
    askRemove,
    remove,
} = useExtensionDevice(props);
const { healthLabel, healthTone, linePath } = overview;
const { formatDate, formatDateTime, formatNumber, formatPercent } =
    useFormatters();
const x = (time: number) =>
    ((time - from.value) / (to.value - from.value)) * 600;
const line = computed(() => {
    const { low, high } = scale.value ?? { low: 0, high: 1 };

    return linePath(
        points.value,
        (point) => point.values.value,
        x,
        (value) =>
            low === high ? 60 : 110 - ((value - low) / (high - low)) * 100,
        gapMs.value,
    );
});
const eventProblems = computed(
    () =>
        props.device.events?.filter(
            (event) =>
                event.severity === 'warning' || event.severity === 'critical',
        ).length ?? 0,
);
</script>

<template>
    <Head :title="device.name" />
    <section
        data-compass="extensions/Device"
        class="compass-panel grid min-w-0 grid-cols-1 gap-4"
    >
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="wrap-anywhere">{{ device.name }}</h1>
            <StatusBadge
                v-if="device.read_at"
                :tone="healthTone[device.health]"
                :label="healthLabel[device.health]"
            />
            <StatusBadge v-bind="deviceStatus(device)" />
        </div>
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

        <dl
            v-if="about.length"
            class="flex flex-wrap gap-x-6 gap-y-2 text-sm wrap-anywhere"
        >
            <div v-for="fact in about" :key="fact.label">
                <dt class="text-xs text-muted-foreground">
                    {{ $t(fact.label) }}
                </dt>
                <dd>{{ fact.value }}</dd>
            </div>
        </dl>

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

        <ExtensionDeviceParts :parts="parts" />

        <template v-if="device.metrics.length">
            <h2>{{ $t('History') }}</h2>
            <div class="flex flex-wrap gap-2">
                <select
                    v-model="metric"
                    class="max-w-full min-w-0"
                    :aria-label="$t('Figure')"
                >
                    <option
                        v-for="item in device.metrics"
                        :key="item.key"
                        :value="item.key"
                    >
                        {{ item.label }}
                    </option>
                </select>
                <select
                    v-model="range"
                    class="max-w-full min-w-0"
                    :aria-label="$t('Range')"
                >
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
                    <rect
                        v-for="gap in gaps"
                        :key="gap.start"
                        :x="x(gap.start)"
                        :width="x(gap.end) - x(gap.start)"
                        height="120"
                        fill="currentColor"
                        fill-opacity="0.1"
                    >
                        <title>
                            {{ $t('No measurements') }} ·
                            {{ formatDate(gap.start, timeFormat) }} –
                            {{ formatDate(gap.end, timeFormat) }}
                        </title>
                    </rect>
                    <path
                        :d="line"
                        stroke-linecap="round"
                        fill="none"
                        stroke="var(--series-1)"
                        stroke-width="2"
                        vector-effect="non-scaling-stroke"
                    />
                </svg>
                <p v-if="gaps.length" class="flex items-center gap-2 text-sm">
                    <span
                        class="inline-block size-3 bg-current opacity-10"
                    ></span>
                    {{ $t('No measurements') }}
                </p>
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
        <details
            v-if="device.events"
            class="rounded-xl border"
            data-test="event-log"
        >
            <summary
                class="cursor-pointer rounded-xl px-4 py-3 hover:bg-muted/40 focus-visible:ring-3 focus-visible:ring-ring/50"
            >
                <h2 class="inline text-base font-medium">
                    {{ $t('Event log of the device') }}
                    <span
                        class="ml-2 text-sm font-normal text-muted-foreground tabular-nums"
                    >
                        {{
                            $t(
                                'Entries: :total · Warning or critical: :count',
                                {
                                    total: formatNumber(device.events.length),
                                    count: formatNumber(eventProblems),
                                },
                            )
                        }}
                    </span>
                </h2>
            </summary>
            <p class="px-4 pb-3 text-sm text-muted-foreground">
                {{
                    $t(
                        'The newest entries in the words and by the clock of the device. They do not change its health.',
                    )
                }}
            </p>
            <p v-if="!device.events.length" class="px-4 pb-3">
                {{ $t('The log is empty.') }}
            </p>
            <article
                v-for="(event, index) in device.events"
                :key="index"
                class="grid gap-1 border-t px-4 py-3"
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
        </details>
    </section>
</template>
