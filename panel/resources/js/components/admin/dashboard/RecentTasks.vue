<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ChevronDown, ChevronRight } from '@lucide/vue';
import { ref } from 'vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { useDateTime } from '@/composables/useDateTime';
import { PROXMOX_SESSION_TASKS, PROXMOX_TASK_LABELS } from '@/lib/proxmoxTasks';
import { TASK_STATUS_LABELS, TASK_TYPE_LABELS } from '@/lib/taskTypes';
import { show as showServer } from '@/routes/admin/servers';
import type { StatusTone, TaskType } from '@/types/admin';
import type { RecentTask, TasksQuery } from '@/types/dashboard';

/**
 * The newest tasks of the panel and of Proxmox on the nodes shown
 * (docs/adr/0059 §4): a table on wide screens, cards on narrow ones.
 */
const props = defineProps<{
    tasks: RecentTask[];
    /** The filters and length shown; without it the list has no filters. */
    query?: TasksQuery;
}>();

/** The most tasks "Show more" lists (Overview::MAX_TASKS). */
const MAX_TASKS = 150;
const STEP = 15;

const loading = ref(false);

/** Reads the tasks again with other filters or more of them. */
const load = (changes: Partial<TasksQuery>) => {
    const query = { ...props.query, ...changes } as TasksQuery;
    router.reload({
        only: ['recentTasks', 'tasksQuery'],
        data: {
            tasks_source: query.source ?? '',
            tasks_status: query.status ?? '',
            tasks_limit: query.limit,
        },
        onStart: () => (loading.value = true),
        onFinish: () => (loading.value = false),
    });
};

const sources = [
    { value: null, label: 'All' },
    { value: 'panel', label: 'Panel' },
    { value: 'proxmox', label: 'Proxmox' },
] as const;

const statuses = [
    { value: null, label: 'Any status' },
    { value: 'running', label: 'Running' },
    { value: 'succeeded', label: 'Succeeded' },
    { value: 'failed', label: 'Failed' },
] as const;

const chip = (active: boolean) =>
    active
        ? 'border-primary bg-primary text-primary-foreground'
        : 'text-muted-foreground hover:bg-muted';

const { formatDateTime } = useDateTime();

const tones: Record<RecentTask['status'], StatusTone> = {
    queued: 'neutral',
    running: 'progress',
    succeeded: 'success',
    failed: 'danger',
};

/** The panel's task types and the well-known Proxmox ones have labels; others are shown as Proxmox names them. */
const typeLabel = (task: RecentTask) =>
    task.source === 'panel'
        ? (TASK_TYPE_LABELS[task.type as TaskType] ?? task.type)
        : (PROXMOX_TASK_LABELS[task.type] ?? task.type);

const known = (task: RecentTask) =>
    task.source === 'panel' || PROXMOX_TASK_LABELS[task.type] !== undefined;

/** Rows opened to show their details. */
const open = ref<string[]>([]);
const toggle = (id: string) =>
    (open.value = open.value.includes(id)
        ? open.value.filter((item) => item !== id)
        : [...open.value, id]);

/** How long it took, or has been running, e.g. "3 min 12 s". */
const duration = (task: RecentTask): string | null => {
    if (task.started_at === null) {
        return null;
    }

    const end =
        task.finished_at === null ? Date.now() : Date.parse(task.finished_at);
    const seconds = Math.max(
        0,
        Math.round((end - Date.parse(task.started_at)) / 1000),
    );
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);

    return hours > 0
        ? `${hours} h ${minutes} min`
        : minutes > 0
          ? `${minutes} min ${seconds % 60} s`
          : `${seconds} s`;
};
</script>

