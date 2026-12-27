import { router, usePoll } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { TASK_TYPE_LABELS } from '@/lib/taskTypes';
import { index } from '@/routes/admin/tasks';
import type { Option, Paginated, TaskProgress, TaskType } from '@/types/admin';

export type TaskState = 'all' | 'active' | 'failed' | 'succeeded';
export type TaskActor = 'staff' | 'api' | 'panel';
export type ListedTask = TaskProgress & {
    server: {
        uuid: string;
        hostname: string;
        vmid: number;
        cluster: string;
    };
};
export type TaskFilters = {
    state: TaskState;
    type: TaskType | null;
    actor: TaskActor | null;
    days: number | null;
    cluster: string | null;
    server: string | null;
    search: string | null;
};
export type Props = {
    tasks: Paginated<ListedTask>;
    filters: TaskFilters;
    /** The one server the list is limited to. */
    server: { uuid: string; hostname: string } | null;
    clusters: Option[];
    types: TaskType[];
    periods: number[];
};

/** English keys. */
const stateLabels: Record<TaskState, string> = {
    all: 'All',
    active: 'Running or waiting',
    failed: 'Failed',
    succeeded: 'Succeeded',
};
const actorLabels: Record<TaskActor, string> = {
    staff: 'Administrators',
    api: 'Billing systems',
    panel: 'The panel',
};

/** The tasks of every server the administrator may see. */
export function useTasks(props: Props) {
    // Select values are text; an empty one is no filter.
    const form = reactive({
        state: props.filters.state as string,
        type: props.filters.type ?? '',
        actor: props.filters.actor ?? '',
        days: props.filters.days === null ? '' : String(props.filters.days),
        cluster: props.filters.cluster ?? '',
        server: props.filters.server ?? '',
        search: props.filters.search ?? '',
    });

    function apply() {
        router.visit(
            index({
                query: Object.fromEntries(
                    Object.entries(form)
                        .map(([key, value]) => [key, String(value).trim()])
                        .filter(
                            ([key, value]) =>
                                value !== '' &&
                                !(key === 'state' && value === 'all'),
                        ),
                ),
            }),
            { preserveScroll: true, preserveState: true },
        );
    }
    function show(state: TaskState) {
        form.state = state;
        apply();
    }
    function clear() {
        Object.assign(form, {
            state: 'all',
            type: '',
            actor: '',
            days: '',
            cluster: '',
            server: '',
            search: '',
        });
        apply();
    }

    const filtered = computed(() =>
        Object.entries(props.filters).some(
            ([key, value]) =>
                value !== null && !(key === 'state' && value === 'all'),
        ),
    );

    // Only a list with something still running changes by itself.
    const active = computed(() =>
        props.tasks.data.some((task) =>
            ['queued', 'running'].includes(task.status),
        ),
    );
    const { start, stop } = usePoll(
        5000,
        { only: ['tasks'] },
        { autoStart: false },
    );
    watch(active, (running) => (running ? start() : stop()), {
        immediate: true,
    });

    return {
        form,
        apply,
        show,
        clear,
        filtered,
        stateLabels,
        actorLabels,
        typeLabels: TASK_TYPE_LABELS,
    };
}
