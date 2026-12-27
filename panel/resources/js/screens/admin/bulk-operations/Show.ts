import { router, usePoll } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { cancel, pause, resume, retry } from '@/routes/admin/bulk-operations';
import {
    bulkItemLabels,
    bulkItemTones,
    bulkStatusLabels,
    bulkTitle,
} from './labels';
import type { BulkItemStatus, BulkOperationSummary } from './labels';

export type BulkItem = {
    position: number;
    hostname: string;
    server: string | null;
    vmid: number | null;
    status: BulkItemStatus;
    target: string | null;
    storage: string | null;
    /** The key of the task's latest step, e.g. `migrate`. */
    step: string | null;
    error: string | null;
    /** Tried already and waiting for its next try; `error` says why. */
    waiting: boolean;
    started_at: string | null;
    finished_at: string | null;
    can_retry: boolean;
};

export type Props = {
    operation: BulkOperationSummary & {
        concurrency: number;
        can_manage: boolean;
    };
    items: BulkItem[];
    /** What is still on the node or storage being emptied, part of this or not. */
    remaining: {
        total: number;
        servers: {
            uuid: string;
            hostname: string;
            vmid: number;
            included: boolean;
        }[];
    } | null;
};

export function useShow(props: Readonly<Props>) {
    const count = (...statuses: BulkItemStatus[]) =>
        props.items.filter((item) => statuses.includes(item.status)).length;
    const counts = computed(() => ({
        total: props.items.length,
        waiting: count('pending'),
        running: count('running', 'settling'),
        succeeded: count('succeeded'),
        failed: count('failed'),
        cancelled: count('cancelled'),
    }));
    const done = computed(
        () =>
            counts.value.succeeded +
            counts.value.failed +
            counts.value.cancelled,
    );
    const active = computed(() => !props.operation.settled);

    const { start, stop } = usePoll(
        3000,
        { only: ['operation', 'items', 'remaining'] },
        { autoStart: false },
    );
    watch(active, (running) => (running ? start() : stop()), {
        immediate: true,
    });

    const pending = ref<string | null>(null);
    function send(
        key: string,
        route: { url: string },
        data: Record<string, number> = {},
    ) {
        if (pending.value !== null || !props.operation.can_manage) return;
        pending.value = key;
        router.post(route.url, data, {
            preserveScroll: true,
            onFinish: () => (pending.value = null),
        });
    }

    const uuid = () => props.operation.uuid;
    return {
        title: computed(() => bulkTitle(props.operation)),
        statusLabels: bulkStatusLabels,
        itemLabels: bulkItemLabels,
        itemTones: bulkItemTones,
        counts,
        done,
        active,
        pending,
        canPause: computed(
            () =>
                props.operation.can_manage &&
                props.operation.status === 'running' &&
                counts.value.waiting > 0,
        ),
        canResume: computed(
            () =>
                props.operation.can_manage &&
                props.operation.status === 'paused',
        ),
        canCancel: computed(
            () =>
                props.operation.can_manage &&
                ['running', 'paused'].includes(props.operation.status) &&
                counts.value.waiting > 0,
        ),
        canRetryAll: computed(
            () =>
                props.operation.can_manage &&
                props.items.some((item) => item.can_retry),
        ),
        pause: () => send('pause', pause(uuid())),
        resume: () => send('resume', resume(uuid())),
        cancel: () => send('cancel', cancel(uuid())),
        retryAll: () => send('retry', retry(uuid())),
        retryItem: (position: number) =>
            send(`retry-${position}`, retry(uuid()), { position }),
    };
}
