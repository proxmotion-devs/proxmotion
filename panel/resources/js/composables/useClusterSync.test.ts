import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { effectScope } from 'vue';
import { useClusterSync } from '@/composables/useClusterSync';

const { router } = vi.hoisted(() => ({
    router: { visit: vi.fn(), reload: vi.fn() },
}));

vi.mock('@inertiajs/vue3', () => ({ router }));

beforeEach(() => vi.useFakeTimers());
afterEach(() => {
    vi.useRealTimers();
    vi.clearAllMocks();
});

it('reloads the page a few times after a sync started', () => {
    const scope = effectScope();
    const sync = scope.run(() => useClusterSync())!;

    sync.startSync('cluster-1');
    router.visit.mock.calls[0][1].onSuccess();
    vi.advanceTimersByTime(15_000);

    expect(router.reload).toHaveBeenCalledTimes(3);
    scope.stop();
});

it('schedules no reload when the page was left while the sync request ran', () => {
    const scope = effectScope();
    const sync = scope.run(() => useClusterSync())!;

    sync.startSync('cluster-1');
    scope.stop();
    router.visit.mock.calls[0][1].onSuccess();
    vi.advanceTimersByTime(15_000);

    expect(router.reload).not.toHaveBeenCalled();
});
