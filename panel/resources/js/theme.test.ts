import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vite-plus/test';
import type { App } from 'vue';
import { updateTheme } from '@/composables/useAppearance';
import { installI18n } from '@/lib/i18n';
import Login from '@/pages/auth/Login.vue';
import Appearance from '@/pages/settings/Appearance.vue';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Form: {
        template: '<form><slot :errors="{}" :processing="false" /></form>',
    },
}));

it.each([
    ['en', 'Language', 'light'],
    ['tr', 'Dil', 'dark'],
] as const)(
    'renders inherited settings in %s with the selected heading',
    (locale, label, mode) => {
        updateTheme(mode);
        const view = mount(Appearance, {
            global: {
                plugins: [(app: App) => installI18n(app, locale)],
                stubs: {
                    Head: true,
                    AppearanceTabs: true,
                    LanguageSwitcher: true,
                },
            },
        });
        expect(view.text()).toContain(label);
        expect(document.documentElement.classList.contains('dark')).toBe(
            mode === 'dark',
        );
        expect(view.find('.harbor-heading').exists()).toBe(
            import.meta.env.PANEL_THEME === 'harbor',
        );
        view.unmount();
        updateTheme('light');
    },
);

it('keeps the sign-in form and route in the selected page', () => {
    const view = mount(Login, {
        props: { status: 'Ready', canResetPassword: false },
        global: {
            plugins: [(app: App) => installI18n(app, 'en')],
            directives: { focus: () => {} },
            stubs: { PasskeyVerify: true },
        },
    });
    expect(view.find('.harbor-login').exists()).toBe(
        import.meta.env.PANEL_THEME === 'harbor',
    );
    expect(view.text()).toContain('Ready');
    expect(view.get('form').attributes('method')).toBe('post');
    expect(view.get('input[name="password"]').attributes('autocomplete')).toBe(
        'current-password',
    );
    expect(view.get('[data-test="login-button"]').text()).toBe('Log in');
    view.unmount();
});
