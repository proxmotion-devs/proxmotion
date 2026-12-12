import { router } from '@inertiajs/vue3';
import { onScopeDispose, ref } from 'vue';
import type { Ref } from 'vue';
import { sync } from '@/routes/admin/clusters';

/** Seconds after starting a sync at which the page data is reloaded. */
const RELOAD_AFTER = [3, 8, 15];

/**
 * Starts a (queued) cluster sync and reloads the page data a few times
 * afterwards, so the result shows up without a manual refresh.
 */
export function useClusterSync(): {
    syncing: Ref<string | null>;
    startSync: (uuid: string) => void;
} {
    const syncing = ref<string | null>(null);
    let timers: Array<ReturnType<typeof setTimeout>> = [];

    const clearTimers = () => {
        for (const timer of timers) {
            clearTimeout(timer);
        }

        timers = [];
    };

    // The page may be left while the sync request runs: no reloads after that.
    let disposed = false;

    onScopeDispose(() => {
        disposed = true;
        clearTimers();
    });

    const startSync = (uuid: string) => {
        clearTimers();
        router.visit(sync(uuid), {
            preserveScroll: true,
            onStart: () => (syncing.value = uuid),
            onSuccess: () => {
                if (disposed) {
                    return;
                }

                timers = RELOAD_AFTER.map((seconds, index) =>
                    setTimeout(() => {
                        router.reload({
                            onFinish: () => {
                                if (index === RELOAD_AFTER.length - 1) {
                                    syncing.value = null;
                                }
                            },
                        });
                    }, seconds * 1000),
                );
            },
            onError: () => (syncing.value = null),
        });
    };

    return { syncing, startSync };
}
