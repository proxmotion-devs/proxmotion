import { readonly } from 'vue';
import { useAppearance as useCoreAppearance } from '@/composables/useAppearance';

// Preserve the existing internal API. SDK consumers write through the action
// so the DOM, local preference and server-rendered preference stay in sync.
export function useAppearance() {
    const { appearance, resolvedAppearance, updateAppearance } =
        useCoreAppearance();
    return {
        appearance: readonly(appearance),
        resolvedAppearance,
        updateAppearance,
    };
}
