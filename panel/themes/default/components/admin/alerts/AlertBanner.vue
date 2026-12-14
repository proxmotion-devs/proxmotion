<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { CircleAlert, TriangleAlert, X } from '@lucide/vue';
import { computed } from 'vue';
import { ALERT_LABELS } from '@/lib/alerts';
import { dismiss as dismissAlert } from '@/routes/admin/dashboard/attention';
import type { AlertItem } from '@/types/dashboard';

/**
 * The dashboard's banner (docs/adr/0059 §5): red while an alert is critical,
 * amber for warnings, nothing when all is well. Ignored alerts are left out;
 * each can be ignored here as in the bell, until what it counts changes.
 */
const props = defineProps<{ alerts: AlertItem[] }>();

const ignore = (alerts: AlertItem[]) => {
    const [first, ...rest] = alerts;

    if (first !== undefined) {
        router.post(
            dismissAlert(first.key).url,
            {},
            { preserveScroll: true, onSuccess: () => ignore(rest) },
        );
    }
};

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
        <div class="flex min-w-0 flex-1 flex-col gap-2">
            <p class="text-sm font-medium">
                {{
                    critical
                        ? $t('Something needs your attention now.')
                        : $t('Some things need attention.')
                }}
            </p>
            <ul class="flex flex-wrap gap-1.5">
                <li
                    v-for="alert in alerts"
                    :key="alert.key"
                    class="inline-flex items-center rounded-full border bg-background/60 text-xs"
                >
                    <component
                        :is="alert.href ? Link : 'span'"
                        :href="alert.href ?? undefined"
                        class="inline-flex items-center gap-1.5 rounded-l-full py-0.5 pr-1 pl-2.5"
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
                    <button
                        type="button"
                        class="rounded-r-full py-1 pr-2 pl-1 text-muted-foreground hover:bg-background hover:text-foreground"
                        :aria-label="$t('Ignore')"
                        :title="$t('Ignore')"
                        :data-test="`banner-ignore-${alert.key}`"
                        @click="ignore([alert])"
                    >
                        <X class="size-3" aria-hidden="true" />
                    </button>
                </li>
            </ul>
        </div>
        <button
            type="button"
            class="shrink-0 self-start rounded px-2 py-1 text-xs text-muted-foreground hover:bg-background/60 hover:text-foreground"
            data-test="banner-ignore-all"
            @click="ignore(alerts)"
        >
            {{ $t('Ignore all') }}
        </button>
    </section>
</template>
