<script setup lang="ts">
import { serverNow, useFormatters as useDateTime } from '@proxmotion/theme-sdk';
import { RefreshCw } from '@lucide/vue';
import { computed, onMounted, onUnmounted, ref } from 'vue';

/**
 * "Live" with when the figures were read and a button to read the page again
 * (docs/adr/0059 §4). The dot turns amber when the figures are older than
 * three reading intervals, e.g. when the scheduler does not run.
 */
const props = defineProps<{
    collectedAt: string | null;
    /** Panel settings → Monitoring. */
    intervalSeconds: number;
    reloading: boolean;
}>();

defineEmits<{ refresh: [] }>();

const { formatDateTime } = useDateTime();

const now = ref(serverNow());
let clock: ReturnType<typeof setInterval> | null = null;

onMounted(() => {
    clock = setInterval(() => (now.value = serverNow()), 5000);
});
onUnmounted(() => {
    if (clock !== null) {
        clearInterval(clock);
    }
});

const stale = computed(
    () =>
        props.collectedAt === null ||
        now.value - new Date(props.collectedAt).getTime() >
            props.intervalSeconds * 3000,
);
</script>

<template>
    <div
        class="flex items-center gap-2 text-sm text-muted-foreground"
        data-test="live-indicator"
    >
        <span class="relative flex size-2.5" aria-hidden="true">
            <span
                v-if="!stale"
                class="absolute inline-flex size-full animate-ping rounded-full bg-status-success-foreground opacity-60 motion-reduce:animate-none"
            />
            <span
                class="relative inline-flex size-2.5 rounded-full"
                :class="
                    stale
                        ? 'bg-status-warning-foreground'
                        : 'bg-status-success-foreground'
                "
            />
        </span>
        <span class="font-medium text-foreground">{{ $t('Live') }}</span>
        <span class="hidden truncate sm:inline" data-test="live-collected-at">
            {{
                collectedAt === null
                    ? $t('Not read yet')
                    : $t('Read :time', { time: formatDateTime(collectedAt) })
            }}
        </span>
        <button
            type="button"
            class="rounded-md p-1.5 transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none disabled:opacity-60"
            :title="$t('Refresh')"
            :aria-label="$t('Refresh')"
            :disabled="reloading"
            data-test="live-refresh"
            @click="$emit('refresh')"
        >
            <RefreshCw
                class="size-4"
                :class="{ 'animate-spin': reloading }"
                aria-hidden="true"
            />
        </button>
    </div>
</template>
