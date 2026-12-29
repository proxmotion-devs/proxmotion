import { router } from '@inertiajs/vue3';

/**
 * What an administrator adjusted in their theme (docs/adr/0113). The root view
 * writes the CSS of the first page; every later answer of the server may carry
 * new values, e.g. after Settings > Appearance was saved.
 */
export function initializeThemeStyle(): void {
    router.on('success', (event) => {
        const css = event.detail.page.props.themeSettings?.css;
        const style = document.getElementById('theme-settings');
        if (typeof css === 'string' && style && style.textContent !== css) {
            style.textContent = css;
        }
    });
}
