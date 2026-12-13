<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { CircleAlert, TriangleAlert } from '@lucide/vue';
import { computed } from 'vue';
import { ALERT_LABELS } from '@/lib/alerts';
import type { AlertItem } from '@/types/dashboard';

/**
 * The dashboard's banner (docs/adr/0059 §5): red while an alert is critical,
 * amber for warnings, nothing when all is well. Ignored alerts are left out.
 */
const props = defineProps<{ alerts: AlertItem[] }>();

const critical = computed(() =>
    props.alerts.some((alert) => alert.level === 'critical'),
);
</script>

<template>
    <section
        v-if="alerts.length > 0"
        role="alert"
        class="flex flex-col gap-2 rounded-xl border p-4 sm:flex-row sm:items-start sm:gap-3"
        :class="
            critical
                ? 'border-destructive/50 bg-destructive/10'
                : 'border-status-warning-border bg-status-warning'
        "
        :data-test="critical ? 'alert-banner-critical' : 'alert-banner-warning'"
    >
        <component
            :is="critical ? CircleAlert : TriangleAlert"
            class="size-5 shrink-0"
            :class="
                critical
                    ? 'text-status-danger-text'
                    : 'text-status-warning-text'
            "
            aria-hidden="true"
        />
        <div class="flex min-w-0 flex-col gap-2">
            <p class="text-sm font-medium">
                {{
                    critical
                        ? $t('Something needs your attention now.')
                        : $t('Some things need attention.')
                }}
            </p>
            <ul class="flex flex-wrap gap-1.5">
                <li v-for="alert in alerts" :key="alert.key">
                    <component
                        :is="alert.href ? Link : 'span'"
                        :href="alert.href ?? undefined"
                        class="inline-flex items-center gap-1.5 rounded-full border bg-background/60 px-2.5 py-0.5 text-xs"
                        :class="{ 'hover:bg-background': alert.href }"
                    >
                        <span
                            class="size-1.5 rounded-full"
                            :class="
                                alert.level === 'critical'
                                    ? 'bg-destructive'
                                    : 'bg-status-warning-fill'
                            "
                            aria-hidden="true"
                        />
                        {{
                            $t(ALERT_LABELS[alert.key] ?? alert.key, {
                                percent: String(alert.value ?? ''),
                            })
                        }}
                        <span
                            v-if="alert.key !== 'ip-pool'"
                            class="font-medium tabular-nums"
                            >{{ alert.count }}</span
                        >
                    </component>
                </li>
            </ul>
        </div>
    </section>
</template>
