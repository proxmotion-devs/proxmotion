<script setup lang="ts">
import {
    useLocale,
    useServerTaskHistory,
    type TaskProgress,
} from '@proxmotion/theme-sdk';
const props = defineProps<{ task: TaskProgress }>();
const { t } = useLocale();
const { actorLabel, taskDuration, taskFacts, taskChanges, formatDateTime } =
    useServerTaskHistory({ tasks: [props.task] });
</script>
<template>
    <p>
        {{ formatDateTime(task.created_at) }} · {{ actorLabel(task) }}
        <template v-if="taskDuration(task)"
            >·
            {{ t('took :time', { time: taskDuration(task) ?? '' }) }}</template
        >
    </p>
    <ul v-if="taskChanges(task).length">
        <li v-for="change in taskChanges(task)" :key="change.field">
            {{ change.label }}: {{ change.from }} → {{ change.to }}
        </li>
    </ul>
    <details v-if="taskFacts(task).length">
        <summary>{{ t('Details') }}</summary>
        <p v-for="fact in taskFacts(task)" :key="fact.field">
            {{ fact.label }}: {{ fact.value }}
        </p>
    </details>
</template>
