import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { LeavingVisit } from '@/lib/unsavedChanges';
import { hasUnsavedChanges, leavesPage } from '@/lib/unsavedChanges';

/**
 * Asks before edits are lost (`useUnsavedChanges`): a visit to another page
 * waits for the panel's own question, closing or reloading the tab for the
 * browser's. Mounted once by the app layouts.
 */
export function useUnsavedChangesGuard() {
    const open = ref(false);
    const pending = ref<string | null>(null);
    // Set for the one visit the administrator chose to make anyway.
    let leaving: string | null = null;
    function cancel() {
        pending.value = null;
        open.value = false;
    }

    const onBefore = (event: CustomEvent<{ visit: LeavingVisit }>) => {
        const visit = event.detail.visit;

        if (!leavesPage(visit, new URL(window.location.href))) {
            return;
        }

        if (leaving === visit.url.href) {
            leaving = null;

            return;
        }

        if (!hasUnsavedChanges()) {
            return;
        }

        event.preventDefault();
        pending.value = visit.url.href;
        open.value = true;
    };

    const onBeforeUnload = (event: BeforeUnloadEvent) => {
        if (hasUnsavedChanges()) {
            event.preventDefault();
            // Older browsers only ask when a value is set.
            event.returnValue = '';
        }
    };

    const leave = () => {
        if (pending.value === null) {
            return;
        }

        leaving = pending.value;
        cancel();
        router.visit(leaving);
    };

    let stopListening: (() => void) | undefined;

    onMounted(() => {
        stopListening = router.on('before', onBefore);
        window.addEventListener('beforeunload', onBeforeUnload);
    });

    onBeforeUnmount(() => {
        cancel();
        leaving = null;
        stopListening?.();
        window.removeEventListener('beforeunload', onBeforeUnload);
    });
    return { open, leave, cancel };
}
