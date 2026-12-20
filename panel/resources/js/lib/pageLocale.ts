import { router } from '@inertiajs/vue3';
import { I18n } from 'laravel-vue-i18n';

/**
 * Follows the locale the server sends with each page. The language is applied
 * when the app boots and when the administrator switches it, but a visit can
 * change it too: signing in loads the administrator's saved language, signing
 * out falls back to the browser's, and another tab may have switched it.
 * Without this, such pages kept the previous language until a full reload.
 */
export function initializePageLocale(): void {
    router.on('navigate', (event) => {
        const locale = event.detail.page.props.locale;

        if (
            typeof locale !== 'string' ||
            locale === document.documentElement.lang
        ) {
            return;
        }

        document.documentElement.lang = locale;
        // The messages are bundled (lib/i18n.ts), so this applies at once.
        I18n.getSharedInstance().loadLanguage(locale);
    });
}
