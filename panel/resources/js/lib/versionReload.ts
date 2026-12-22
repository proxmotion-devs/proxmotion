import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { toast } from 'vue-sonner';
import { onScopeDispose } from 'vue';
import { hasUnsavedChanges } from '@/lib/unsavedChanges';

const shown = new Set<() => boolean>();

/**
 * Marks a page as showing something it cannot show again, e.g. a new secret:
 * while `present()` is true, an update of the panel never reloads the page by
 * itself.
 */
export function useShownOnce(present: () => boolean): void {
    shown.add(present);
    onScopeDispose(() => shown.delete(present));
}

/** Dialogs hold forms and confirmations that rarely register their edits. */
function isDialogOpen(): boolean {
    return (
        document.querySelector(
            '[role="dialog"], [role="alertdialog"], dialog[open]',
        ) !== null
    );
}

function isTyping(): boolean {
    return (
        document.activeElement?.matches(
            'input, textarea, select, [contenteditable="true"]',
        ) ?? false
    );
}

/**
 * Loads the page again once the panel was updated. Inertia does that itself
 * for visits, but ignores it for background reloads: a page that polls would
 * keep its old figures for good, *Updates* also the state of the upgrade.
 * While something could be lost the administrator decides.
 */
export function initializeVersionReload(
    reload: () => void = () => window.location.reload(),
): void {
    router.on('location', (event) => {
        const { url, versionChange } = event.detail;

        // Another address is a visit, which Inertia follows by itself.
        if (
            !versionChange ||
            url.pathname !== window.location.pathname ||
            url.search !== window.location.search
        ) {
            return;
        }

        if (
            !hasUnsavedChanges() &&
            !isTyping() &&
            !isDialogOpen() &&
            ![...shown].some((present) => present())
        ) {
            reload();

            return;
        }

        toast.info(trans('The panel was updated. Reload the page to go on.'), {
            id: 'panel-updated',
            duration: Number.POSITIVE_INFINITY,
            action: { label: trans('Reload'), onClick: () => reload() },
        });
    });
}
