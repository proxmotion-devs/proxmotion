<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Bell, CircleCheck } from '@lucide/vue';
import { computed } from 'vue';
import AlertList from '@/components/admin/alerts/AlertList.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { activeAlerts } from '@/lib/alerts';
import {
    dismiss as dismissAlert,
    restore as restoreAlert,
} from '@/routes/admin/dashboard/attention';
import type { AlertItem } from '@/types/dashboard';

/**
 * The bell in every admin page's header (docs/adr/0059 §5): how many alerts
 * there are and, opened, what they count, with Ignore per alert.
 */
const page = usePage();

const alerts = computed(
    () => (page.props.alerts as AlertItem[] | undefined) ?? [],
);
const active = computed(() => activeAlerts(alerts.value));
const ignored = computed(() => alerts.value.filter((alert) => alert.dismissed));
const critical = computed(() =>
    active.value.some((alert) => alert.level === 'critical'),
);

const ignore = (alert: AlertItem) =>
    router.post(dismissAlert(alert.key).url, {}, { preserveScroll: true });
const restore = (alert: AlertItem) =>
    router.delete(restoreAlert(alert.key).url, { preserveScroll: true });
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <Button
                variant="ghost"
                size="icon"
                class="relative h-9 w-9"
                :aria-label="
                    active.length === 0
                        ? $t('Alerts')
                        : $t('Alerts: :count', { count: String(active.length) })
                "
                data-test="alert-bell"
            >
                <Bell class="size-5" aria-hidden="true" />
                <span
                    v-if="active.length > 0"
                    class="absolute -top-0.5 -right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full px-1 text-[10px] leading-none font-semibold tabular-nums"
                    :class="
                        critical
                            ? 'bg-destructive text-white'
                            : 'bg-status-warning-fill text-black'
                    "
                    data-test="alert-count"
                >
                    {{ active.length }}
                </span>
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent
            align="end"
            class="max-h-[70vh] w-[min(24rem,calc(100vw-1rem))] overflow-y-auto p-3"
        >
            <div class="flex items-center justify-between gap-2 pb-1">
                <h2 class="text-sm font-semibold">{{ $t('Alerts') }}</h2>
                <span class="text-xs text-muted-foreground">
                    {{
                        active.length === 0
                            ? $t('Nothing needs attention')
                            : $t(':count need attention', {
                                  count: String(active.length),
                              })
                    }}
                </span>
            </div>
            <p
                v-if="active.length === 0"
                class="flex items-center gap-2 py-3 text-sm text-muted-foreground"
                data-test="alerts-clear"
            >
                <CircleCheck
                    class="size-4 text-status-success-fill"
                    aria-hidden="true"
                />
                {{
                    $t(
                        'The nodes, storages and tasks the panel watches look fine.',
                    )
                }}
            </p>
            <AlertList v-else :alerts="active" @ignore="ignore" />
            <template v-if="ignored.length > 0">
                <h3 class="pt-2 text-xs font-medium text-muted-foreground">
                    {{ $t('Ignored') }}
                </h3>
                <AlertList :alerts="ignored" ignored @restore="restore" />
            </template>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
