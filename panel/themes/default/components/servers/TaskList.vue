<script setup lang="ts">
import {
    CircleCheck,
    CircleDashed,
    CircleStop,
    CircleX,
    LoaderCircle,
} from '@lucide/vue';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useServerTaskHistory,
    type ListedTask,
    type TaskProgress,
} from '@proxmotion/theme-sdk';
const props = defineProps<{
    tasks: (TaskProgress & { server?: ListedTask['server'] })[];
    /** Finished tasks show their steps on request, for long lists. */
    compact?: boolean;
}>();
const collapsed = (task: TaskProgress) =>
    props.compact &&
    task.steps.length > 0 &&
    (task.status === 'succeeded' || task.status === 'failed');
const {
    failing,
    cancelling,
    processing,
    markFailed,
    stopScript,
    taskStatusTone,
    stepState,
    stepLabel,
    stepRows,
    remaining,
    taskDuration,
    actorLabel,
    taskFacts,
    taskChanges,
    formatDateTime,
    TASK_STATUS_LABELS,
    TASK_TYPE_LABELS,
} = useServerTaskHistory(props);
</script>

<template>
    <div class="flex flex-col gap-4">
        <article
            v-for="task in tasks"
            :key="task.uuid"
            class="flex flex-col gap-3 rounded-xl border p-4"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <span class="font-medium">{{
                        $t(TASK_TYPE_LABELS[task.type])
                    }}</span>
                    <StatusBadge
                        :tone="taskStatusTone[task.status]"
                        :label="TASK_STATUS_LABELS[task.status]"
                    />
                </div>
                <div class="flex items-center gap-2">
                    <span
                        v-if="remaining(task)"
                        class="text-xs text-muted-foreground"
                        data-test="task-estimate"
                        :title="
                            $t(
                                'Estimated from the last :count runs with this OS template.',
                                { count: String(task.estimate?.based_on ?? 0) },
                            )
                        "
                        >{{ remaining(task) }}</span
                    >
                    <Button
                        v-if="task.can_cancel"
                        variant="outline"
                        size="sm"
                        data-test="task-cancel"
                        @click="cancelling = task"
                    >
                        <CircleStop class="h-4 w-4" />
                        {{
                            task.type === 'create_backup'
                                ? $t('Stop backup')
                                : $t('Stop script')
                        }}
                    </Button>
                    <Button
                        v-else-if="task.can_fail"
                        variant="outline"
                        size="sm"
                        data-test="task-mark-failed"
                        @click="failing = task"
                    >
                        <CircleX class="h-4 w-4" />
                        {{ $t('Mark as failed') }}
                    </Button>
                    <span class="text-xs text-muted-foreground">
                        {{ formatDateTime(task.created_at) }}
                    </span>
                </div>
            </div>

            <p
                v-if="task.server"
                class="flex flex-wrap gap-x-2 text-sm"
                data-test="task-server"
            >
                <Link
                    :href="screenLinks.showServer(task.server.uuid)"
                    class="font-medium wrap-anywhere underline-offset-4 hover:underline"
                    >{{ task.server.hostname }}</Link
                >
                <span class="text-muted-foreground"
                    >VM {{ task.server.vmid }} · {{ task.server.cluster }}</span
                >
            </p>

            <p
                v-if="actorLabel(task) || taskDuration(task)"
                class="flex flex-wrap gap-x-3 text-xs text-muted-foreground"
                data-test="task-actor"
            >
                <span v-if="actorLabel(task)">{{ actorLabel(task) }}</span>
                <span v-if="taskDuration(task)">{{
                    $t('took :time', { time: taskDuration(task) ?? '' })
                }}</span>
            </p>

            <ul
                v-if="taskChanges(task).length"
                class="flex flex-col gap-1 text-sm"
                data-test="task-changes"
            >
                <li v-for="change in taskChanges(task)" :key="change.field">
                    <span class="text-muted-foreground"
                        >{{ change.label }}:</span
                    >
                    {{ change.from }} → {{ change.to }}
                </li>
            </ul>

            <component
                :is="collapsed(task) ? 'details' : 'div'"
                class="text-sm"
            >
                <summary
                    v-if="collapsed(task)"
                    class="w-fit cursor-pointer text-xs text-muted-foreground"
                >
                    {{ $t('Steps') }} ({{ stepRows(task).length }})
                </summary>
                <ol
                    :class="[
                        'flex flex-col gap-1',
                        { 'mt-2': collapsed(task) },
                    ]"
                >
                    <li
                        v-for="row in stepRows(task)"
                        :key="row.key"
                        class="flex items-center gap-2"
                    >
                        <CircleCheck
                            v-if="row.step?.status === 'done'"
                            class="h-4 w-4 text-status-success-foreground"
                            aria-hidden="true"
                        />
                        <CircleX
                            v-else-if="row.step?.status === 'failed'"
                            class="h-4 w-4 text-status-danger-foreground"
                            aria-hidden="true"
                        />
                        <LoaderCircle
                            v-else-if="row.active"
                            class="h-4 w-4 animate-spin text-muted-foreground"
                            aria-hidden="true"
                        />
                        <CircleX
                            v-else-if="task.status === 'failed'"
                            class="h-4 w-4 text-muted-foreground/50"
                            aria-hidden="true"
                        />
                        <CircleDashed
                            v-else
                            class="h-4 w-4 text-muted-foreground/50"
                            aria-hidden="true"
                        />
                        <span class="sr-only">{{
                            `${$t(stepState(task, row))}: `
                        }}</span>
                        <span
                            :class="{
                                'text-muted-foreground':
                                    row.step?.status !== 'done' &&
                                    row.step?.status !== 'failed' &&
                                    !row.active,
                            }"
                        >
                            {{ stepLabel(row.key) }}
                        </span>
                        <span
                            v-if="row.duration"
                            class="text-xs text-muted-foreground tabular-nums"
                            data-test="step-duration"
                            >{{ row.duration }}</span
                        >
                        <span
                            v-if="row.step?.message"
                            class="text-xs text-muted-foreground"
                            >({{ row.step.message }})</span
                        >
                    </li>
                </ol>
            </component>

            <details v-if="taskFacts(task).length" class="text-sm">
                <summary
                    class="w-fit cursor-pointer text-xs text-muted-foreground"
                >
                    {{ $t('Details') }}
                </summary>
                <dl
                    class="mt-2 grid gap-x-4 gap-y-1 sm:grid-cols-2"
                    data-test="task-details"
                >
                    <div
                        v-for="fact in taskFacts(task)"
                        :key="fact.field"
                        class="flex flex-wrap gap-x-2"
                    >
                        <dt class="text-muted-foreground">{{ fact.label }}:</dt>
                        <dd class="min-w-0 break-words">{{ fact.value }}</dd>
                    </div>
                </dl>
            </details>

            <Notice v-if="task.error" tone="danger">
                {{ task.error }}
            </Notice>
        </article>

        <p v-if="tasks.length === 0" class="text-sm text-muted-foreground">
            {{ $t('No tasks yet.') }}
        </p>

        <Dialog
            :open="failing !== null"
            @update:open="(open) => !open && (failing = null)"
        >
            <DialogContent>
                <DialogTitle>{{ $t('Mark this task as failed?') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Use this only when the task is stuck. Nothing is changed on Proxmox; check the server there, then start the operation again if it is still needed. A failed create, delete or reinstall leaves the server in error.',
                        )
                    }}
                </DialogDescription>
                <DialogFooter class="gap-2">
                    <DialogClose as-child>
                        <Button variant="secondary">{{ $t('Cancel') }}</Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        :disabled="processing"
                        @click="markFailed"
                    >
                        <Spinner v-if="processing" />
                        {{ $t('Mark as failed') }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog
            :open="cancelling !== null"
            @update:open="(open) => !open && (cancelling = null)"
        >
            <DialogContent v-if="cancelling?.type === 'create_backup'">
                <DialogTitle>{{ $t('Stop this backup?') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'The task fails at once and Proxmox stops the backup. The server itself does not change.',
                        )
                    }}
                </DialogDescription>
                <DialogFooter class="gap-2">
                    <DialogClose as-child>
                        <Button variant="secondary">{{ $t('Cancel') }}</Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        :disabled="processing"
                        data-test="task-cancel-confirm"
                        @click="stopScript"
                    >
                        <Spinner v-if="processing" />
                        {{ $t('Stop backup') }}
                    </Button>
                </DialogFooter>
            </DialogContent>
            <DialogContent v-else>
                <DialogTitle>{{ $t('Stop this script?') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'The task fails at once and the script and the programs it started are stopped inside the server within a few seconds. Nothing it has done so far is undone.',
                        )
                    }}
                </DialogDescription>
                <DialogFooter class="gap-2">
                    <DialogClose as-child>
                        <Button variant="secondary">{{ $t('Cancel') }}</Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        :disabled="processing"
                        data-test="task-cancel-confirm"
                        @click="stopScript"
                    >
                        <Spinner v-if="processing" />
                        {{ $t('Stop script') }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
