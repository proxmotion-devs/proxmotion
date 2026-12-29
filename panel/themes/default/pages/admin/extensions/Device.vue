<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    deviceStatus,
    eventSeverities,
    overview,
    screenLinks,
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
    timeFormat,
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
const { healthLabel, healthTone } = overview;
const { formatDateTime, formatNumber, formatPercent } = useFormatters();
const { t } = useLocale();
const metricOptions = computed(() =>
    props.device.metrics.map(({ key, label }) => ({ value: key, label })),
);
const text = (value: string | number | boolean) =>
    typeof value === 'boolean'
        ? t(value ? 'Yes' : 'No')
        : typeof value === 'number'
          ? formatNumber(value)
          : value;
</script>

<template>
    <Head :title="device.name" />

    <div class="flex flex-col gap-6 p-4">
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

        <section v-if="about.length" class="rounded-lg border p-4">
            <dl
                class="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[max-content_minmax(0,1fr)] [&_dd]:wrap-anywhere [&_dt]:text-muted-foreground"
            >
                <template v-for="fact in about" :key="fact.label">
                    <dt>{{ $t(fact.label) }}</dt>
                    <dd>{{ fact.value }}</dd>
                </template>
            </dl>
        </section>

        <section v-if="device.components.length" class="grid gap-3">
            <Heading variant="small" title="Parts" />
            <ul class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                <li
                    v-for="part in device.components"
                    :key="`${part.kind}/${part.id}`"
                    class="grid content-start gap-2 rounded-lg border p-4 text-sm"
                >
                    <div
                        class="flex flex-wrap items-start justify-between gap-2"
                    >
                        <div class="min-w-0">
                            <h3 class="font-medium wrap-anywhere">
                                {{ part.label }}
                            </h3>
                            <p class="text-xs text-muted-foreground">
                                {{ $t(kinds[part.kind] ?? 'Other') }}
                            </p>
                        </div>
                        <StatusBadge
                            :tone="healthTone[part.health]"
                            :label="healthLabel[part.health]"
                        />
                    </div>
                    <p
                        v-if="part.problem"
                        class="wrap-anywhere"
                        :class="
                            part.health === 'critical'
                                ? 'text-status-danger-text'
                                : 'text-status-warning-text'
                        "
                    >
                        {{ part.problem }}
                    </p>
                    <dl
                        v-if="part.details.length"
                        class="grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-1 [&_dd]:wrap-anywhere [&_dt]:text-muted-foreground"
                    >
                        <template
                            v-for="(detail, index) in part.details"
                            :key="index"
                        >
                            <dt>{{ detail.label }}</dt>
                            <dd>{{ text(detail.value) }}</dd>
                        </template>
                    </dl>
                </li>
            </ul>
        </section>

        <section v-if="device.metrics.length" class="grid gap-3">
            <Heading variant="small" title="Figures" />
            <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                <div
                    v-for="item in device.metrics"
                    :key="item.key"
                    class="rounded-lg border p-3"
                >
                    <dt class="text-sm wrap-anywhere text-muted-foreground">
                        {{ item.label }}
                    </dt>
                    <dd class="font-medium tabular-nums">
                        {{ formatMetric(item.value, item.unit) }}
                    </dd>
                </div>
            </dl>

            <div class="grid gap-3 rounded-lg border p-4">
                <div class="flex flex-wrap gap-2">
                    <NativeSelect
                        v-model="metric"
                        class="w-auto max-w-full"
                        :options="metricOptions"
                        :aria-label="$t('Figure')"
                    />
                    <NativeSelect
                        v-model="range"
                        class="w-auto"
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

        <section v-if="device.events" class="grid gap-3">
            <Heading
                variant="small"
                title="Event log of the device"
                description="The newest entries in the words and by the clock of the device. They do not change its health."
            />
            <p
                v-if="!device.events.length"
                class="text-sm text-muted-foreground"
            >
                {{ $t('The log is empty.') }}
            </p>
            <ul
                v-else
                class="max-h-96 divide-y overflow-y-auto rounded-lg border"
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
        </section>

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
