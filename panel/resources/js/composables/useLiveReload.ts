import { router } from '@inertiajs/vue3';
import { onMounted, onUnmounted, ref, watch } from 'vue';

/**
 * Reloads some props of the page every few seconds while it is visible
 * (docs/adr/0059 §4): nothing is asked for while the tab is hidden, and the
 * props are reloaded at once when it comes back. A reload never starts while
 * the previous one runs.
 */
export function useLiveReload(seconds: () => number, only: () => string[]) {
    const reloading = ref(false);
    let cancel: (() => void) | undefined;
    let timer: ReturnType<typeof setInterval> | null = null;

    const reload = () => {
        if (reloading.value) {
            return;
        }

        reloading.value = true;
        // Async, so a form submitted meanwhile is never cancelled by the poll.
        router.reload({
            only: only(),
            async: true,
            showProgress: false,
            onCancelToken: (token) => {
                cancel = token.cancel;
            },
            onFinish: () => {
                cancel = undefined;
                reloading.value = false;
            },
        });
    };

    const tick = () => {
        if (!document.hidden) {
            reload();
        }
    };

    const visibility = () => {
        if (!document.hidden) {
            reload();
        }
    };

    onMounted(() => {
        watch(
            seconds,
            (interval) => {
                if (timer !== null) clearInterval(timer);
                timer = setInterval(tick, Math.max(5, interval) * 1000);
            },
            { immediate: true },
        );
        document.addEventListener('visibilitychange', visibility);
    });

    onUnmounted(() => {
        cancel?.();
        if (timer !== null) {
            clearInterval(timer);
        }

        document.removeEventListener('visibilitychange', visibility);
    });

    return { reloading, reload };
}
