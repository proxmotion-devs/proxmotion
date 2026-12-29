import { createInertiaApp, usePage } from '@inertiajs/vue3';
import { provideSSRWidth } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import ThemeConfirmationHost from '@/ThemeConfirmationHost.vue';
import { initializeTheme } from '@/composables/useAppearance';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { initializeConnectionToast } from '@/lib/connectionToast';
import { handleVueError, initializeErrorReporter } from '@/lib/errorReporter';
import { initializeFlashToast } from '@/lib/flashToast';
import { installI18n } from '@/lib/i18n';
import { initializePageLocale } from '@/lib/pageLocale';
import { initializeThemeStyle } from '@/lib/themeStyle';
import { initializeVersionReload } from '@/lib/versionReload';
import { visitOptions } from '@/lib/visitDefaults';

// The name of Panel settings > Branding (docs/adr/0053), read on every title.
const appName = () => usePage().props?.name || 'Proxmotion';

void createInertiaApp({
    pages: '../../themes/default/pages',
    // Page titles are passed as English keys and translated here.
    title: (title) => (title ? `${trans(title)} - ${appName()}` : appName()),
    layout: (name) => {
        switch (true) {
            case name === 'admin/themes/Index':
                return [AppLayout, ThemeConfirmationHost];
            // Error pages also open for visitors who are not signed in.
            case name.startsWith('auth/'):
            case name.startsWith('errors/'):
                return AuthLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            case name.startsWith('console/'):
                // The console uses the whole window.
                return [];
            default:
                return AppLayout;
        }
    },
    withApp: (app, { page }) => {
        installI18n(app, page.props.locale);
        app.config.errorHandler = handleVueError;

        // The server cannot know the viewport, so media queries (the sidebar's
        // mobile mode) are evaluated against a desktop width during SSR and
        // hydration; the real width takes over once the app has mounted.
        provideSSRWidth(1024, app);

        app.directive('focus', {
            mounted: (el: HTMLElement, shouldFocus) => {
                if (shouldFocus.value !== false) {
                    el.focus();
                }
            },
        });
    },
    progress: {
        color: '#4B5563',
    },
    // A form redirected to another resource of the same page starts it afresh.
    defaults: {
        visitOptions,
    },
});

// This will set light / dark mode on page load...
initializeTheme();

// This will listen for flash toast data from the server...
initializeFlashToast();

// ...and say so when the panel cannot be reached at all.
initializeConnectionToast();

// What fails in the browser is explained on the Errors page (docs/adr/0073).
initializeErrorReporter();

// Signing in or out may change the language without a full page load.
initializePageLocale();

// What an administrator adjusts in their theme applies at once.
initializeThemeStyle();

// Pages that poll load again once the panel was updated...
initializeVersionReload();
