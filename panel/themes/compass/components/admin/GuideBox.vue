<script setup lang="ts">
import { mergeClasses } from '@proxmotion/theme-sdk';
defineProps<{ id: string; title: string }>();
</script>
<template>
    <aside
        :data-test="`guide-${id}`"
        :class="
            mergeClasses(
                'rounded-xl border border-guide/30 bg-guide/5 p-4 text-sm',
            )
        "
    >
        <h2 class="font-medium">{{ $t(title) }}</h2>
        <slot />
    </aside>
</template>
