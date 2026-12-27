import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vite-plus/test';
import type { App } from 'vue';
import { updateTheme } from '@/composables/useAppearance';
import { installI18n } from '@/lib/i18n';
import Themes from '@/components/ThemeManager.vue';
import ThemePreview from '@/components/ThemePreview.vue';
import Login from '@/pages/auth/Login.vue';
import Appearance from '@/pages/settings/Appearance.vue';

const page = vi.hoisted(() => ({
    props: { locale: 'en', availableLocales: ['en', 'tr'] },
}));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    usePage: () => page,
    Head: { render: () => null },
    Form: {
        template: '<form><slot :errors="{}" :processing="false" /></form>',
    },
}));

it('lists themes with one active choice and disables missing builds', async () => {
    const base = {
        version: '1.0.0',
        parent: null,
        publisher: null,
        package: false,
        available: true,
        preview: null,
    };
    const view = mount(Themes, {
        props: {
            active: 'default',
            selected: 'default',
            forced: false,
            feed: false,
            inspection: null,
            updates: null,
            themes: [
                { ...base, key: 'default', name: 'Default' },
                { ...base, key: 'harbor', name: 'Harbor' },
                { ...base, key: 'gone', name: 'Unavailable', available: false },
            ],
        },
        global: { plugins: [(app: App) => installI18n(app, 'en')] },
    });
    const picker = view.get<HTMLInputElement>('input[type="file"]');
    const clear = vi.spyOn(picker.element, 'value', 'set');
    await picker.trigger('change');
    expect(clear).toHaveBeenCalledWith('');
    clear.mockRestore();
    const cards = view.findAll('li, article');
    expect(cards).toHaveLength(3);
    expect(cards[0].text()).toContain('Active');
    expect(cards[1].get('button').text()).toBe('Activate');
    expect(cards[2].get('button').attributes('disabled')).toBeDefined();
    await view.setProps({ active: 'harbor', selected: 'harbor' });
    expect(cards[1].text()).toContain('Active');
    expect(cards[0].get('button').text()).toBe('Activate');
    view.unmount();
});

it.each([
    ['en', 'Language', 'light'],
    ['tr', 'Dil', 'dark'],
] as const)(
    'renders inherited settings in %s with the selected heading',
    (locale, label, mode) => {
        page.props.locale = locale;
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

it('shows a package screenshot in the theme preview', () => {
    const preview = '/theme-previews/sample/1.0.0/digest/preview.png';
    const view = mount(ThemePreview, {
        props: { theme: { key: 'sample@1.0.0', name: 'Sample', preview } },
    });
    expect(view.get('img').attributes('src')).toBe(preview);
    expect(view.get('img').attributes('loading')).toBe('lazy');
    view.unmount();
});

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
