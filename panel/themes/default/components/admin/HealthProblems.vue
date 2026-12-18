<script setup lang="ts">
import { overview, type HealthProblem } from '@proxmotion/theme-sdk';
const { problemText } = overview;

/** What is wrong with a storage or disk (docs/adr/0047). */
defineProps<{ problems: HealthProblem[] }>();
</script>

<template>
    <ul v-if="problems.length > 0" class="mt-1 flex flex-col gap-0.5 text-xs">
        <li
            v-for="(problem, index) in problems"
            :key="index"
            :class="
                problem.severity === 'critical'
                    ? 'text-status-danger-text'
                    : 'text-status-warning-text'
            "
        >
            {{ problemText(problem) }}
        </li>
    </ul>
</template>
