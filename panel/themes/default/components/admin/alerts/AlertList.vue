<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { CircleAlert, TriangleAlert } from '@lucide/vue';
import {
    ALERT_LABELS,
    alertDetailKey as detailKey,
    type AlertItem,
} from '@proxmotion/theme-sdk';

/** Alerts with what they count; each can be ignored or shown again. */
defineProps<{
    alerts: AlertItem[];
    /** Ignored alerts, shown dimmed with "Show again". */
    ignored?: boolean;
    pending?: ReadonlySet<string>;
    failed?: ReadonlySet<string>;
    errors?: ReadonlyMap<string, string>;
}>();

defineEmits<{ ignore: [AlertItem]; restore: [AlertItem] }>();
</script>

<template>
    <ul class="flex flex-col divide-y">
        <li
            v-for="alert in alerts"
            :key="alert.key"
            class="flex flex-col gap-1.5 py-2.5"
            :class="{ 'opacity-60': ignored }"
            :data-test="`alert-${alert.key}`"
        >
            <div class="flex items-start gap-2">
                <component
                    :is="
                        alert.level === 'critical' ? CircleAlert : TriangleAlert
                    "
                    class="mt-0.5 size-4 shrink-0"
                    :class="
                        alert.level === 'critical'
                            ? 'text-status-danger-text'
                            : 'text-status-warning-text'
                    "
                    aria-hidden="true"
                />
                <div class="min-w-0 flex-1 text-sm">
                    <component
                        :is="alert.href ? Link : 'span'"
                        :href="alert.href ?? undefined"
                        class="font-medium"
                        :class="{ 'hover:underline': alert.href }"
                    >
                        {{
                            $t(ALERT_LABELS[alert.key] ?? alert.key, {
                                percent: String(alert.value ?? ''),
                            })
                        }}
                    </component>
                    <span
                        v-if="alert.key !== 'ip-pool'"
                        class="ml-1.5 text-muted-foreground tabular-nums"
                        >{{ alert.count }}</span
                    >
                </div>
                <button
                    type="button"
                    class="shrink-0 rounded px-1.5 py-0.5 text-xs text-muted-foreground hover:bg-accent hover:text-foreground"
                    :disabled="pending?.has(alert.key)"
                    :data-test="`alert-${ignored ? 'restore' : 'ignore'}-${alert.key}`"
                    @click="
                        ignored
                            ? $emit('restore', alert)
                            : $emit('ignore', alert)
                    "
                >
                    {{ ignored ? $t('Show again') : $t('Ignore') }}
                </button>
            </div>
            <p
                v-if="failed?.has(alert.key)"
                role="alert"
                class="text-destructive"
            >
                {{ errors?.get(alert.key) ?? $t('Something went wrong.') }}
            </p>
            <ul
                v-if="!ignored && alert.subjects.length > 0"
                class="ml-6 flex flex-col gap-0.5 text-xs"
            >
                <li
                    v-for="(subject, index) in alert.subjects"
                    :key="index"
                    class="flex min-w-0 gap-1.5"
                >
                    <component
                        :is="subject.href ? Link : 'span'"
                        :href="subject.href ?? undefined"
                        class="shrink-0 font-medium"
                        :class="{ 'hover:underline': subject.href }"
                    >
                        {{ subject.name }}
                    </component>
                    <span
                        v-if="subject.detail !== null"
                        class="truncate text-muted-foreground"
                        :title="subject.detail"
                    >
                        {{
                            detailKey(alert, subject) === null
                                ? subject.detail
                                : $t(detailKey(alert, subject) ?? '')
                        }}
                    </span>
                </li>
                <li
                    v-if="alert.count > alert.subjects.length"
                    class="text-muted-foreground"
                >
                    {{
                        $t('and :count more', {
                            count: String(alert.count - alert.subjects.length),
                        })
                    }}
                </li>
            </ul>
        </li>
    </ul>
</template>