<template>
    <section class="flex flex-col gap-2" data-test="recent-tasks">
        <div
            v-if="query"
            class="flex flex-wrap items-center gap-2 text-xs"
            :class="{ 'opacity-60': loading }"
            data-test="task-filters"
        >
            <button
                v-for="option in sources"
                :key="`source-${option.value}`"
                type="button"
                class="rounded-full border px-2.5 py-1"
                :class="chip(query.source === option.value)"
                :aria-pressed="query.source === option.value"
                :data-test="`task-source-${option.value ?? 'all'}`"
                @click="load({ source: option.value, limit: STEP })"
            >
                {{ $t(option.label) }}
            </button>
            <span class="mx-1 h-4 w-px bg-border" aria-hidden="true" />
            <button
                v-for="option in statuses"
                :key="`status-${option.value}`"
                type="button"
                class="rounded-full border px-2.5 py-1"
                :class="chip(query.status === option.value)"
                :aria-pressed="query.status === option.value"
                :data-test="`task-status-${option.value ?? 'any'}`"
                @click="load({ status: option.value, limit: STEP })"
            >
                {{ $t(option.label) }}
            </button>
        </div>

        <p
            v-if="tasks.length === 0"
            class="rounded-xl border p-4 text-sm text-muted-foreground"
        >
            {{
                query && (query.source || query.status)
                    ? $t('No tasks match these filters.')
                    : $t('No tasks yet.')
            }}
        </p>

        <template v-else>
            <div class="hidden overflow-x-auto rounded-xl border md:block">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('Task') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('Target') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('Node') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('Started') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('Status') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="task in tasks" :key="task.id">
                            <tr
                                class="border-t align-top"
                                :data-test="`task-${task.source}`"
                            >
                                <td class="px-3 py-2">
                                    <button
                                        type="button"
                                        class="flex items-center gap-1 text-left font-medium hover:underline"
                                        :aria-expanded="open.includes(task.id)"
                                        :data-test="`task-toggle-${task.id}`"
                                        @click="toggle(task.id)"
                                    >
                                        <component
                                            :is="
                                                open.includes(task.id)
                                                    ? ChevronDown
                                                    : ChevronRight
                                            "
                                            class="size-3.5 shrink-0 text-muted-foreground"
                                            aria-hidden="true"
                                        />
                                        {{
                                            known(task)
                                                ? $t(typeLabel(task))
                                                : typeLabel(task)
                                        }}
                                    </button>
                                    <div class="text-xs text-muted-foreground">
                                        {{
                                            task.source === 'panel'
                                                ? $t('Panel')
                                                : `Proxmox${task.user ? ` · ${task.user}` : ''}`
                                        }}
                                    </div>
                                </td>
                                <td class="px-3 py-2">
                                    <Link
                                        v-if="task.server"
                                        :href="showServer(task.server.uuid)"
                                        class="underline-offset-4 hover:underline"
                                        >{{ task.server.hostname }}</Link
                                    >
                                    <span v-else class="font-mono text-xs">{{
                                        task.target ?? '—'
                                    }}</span>
                                </td>
                                <td class="px-3 py-2 whitespace-nowrap">
                                    {{ task.node ?? '—' }}
                                </td>
                                <td
                                    class="px-3 py-2 whitespace-nowrap text-muted-foreground"
                                >
                                    {{
                                        task.started_at
                                            ? formatDateTime(task.started_at)
                                            : '—'
                                    }}
                                </td>
                                <td class="px-3 py-2">
                                    <StatusBadge
                                        :tone="tones[task.status]"
                                        :label="TASK_STATUS_LABELS[task.status]"
                                    />
                                    <p
                                        v-if="
                                            task.error &&
                                            !open.includes(task.id)
                                        "
                                        class="mt-1 line-clamp-2 max-w-xs text-xs text-muted-foreground"
                                    >
                                        {{ task.error }}
                                    </p>
                                </td>
                            </tr>
                            <tr
                                v-if="open.includes(task.id)"
                                class="bg-muted/20"
                                :data-test="`task-details-${task.id}`"
                            >
                                <td colspan="5" class="px-3 py-3">
                                    <dl
                                        class="grid gap-x-6 gap-y-1 text-xs sm:grid-cols-[max-content_1fr]"
                                    >
                                        <template
                                            v-if="task.source === 'proxmox'"
                                        >
                                            <dt class="text-muted-foreground">
                                                {{ $t('Proxmox task') }}
                                            </dt>
                                            <dd class="font-mono">
                                                {{ task.type }}
                                            </dd>
                                            <dt class="text-muted-foreground">
                                                {{ $t('Started by') }}
                                            </dt>
                                            <dd>{{ task.user ?? '—' }}</dd>
                                            <dt class="text-muted-foreground">
                                                UPID
                                            </dt>
                                            <dd class="font-mono break-all">
                                                {{ task.id }}
                                            </dd>
                                        </template>
                                        <dt class="text-muted-foreground">
                                            {{ $t('Started') }}
                                        </dt>
                                        <dd>
                                            {{
                                                task.started_at
                                                    ? formatDateTime(
                                                          task.started_at,
                                                      )
                                                    : '—'
                                            }}
                                        </dd>
                                        <dt class="text-muted-foreground">
                                            {{ $t('Finished') }}
                                        </dt>
                                        <dd>
                                            {{
                                                task.finished_at
                                                    ? formatDateTime(
                                                          task.finished_at,
                                                      )
                                                    : '—'
                                            }}
                                        </dd>
                                        <dt class="text-muted-foreground">
                                            {{
                                                task.finished_at === null
                                                    ? $t('Running for')
                                                    : $t('Duration')
                                            }}
                                        </dt>
                                        <dd class="tabular-nums">
                                            {{ duration(task) ?? '—' }}
                                        </dd>
                                        <template v-if="task.error">
                                            <dt class="text-muted-foreground">
                                                {{ $t('Error') }}
                                            </dt>
                                            <dd
                                                class="break-words whitespace-pre-wrap text-status-danger-text"
                                            >
                                                {{ task.error }}
                                            </dd>
                                        </template>
                                    </dl>
                                    <p
                                        v-if="
                                            task.source === 'proxmox' &&
                                            task.status === 'running' &&
                                            PROXMOX_SESSION_TASKS.includes(
                                                task.type,
                                            )
                                        "
                                        class="mt-2 text-xs text-muted-foreground"
                                    >
                                        {{
                                            $t(
                                                'A console or shell runs as a Proxmox task for as long as its window stays open; it ends when the window is closed.',
                                            )
                                        }}
                                    </p>
                                    <Link
                                        v-if="task.server"
                                        :href="showServer(task.server.uuid)"
                                        class="mt-2 inline-block text-xs underline-offset-4 hover:underline"
                                    >
                                        {{ $t('Open the server') }}
                                        <span
                                            v-if="task.server.terminated"
                                            class="ml-1 text-muted-foreground"
                                            data-test="task-server-terminated"
                                            >({{ $t('Terminated') }})</span
                                        >
                                    </Link>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

            <ul class="flex flex-col gap-2 md:hidden">
                <li
                    v-for="task in tasks"
                    :key="task.id"
                    class="flex flex-col gap-1 rounded-xl border p-3 text-sm"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-medium">{{
                            known(task) ? $t(typeLabel(task)) : typeLabel(task)
                        }}</span>
                        <StatusBadge
                            :tone="tones[task.status]"
                            :label="TASK_STATUS_LABELS[task.status]"
                        />
                    </div>
                    <div class="text-xs text-muted-foreground">
                        {{ task.server?.hostname ?? task.target ?? '—' }}
                        · {{ task.node ?? '—' }}
                        <template v-if="task.started_at">
                            · {{ formatDateTime(task.started_at) }}
                        </template>
                    </div>
                    <p
                        v-if="task.error"
                        class="line-clamp-2 text-xs text-muted-foreground"
                    >
                        {{ task.error }}
                    </p>
                </li>
            </ul>
        </template>
        <button
            v-if="
                query && tasks.length >= query.limit && query.limit < MAX_TASKS
            "
            type="button"
            class="self-center rounded-md border px-3 py-1.5 text-sm text-muted-foreground hover:bg-muted disabled:opacity-60"
            :disabled="loading"
            data-test="task-more"
            @click="load({ limit: Math.min(MAX_TASKS, query.limit + STEP) })"
        >
            {{ loading ? $t('Loading…') : $t('Show more') }}
        </button>
    </section>
</template>
