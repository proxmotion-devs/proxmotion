<script setup lang="ts">
import { useFormatters, type IpAddressUse } from '@proxmotion/theme-sdk';
import { computed } from 'vue';
const { formatPercent } = useFormatters();

/** How many IPv4 addresses of all pools are taken or reserved (docs/adr/0059 §4). */
const props = defineProps<{ ip: IpAddressUse }>();

const tone = computed(() => {
    const percent = props.ip.percent ?? 0;

    return percent >= props.ip.critical
        ? { bar: 'bg-destructive', text: 'text-status-danger-text' }
        : percent >= props.ip.warning
          ? { bar: 'bg-status-warning-fill', text: 'text-status-warning-text' }
          : { bar: 'bg-series-1', text: '' };
});
</script>

<template>
    <div class="flex flex-col gap-2" data-test="ip-pool-bar">
        <div class="flex items-baseline justify-between gap-2">
            <span
                class="text-2xl font-semibold tabular-nums"
                :class="tone.text"
                data-test="ip-pool-percent"
                >{{
                    ip.percent === null ? '—' : formatPercent(ip.percent)
                }}</span
            >
            <span class="text-xs text-muted-foreground tabular-nums">
                {{ ip.used + ip.reserved }} / {{ ip.total }}
            </span>
        </div>
        <div
            class="h-2 overflow-hidden rounded-full bg-muted"
            role="meter"
            :aria-valuenow="ip.percent ?? 0"
            aria-valuemin="0"
            aria-valuemax="100"
            :aria-label="$t('IPv4 addresses in use')"
        >
            <div
                class="h-full rounded-full transition-[width]"
                :class="tone.bar"
                :style="{ width: `${Math.min(100, ip.percent ?? 0)}%` }"
            />
        </div>
        <span class="text-xs text-muted-foreground">
            {{
                $t(':used used, :reserved reserved', {
                    used: String(ip.used),
                    reserved: String(ip.reserved),
                })
            }}
        </span>
    </div>
</template>
