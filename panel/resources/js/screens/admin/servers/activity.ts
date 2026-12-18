import { usePage } from '@inertiajs/vue3';
import { computed, ref, watch, type Ref } from 'vue';
import type { TaskProgress } from '@/types/admin';

// The caller owns polling. Application runs can also block VM operations.
export function useServerActivity<T extends TaskProgress>(
    props: Readonly<{ server: { busy: boolean }; tasks: T[] }>,
    appBusy: () => boolean = () => false,
) {
    const runningTasks = computed(() =>
        props.tasks.filter(
            (task) => task.status === 'queued' || task.status === 'running',
        ),
    );
    const busyReason = computed(() => {
        if (runningTasks.value.length) return 'task' as const;
        if (appBusy()) return 'app' as const;
        return props.server.busy ? ('server' as const) : null;
    });
    const busy = computed(() => busyReason.value !== null);
    return { runningTasks, busyReason, busy };
}

// Keep stable identifiers across translated labels and server changes. A
// direct task link overrides storage, as does a one-time app output reveal.
export function useServerTab<T extends string>(
    uuid: () => string,
    overview: T,
    allowed: (value: string) => value is T,
    preferred: () => T | null = () => null,
) {
    const page = usePage();
    const key = () => 'server-tab:' + uuid();
    const requested = () =>
        new URLSearchParams(page.url?.split('?')[1]).get('tab');
    function initial(): T {
        const forced = preferred();
        if (forced) return forced;
        const target = requested();
        if (target && allowed(target)) return target;
        try {
            const value = sessionStorage.getItem(key());
            if (value && allowed(value)) return value;
        } catch {
            // Storage may be unavailable.
        }
        return overview;
    }
    const tab = ref(initial()) as Ref<T>;
    watch([uuid, requested, preferred], () => {
        tab.value = initial();
    });
    watch(
        () => allowed(tab.value),
        (ok) => {
            if (!ok) tab.value = overview;
        },
    );
    watch(tab, (value) => {
        if (!allowed(value)) return;
        try {
            sessionStorage.setItem(key(), value);
        } catch {
            // Navigation still works without storage.
        }
    });
    return tab;
}
