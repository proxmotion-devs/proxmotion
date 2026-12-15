import { usePoll } from '@inertiajs/vue3';
import { onBeforeUnmount, watch } from 'vue';
import type { Ref } from 'vue';

// Inertia stops the timer when a poll stops. Cancel its outstanding read as well.
export function useTaskPolling(
    uuid: () => string,
    busy: Ref<boolean>,
    only: string[],
) {
    let cancel: (() => void) | undefined;
    const { start, stop } = usePoll(
        3000,
        () => {
            let request: () => void;
            return {
                only,
                onCancelToken: (token) => {
                    request = token.cancel;
                    cancel = request;
                },
                onFinish: () => {
                    if (cancel === request) cancel = undefined;
                },
            };
        },
        { autoStart: false, mode: 'rest' },
    );
    function dispose() {
        stop();
        cancel?.();
        cancel = undefined;
    }
    watch(
        [uuid, busy],
        ([, running], previous) => {
            if (previous.length || !running) dispose();
            if (running) start();
        },
        { immediate: true },
    );
    onBeforeUnmount(dispose);
}
