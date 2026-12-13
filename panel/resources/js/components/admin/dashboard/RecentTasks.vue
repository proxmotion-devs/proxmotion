<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { useDateTime } from '@/composables/useDateTime';
import { TASK_STATUS_LABELS, TASK_TYPE_LABELS } from '@/lib/taskTypes';
import { show as showServer } from '@/routes/admin/servers';
import type { StatusTone, TaskType } from '@/types/admin';
import type { RecentTask } from '@/types/dashboard';

/**
 * The newest tasks of the panel and of Proxmox on the nodes shown
 * (docs/adr/0059 §4): a table on wide screens, cards on narrow ones.
 */
defineProps<{ tasks: RecentTask[] }>();

const { formatDateTime } = useDateTime();

const tones: Record<RecentTask['status'], StatusTone> = {
    queued: 'neutral',
    running: 'progress',
    succeeded: 'success',
    failed: 'danger',
};

/** The panel's task types have labels; Proxmox's (qmstart, vzdump…) are shown as they are. */
const typeLabel = (task: RecentTask) =>
    task.source === 'panel'
        ? (TASK_TYPE_LABELS[task.type as TaskType] ?? task.type)
        : task.type;
</script>

<template>
    <section class="flex flex-col gap-2" data-test="recent-tasks">
        <p
            v-if="tasks.length === 0"
            class="rounded-xl border p-4 text-sm text-muted-foreground"
        >
            {{ $t('No tasks yet.') }}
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
                        <tr
                            v-for="task in tasks"
                            :key="task.id"
                            class="border-t align-top"
                            :data-test="`task-${task.source}`"
                        >
                            <td class="px-3 py-2">
                                <div class="font-medium">
                                    {{
                                        task.source === 'panel'
                                            ? $t(typeLabel(task))
                                            : typeLabel(task)
                                    }}
                                </div>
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
                                    v-if="task.error"
                                    class="mt-1 line-clamp-2 max-w-xs text-xs text-muted-foreground"
                                >
                                    {{ task.error }}
                                </p>
                            </td>
                        </tr>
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
                            task.source === 'panel'
                                ? $t(typeLabel(task))
                                : typeLabel(task)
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
    </section>
</template>
