<script setup lang="ts">
import {
    overview,
    useFormatters,
    useLocale,
    useMetricFormat,
    type DevicePartGroup,
    type DeviceParts,
} from '@proxmotion/theme-sdk';
import StatusBadge from './StatusBadge.vue';

defineProps<{ parts: DeviceParts }>();
const { healthLabel, healthTone } = overview;
const { formatNumber } = useFormatters();
const formatMetric = useMetricFormat();
const { t } = useLocale();
const text = (value: string | number | boolean) =>
    typeof value === 'boolean'
        ? t(value ? 'Yes' : 'No')
        : typeof value === 'number'
          ? formatNumber(value)
          : value;

function rangeText({ low, high, unit }: DevicePartGroup['ranges'][number]) {
    const first = formatMetric(low, unit);

    return low === high ? first : `${first} – ${formatMetric(high, unit)}`;
}
</script>

<template>
    <section
        v-if="parts.troubled.length"
        class="grid min-w-0 grid-cols-1 gap-2"
        data-test="troubled-parts"
    >
        <h2 class="text-base font-medium">{{ $t('Needs attention') }}</h2>
        <ul class="divide-y rounded-xl border text-sm wrap-anywhere">
            <li
                v-for="part in parts.troubled"
                :key="`${part.kind}/${part.id}`"
                class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2"
            >
                <span class="font-medium">{{ part.label }}</span>
                <span
                    v-if="part.native && part.native !== part.label"
                    class="text-muted-foreground"
                    >{{ part.native }}</span
                >
                <StatusBadge
                    :tone="healthTone[part.health]"
                    :label="healthLabel[part.health]"
                />
                <span v-if="part.problem">{{ part.problem }}</span>
            </li>
        </ul>
    </section>

    <section
        v-if="parts.figures.length"
        class="grid min-w-0 grid-cols-1 gap-2"
        data-test="device-figures"
    >
        <h2 class="text-base font-medium">{{ $t('Figures') }}</h2>
        <dl
            class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,9rem),1fr))] gap-px overflow-hidden rounded-xl border bg-border wrap-anywhere"
        >
            <div
                v-for="item in parts.figures"
                :key="item.key"
                class="bg-background px-4 py-2"
            >
                <dt class="text-xs text-muted-foreground">{{ item.label }}</dt>
                <dd class="font-medium tabular-nums">
                    {{ formatMetric(item.value, item.unit) }}
                </dd>
            </div>
        </dl>
    </section>

    <section
        v-if="parts.groups.length"
        class="grid min-w-0 grid-cols-1 gap-2"
        data-test="device-parts"
    >
        <h2 class="text-base font-medium">{{ $t('Parts') }}</h2>
        <div
            class="divide-y rounded-xl border text-sm wrap-anywhere tabular-nums"
        >
            <details v-for="group in parts.groups" :key="group.kind">
                <summary
                    class="cursor-pointer rounded-lg px-4 py-3 hover:bg-muted/40 focus-visible:ring-3 focus-visible:ring-ring/50"
                >
                    <span
                        class="inline-flex w-[calc(100%-1.5rem)] flex-wrap items-center gap-x-3 gap-y-1 align-middle"
                    >
                        <span class="mr-auto font-medium">
                            {{ $t(group.label) }}
                            <span class="text-muted-foreground">
                                ({{ formatNumber(group.parts.length) }})
                            </span>
                        </span>
                        <span v-for="range in group.ranges" :key="range.unit">
                            {{ rangeText(range) }}
                        </span>
                        <span
                            v-if="group.unknown"
                            class="text-muted-foreground"
                        >
                            {{
                                $t(':count without a reported state', {
                                    count: formatNumber(group.unknown),
                                })
                            }}
                        </span>
                        <span v-if="group.troubled">
                            {{
                                $t(':count with a problem', {
                                    count: formatNumber(group.troubled),
                                })
                            }}
                        </span>
                        <StatusBadge
                            :tone="healthTone[group.health]"
                            :label="healthLabel[group.health]"
                        />
                    </span>
                </summary>
                <ul class="divide-y border-t bg-muted/20 px-4">
                    <li
                        v-for="part in group.parts"
                        :key="`${part.kind}/${part.id}`"
                    >
                        <component
                            :is="part.details.length ? 'details' : 'div'"
                        >
                            <component
                                :is="part.details.length ? 'summary' : 'div'"
                                class="py-2"
                                :class="
                                    part.details.length
                                        ? 'cursor-pointer focus-visible:ring-3 focus-visible:ring-ring/50'
                                        : 'pl-5'
                                "
                            >
                                <span
                                    class="inline-flex w-[calc(100%-1.5rem)] flex-wrap items-center gap-x-3 gap-y-1 align-middle"
                                >
                                    <span class="mr-auto">
                                        {{ part.label }}
                                        <span
                                            v-if="
                                                part.native &&
                                                part.native !== part.label
                                            "
                                            class="ml-1 text-muted-foreground"
                                            >{{ part.native }}</span
                                        >
                                    </span>
                                    <span
                                        v-for="item in part.metrics"
                                        :key="item.key"
                                        class="font-medium"
                                    >
                                        <span
                                            v-if="item.label !== part.label"
                                            class="font-normal text-muted-foreground"
                                            >{{ item.label }}</span
                                        >
                                        {{
                                            formatMetric(item.value, item.unit)
                                        }}
                                    </span>
                                    <StatusBadge
                                        v-if="part.health !== 'ok'"
                                        :tone="healthTone[part.health]"
                                        :label="healthLabel[part.health]"
                                    />
                                    <span
                                        v-if="
                                            part.problem &&
                                            (part.health === 'ok' ||
                                                part.health === 'unknown')
                                        "
                                        class="text-muted-foreground"
                                    >
                                        {{ part.problem }}
                                    </span>
                                </span>
                            </component>
                            <dl
                                v-if="part.details.length"
                                class="grid grid-cols-[minmax(0,1fr)_minmax(0,2fr)] gap-x-3 gap-y-1 pb-3 pl-5 [&_dt]:text-muted-foreground"
                            >
                                <template
                                    v-for="(detail, index) in part.details"
                                    :key="index"
                                >
                                    <dt>{{ detail.label }}</dt>
                                    <dd>{{ text(detail.value) }}</dd>
                                </template>
                            </dl>
                        </component>
                    </li>
                </ul>
            </details>
        </div>
    </section>
</template>
