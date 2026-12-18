import { fields } from '../../infrastructure';
import { useForm, usePoll } from '@inertiajs/vue3';
import { computed, watch, ref } from 'vue';
import { retry } from '@/routes/admin/server-batches';

export type Status =
    | 'pending'
    | 'waiting_for_cluster'
    | 'queued'
    | 'running'
    | 'succeeded'
    | 'failed';
export type Props = {
    batch: { uuid: string; quantity: number; newBatchUrl: string };
    items: {
        position: number;
        status: Status;
        error: string | null;
        server: { uuid: string; hostname: string } | null;
        canRetry: boolean;
        configurationChanged: boolean;
    }[];
};

export function useShow(props: Readonly<Props>) {
    const labels: Record<Status, string> = {
        pending: 'Waiting for resources',
        waiting_for_cluster: 'Waiting for a cluster slot',
        queued: 'Queued',
        running: 'Installing',
        succeeded: 'Ready',
        failed: 'Failed',
    };

    const ready = computed(
        () => props.items.filter(({ status }) => status === 'succeeded').length,
    );
    const failed = computed(
        () => props.items.filter(({ status }) => status === 'failed').length,
    );
    // Polls until every item is ready or failed; a retry reloads the items, which
    // starts it again. Finished batches with failures are not polled forever.
    const active = computed(
        () => ready.value + failed.value < props.batch.quantity,
    );

    const { start, stop } = usePoll(
        3000,
        { only: ['items'] },
        { autoStart: false },
    );
    watch(active, (running) => (running ? start() : stop()), {
        immediate: true,
    });

    const retryForm = useForm({});
    const pending = ref(false);
    const retryItem = (position: number) => {
        if (
            pending.value ||
            retryForm.processing ||
            !props.items.some(
                (item) =>
                    item.position === position &&
                    item.status === 'failed' &&
                    item.canRetry &&
                    !item.configurationChanged,
            )
        )
            return;
        pending.value = true;
        retryForm.post(retry({ batch: props.batch.uuid, position }).url, {
            preserveScroll: true,
            onFinish: () => {
                pending.value = false;
            },
        });
    };
    return {
        labels,
        ready,
        failed,
        active,
        retryForm: fields(retryForm, []),
        retryItem,
    };
}
