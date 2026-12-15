<script setup lang="ts">
import { useAdminAlerts } from '@proxmotion/theme-sdk';
import { Bell, CircleCheck } from '@lucide/vue';

import AlertList from '@/components/admin/alerts/AlertList.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
const {
    active,
    dismissed: ignored,
    activeCount,
    critical,
    pending,
    failed,
    errors,
    dismiss: ignore,
    restore,
} = useAdminAlerts();
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <Button
                variant="ghost"
                size="icon"
                class="relative h-9 w-9"
                :aria-label="
                    activeCount === 0
                        ? $t('Alerts')
                        : $t('Alerts: :count', { count: String(activeCount) })
                "
                data-test="alert-bell"
            >
                <Bell class="size-5" aria-hidden="true" />
                <span
                    v-if="activeCount > 0"
                    class="absolute -top-0.5 -right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full px-1 text-[10px] leading-none font-semibold tabular-nums"
                    :class="
                        critical
                            ? 'bg-destructive text-white'
                            : 'bg-status-warning-fill text-black'
                    "
                    data-test="alert-count"
                >
                    {{ activeCount }}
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
                        activeCount === 0
                            ? $t('Nothing needs attention')
                            : $t(':count need attention', {
                                  count: String(activeCount),
                              })
                    }}
                </span>
            </div>
            <p
                v-if="activeCount === 0"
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
            <AlertList
                :pending="pending"
                :failed="failed"
                :errors="errors"
                v-else
                :alerts="active"
                @ignore="ignore"
            />
            <template v-if="ignored.length > 0">
                <h3 class="pt-2 text-xs font-medium text-muted-foreground">
                    {{ $t('Ignored') }}
                </h3>
                <AlertList
                    :pending="pending"
                    :failed="failed"
                    :errors="errors"
                    :alerts="ignored"
                    ignored
                    @restore="restore"
                />
            </template>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
