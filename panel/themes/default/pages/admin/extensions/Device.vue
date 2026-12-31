<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    deviceStatus,
    eventSeverities,
    overview,
    useExtensionDevice,
    useFormatters,
    useLocale,
    type ExtensionDeviceProps,
} from '@proxmotion/theme-sdk';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import ConfirmDialog from '@/components/admin/ConfirmDialog.vue';
import ExtensionDeviceForm from '@/components/admin/ExtensionDeviceForm.vue';
import ExtensionDeviceLimits from '@/components/admin/ExtensionDeviceLimits.vue';
import ExtensionDeviceParts from '@/components/admin/ExtensionDeviceParts.vue';
import ExtensionDeviceStorages from '@/components/admin/ExtensionDeviceStorages.vue';
import ExtensionDeviceTroubles from '@/components/admin/ExtensionDeviceTroubles.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import UsageChart from '@/components/servers/UsageChart.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

/** One device: what it reported last and its history (docs/adr/0109 §9). */
const props = defineProps<ExtensionDeviceProps>();
const {
    pending,
    busy,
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
    gaps,
    scale,
    timeFormat,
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
const { healthLabel, healthTone } = overview;
const { formatDateTime, formatNumber, formatPercent } = useFormatters();
const { t } = useLocale();
const metricOptions = computed(() =>
    props.device.metrics.map(({ key, label }) => ({ value: key, label })),
);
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

    <div class="flex min-w-0 flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-xl font-semibold wrap-anywhere">
                        {{ device.name }}
                    </h1>
                    <StatusBadge
                        v-if="device.read_at"
                        :tone="healthTone[device.health]"
                        :label="healthLabel[device.health]"
                    />
                    <StatusBadge v-bind="deviceStatus(device)" />
                </div>
                <p class="text-sm wrap-anywhere text-muted-foreground">
                    {{ device.host }}:{{ device.port }}
                    <template v-if="device.node">
                        · {{ device.node.name }}
                    </template>
                    <template v-else-if="device.location">
                        · {{ device.location.name }}
                    </template>
                    <template v-if="device.responsible">
                        ·
                        {{
                            $t('Responsible: :name', {
                                name: device.responsible.name,
                            })
                        }}
                    </template>
                </p>
                <p class="text-xs text-muted-foreground">
                    {{
                        device.read_at
                            ? $t('Read :time', {
                                  time: formatDateTime(device.read_at),
                              })
                            : $t('Not read yet')
                    }}
                </p>
                <p
                    v-if="availability.length"
                    class="text-xs text-muted-foreground"
                >
                    {{ $t('Answered readings') }}:
                    <template
                        v-for="(item, index) in availability"
                        :key="item.label"
                        ><template v-if="index"> · </template
                        >{{ $t(item.label) }}
                        {{ formatPercent(item.value) }}</template
                    >
                </p>
            </div>
            <div v-if="manage" class="flex flex-wrap gap-2">
                <Button
                    type="button"
                    :disabled="!readable || pending !== null"
                    data-test="read"
                    @click="readNow"
                >
                    <Spinner v-if="device.reading || busy('read')" />
                    {{ $t(device.reading ? 'Reading…' : 'Read now') }}
                </Button>
                <Button
                    v-if="form"
                    type="button"
                    variant="outline"
                    data-test="edit"
                    @click="edit"
                >
                    {{ $t('Edit') }}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    class="text-destructive hover:text-destructive"
                    :disabled="pending !== null"
                    data-test="delete"
                    @click="askRemove"
                >
                    {{ $t('Delete') }}
                </Button>
            </div>
        </div>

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

        <Notice v-if="extension.state !== 'ready'">
            {{
                $t(
                    extension.state === 'disabled'
                        ? 'The extension is disabled: its devices are not read.'
                        : 'The extension is uninstalled: this is what it read last.',
                )
            }}
        </Notice>
        <Notice v-if="device.error" tone="danger">
            <p class="wrap-anywhere">{{ device.error }}</p>
            <p v-if="device.read_at">
                {{ $t('What is shown below is from the last good reading.') }}
            </p>
        </Notice>

        <ExtensionDeviceParts :parts="parts" />

        <section
            v-if="device.metrics.length"
            class="grid min-w-0 grid-cols-1 gap-3"
        >
            <Heading variant="small" title="History" />
            <div class="grid grid-cols-1 gap-3 rounded-xl border p-4">
                <div class="flex flex-wrap gap-2">
                    <NativeSelect
                        v-model="metric"
                        class="w-auto max-w-full min-w-0"
                        :options="metricOptions"
                        :aria-label="$t('Figure')"
                    />
                    <NativeSelect
                        v-model="range"
                        class="w-auto max-w-full min-w-0"
                        :options="
                            ranges.map((item) => ({
                                value: item.value,
                                label: t(item.label),
                            }))
                        "
                        :aria-label="$t('Range')"
                    />
                </div>
                <div v-if="failed" class="flex flex-wrap items-center gap-3">
                    <p role="alert" class="text-sm text-destructive">
                        {{ $t('The history could not be loaded.') }}
                    </p>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        @click="load"
                    >
                        {{ $t('Retry') }}
                    </Button>
                </div>
                <p
                    v-else-if="points.length === 0"
                    role="status"
                    class="text-sm text-muted-foreground"
                >
                    {{
                        $t(
                            loading
                                ? 'Loading…'
                                : 'Nothing was read in this range.',
                        )
                    }}
                </p>
                <template v-else-if="shown">
                    <UsageChart
                        type="line"
                        :points="points"
                        :series="[
                            {
                                key: 'value',
                                label: shown.label,
                                color: 'series-1',
                            },
                        ]"
                        :from="from"
                        :to="to"
                        :gap-ms="gapMs"
                        :gaps="gaps"
                        :scale="scale"
                        :format="(value) => formatMetric(value, shown!.unit)"
                        :time-format="timeFormat"
                    />
                    <p v-if="extremes" class="text-sm text-muted-foreground">
                        {{
                            $t('Lowest :low, highest :high', {
                                low: formatMetric(extremes.low, shown.unit),
                                high: formatMetric(extremes.high, shown.unit),
                            })
                        }}
                    </p>
                </template>
            </div>
        </section>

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
            <p
                v-if="!device.events.length"
                class="px-4 pb-3 text-sm text-muted-foreground"
            >
                {{ $t('The log is empty.') }}
            </p>
            <ul
                v-else
                class="max-h-96 divide-y overflow-y-auto border-t"
                tabindex="0"
                :aria-label="$t('Event log of the device')"
            >
                <li
                    v-for="(event, index) in device.events"
                    :key="index"
                    class="flex flex-wrap items-start gap-x-3 gap-y-1 p-3 text-sm"
                >
                    <StatusBadge v-bind="eventSeverities[event.severity]" />
                    <span class="text-muted-foreground tabular-nums">{{
                        event.time
                            ? formatDateTime(event.time)
                            : $t('Time unknown')
                    }}</span>
                    <span
                        class="min-w-0 basis-full wrap-anywhere sm:flex-1 sm:basis-0"
                        >{{ event.message }}</span
                    >
                </li>
            </ul>
        </details>

        <ExtensionDeviceForm
            v-if="editing && form"
            :extension="extension.key"
            :options="form"
            :certificate="certificate"
            :device="device"
            @close="editing = false"
        />
        <ConfirmDialog
            v-model:open="removing"
            title="Delete device"
            :description="
                $t(
                    'Delete :name with everything read from it? This cannot be undone. Nothing is changed on the device.',
                    { name: device.name },
                )
            "
            confirm-label="Delete"
            destructive
            @confirm="remove"
        />
    </div>
</template>
