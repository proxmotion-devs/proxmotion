<script setup lang="ts">
import {
    useServerTaskAnnouncements,
    type TaskProgress,
} from '@proxmotion/theme-sdk';
const props = defineProps<{ tasks: TaskProgress[] }>();
const announcement = useServerTaskAnnouncements(props);
</script>

<template>
    <p
        class="sr-only"
        role="status"
        aria-live="polite"
        data-test="task-announcer"
    >
        {{ announcement }}
    </p>
</template>
