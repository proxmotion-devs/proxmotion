<script setup lang="ts">
import { mergeClasses, type StatusTone } from '@proxmotion/theme-sdk';
defineProps<{ tone: StatusTone; label: string }>();
const tones: Record<StatusTone, string> = {
    success: 'bg-status-success text-status-success-foreground',
    warning: 'bg-status-warning text-status-warning-foreground',
    danger: 'bg-status-danger text-status-danger-foreground',
    neutral: 'bg-status-neutral text-status-neutral-foreground',
    progress: 'bg-status-neutral text-status-neutral-foreground',
};
</script>
<template>
    <span
        :class="
            mergeClasses(
                'rounded-md px-2 py-0.5 text-xs font-medium',
                tones[tone],
            )
        "
        >{{ $t(label) }}</span
    >
</template>
