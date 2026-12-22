import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { toast } from 'vue-sonner';
import { hasUnsavedChanges } from '@/lib/unsavedChanges';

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

        if (!hasUnsavedChanges() && !isTyping()) {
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
