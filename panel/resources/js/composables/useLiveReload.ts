import { router } from '@inertiajs/vue3';
import { onMounted, onUnmounted, ref } from 'vue';

/**
 * Reloads some props of the page every few seconds while it is visible
 * (docs/adr/0059 §4): nothing is asked for while the tab is hidden, and the
 * props are reloaded at once when it comes back. A reload never starts while
 * the previous one runs.
 */
export function useLiveReload(seconds: () => number, only: () => string[]) {
    const reloading = ref(false);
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
            onFinish: () => {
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
        timer = setInterval(tick, Math.max(5, seconds()) * 1000);
        document.addEventListener('visibilitychange', visibility);
    });

    onUnmounted(() => {
        if (timer !== null) {
            clearInterval(timer);
        }

        document.removeEventListener('visibilitychange', visibility);
    });

    return { reloading, reload };
}
