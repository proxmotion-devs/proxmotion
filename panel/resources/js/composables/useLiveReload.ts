import { router } from '@inertiajs/vue3';
import { onMounted, onUnmounted, ref, watch } from 'vue';

/**
 * Reloads some props of the page every few seconds while it is visible
 * (docs/adr/0059 §4): nothing is asked for while the tab is hidden, and the
 * props are reloaded at once when it comes back. A reload never starts while
 * the previous one runs. While the user's own visit (a filter, "Show more",
 * a form) runs, a refresh still on its way is cancelled and none starts:
 * its answer, asked for with the old query, would arrive afterwards and put
 * the page back as it was.
 */
/**
 * Marks the refreshes' own requests: Inertia makes every reload async, so a
 * reload the user asked for (a filter, "Show more") looks like one otherwise.
 */
const REFRESH_HEADER = 'X-Live-Refresh';

type VisitShape = { prefetch: boolean; headers?: Record<string, string> };

/** A visit the user started: not a refresh of this composable, not a prefetch. */
export const isUserVisit = (visit: VisitShape): boolean =>
    !visit.prefetch && visit.headers?.[REFRESH_HEADER] === undefined;

export function useLiveReload(seconds: () => number, only: () => string[]) {
    const reloading = ref(false);
    let cancel: (() => void) | undefined;
    let timer: ReturnType<typeof setInterval> | null = null;
    let stopListening: (() => void)[] = [];
    /** Visits of the user's running now (isUserVisit()). */
    let userVisits = 0;

    const reload = () => {
        if (reloading.value || userVisits > 0) {
            return;
        }

        reloading.value = true;
        // Async, so a form submitted meanwhile is never cancelled by the poll.
        router.reload({
            only: only(),
            async: true,
            showProgress: false,
            headers: { [REFRESH_HEADER]: '1' },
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
        stopListening = [
            router.on('start', (event) => {
                if (isUserVisit(event.detail.visit)) {
                    userVisits++;
                    cancel?.();
                }
            }),
            router.on('finish', (event) => {
                if (isUserVisit(event.detail.visit)) {
                    userVisits = Math.max(0, userVisits - 1);
                }
            }),
        ];
    });

    onUnmounted(() => {
        // A mocked router (themes' tests) may return nothing.
        stopListening.forEach((stop) => {
            if (typeof stop === 'function') {
                stop();
            }
        });
        cancel?.();
        if (timer !== null) {
            clearInterval(timer);
        }

        document.removeEventListener('visibilitychange', visibility);
    });

    return { reloading, reload };
}
