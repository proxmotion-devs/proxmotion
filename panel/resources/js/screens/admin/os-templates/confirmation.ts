import { router } from '@inertiajs/vue3';
import { onScopeDispose, reactive, ref, watch } from 'vue';
import type { RouteDefinition } from '@/wayfinder';

// A pending confirmation belongs to the exact draft and server selected.
export function useDraftRun() {
    const draftRun = ref<DraftConfirmation | null>(null);
    let stop: (() => void) | undefined;
    function clear() {
        stop?.();
        stop = undefined;
        if (draftRun.value) draftRun.value.confirm_hostname = '';
        draftRun.value = null;
    }
    function requestConfirmation(
        form: DraftConfirmation,
        valid: () => boolean,
    ) {
        clear();
        if (!valid()) return;
        draftRun.value = form;
        stop = watch(
            valid,
            (ok) => {
                if (!ok) clear();
            },
            { flush: 'sync' },
        );
    }
    onScopeDispose(clear);
    return { draftRun, requestConfirmation, clear };
}
export type DraftConfirmation = ReturnType<typeof draftConfirmation>;
export function draftConfirmation(
    hostname: string,
    action: RouteDefinition<'post'>,
    data: Record<string, unknown>,
    started: () => void,
) {
    const state = reactive({
        hostname,
        confirm_hostname: '',
        processing: false,
        error: '',
        get matches(): boolean {
            return (
                this.confirm_hostname.trim().toLowerCase() ===
                hostname.toLowerCase()
            );
        },
        submit(close: () => void) {
            if (!state.matches || state.processing) return;
            state.processing = true;
            router.visit(action, {
                preserveScroll: true,
                data: { ...data, confirm_hostname: state.confirm_hostname },
                onError: (errors) => {
                    state.error = errors.confirm_hostname ?? '';
                },
                onFinish: () => {
                    state.processing = false;
                },
                onSuccess: () => {
                    close();
                    started();
                },
            });
        },
    });
    return state;
}
