<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    usePagination,
    useServerTaskHistory,
    useTasks,
    type TasksProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<TasksProps>();
const { form, apply, clear, filtered, stateLabels, actorLabels, typeLabels } =
    useTasks(props);
const {
    actorLabel,
    taskDuration,
    formatDateTime,
    failing,
    cancelling,
    processing,
    markFailed,
    stopScript,
    TASK_STATUS_LABELS,
} = useServerTaskHistory({
    get tasks() {
        return props.tasks.data;
    },
});
const { previous, next } = usePagination(() => props.tasks);
</script>
<template>
    <Head :title="$t('Tasks')" />
    <section>
        <h1>{{ $t('Tasks') }}</h1>
        <form class="flex flex-wrap gap-2" @submit.prevent="apply">
            <input
                v-model="form.search"
                type="search"
                :aria-label="$t('Hostname, VMID or service id')"
                :placeholder="$t('Hostname, VMID or service id')"
            />
            <select v-model="form.state" :aria-label="$t('State')">
                <option
                    v-for="(label, state) in stateLabels"
                    :key="state"
                    :value="state"
                >
                    {{ $t(label) }}
                </option>
            </select>
            <select v-model="form.type" :aria-label="$t('Operation')">
                <option value="">{{ $t('Any') }}</option>
                <option v-for="value in types" :key="value" :value="value">
                    {{ $t(typeLabels[value]) }}
                </option>
            </select>
            <select v-model="form.actor" :aria-label="$t('Started by')">
                <option value="">{{ $t('Any') }}</option>
                <option
                    v-for="(label, value) in actorLabels"
                    :key="value"
                    :value="value"
                >
                    {{ $t(label) }}
                </option>
            </select>
            <select v-model="form.cluster" :aria-label="$t('Cluster')">
                <option value="">{{ $t('Any') }}</option>
                <option
                    v-for="item in clusters"
                    :key="item.value"
                    :value="item.value"
                >
                    {{ item.label }}
                </option>
            </select>
            <select v-model="form.days" :aria-label="$t('Period')">
                <option value="">{{ $t('Any') }}</option>
                <option
                    v-for="days in periods"
                    :key="days"
                    :value="String(days)"
                >
                    {{ $t('Last :count days', { count: String(days) }) }}
                </option>
            </select>
            <button type="submit">{{ $t('Filter') }}</button>
            <button v-if="filtered" type="button" @click="clear">
                {{ $t('Clear') }}
            </button>
        </form>
        <p v-if="tasks.data.length === 0">
            {{ $t('No tasks match these filters.') }}
        </p>
        <article v-for="task in tasks.data" :key="task.uuid" class="border p-3">
            <h2>
                {{ $t(typeLabels[task.type]) }} ·
                {{ $t(TASK_STATUS_LABELS[task.status]) }}
            </h2>
            <p>
                <Link :href="screenLinks.showServer(task.server.uuid)">{{
                    task.server.hostname
                }}</Link>
                · {{ task.server.vmid }} · {{ task.server.cluster }} ·
                {{ formatDateTime(task.created_at) }}
            </p>
            <p>{{ actorLabel(task) }} {{ taskDuration(task) }}</p>
            <p v-if="task.error" role="alert">{{ task.error }}</p>
            <button
                v-if="task.can_cancel"
                type="button"
                @click="cancelling = task"
            >
                {{
                    task.type === 'create_backup'
                        ? $t('Stop backup')
                        : $t('Stop script')
                }}
            </button>
            <button
                v-else-if="task.can_fail"
                type="button"
                @click="failing = task"
            >
                {{ $t('Mark as failed') }}
            </button>
            <template
                v-if="
                    failing?.uuid === task.uuid ||
                    cancelling?.uuid === task.uuid
                "
            >
                <button
                    type="button"
                    @click="
                        failing = null;
                        cancelling = null;
                    "
                >
                    {{ $t('Cancel') }}
                </button>
                <button
                    type="button"
                    :disabled="processing"
                    @click="failing ? markFailed() : stopScript()"
                >
                    {{ $t('Confirm') }}
                </button>
            </template>
        </article>
        <nav :aria-label="$t('Pagination')">
            <Link v-if="previous.url" :href="previous.url">{{
                $t('Previous')
            }}</Link>
            <Link v-if="next.url" :href="next.url">{{ $t('Next') }}</Link>
        </nav>
    </section>
</template>
