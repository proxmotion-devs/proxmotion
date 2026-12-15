import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { defineComponent, isReadonly, reactive, type App } from 'vue';
import {
    useAppearance,
    useAuth,
    useBranding,
    useLocale,
    usePermissions,
} from '@proxmotion/theme-sdk';
import { installI18n } from '@/lib/i18n';

const patch = vi.fn();
const page = reactive({
    props: {
        branding: { name: 'First', logo_url: null as string | null },
        auth: {
            user: null as null | {
                name: string;
                email: string;
                internal: string;
            },
        },
        manageThemes: false,
        locale: 'en',
        availableLocales: ['en', 'tr'],
    },
});
vi.mock('@inertiajs/vue3', () => ({
    usePage: () => page,
    router: { patch: (...args: unknown[]) => patch(...args) },
}));

// An independent view consumes only the SDK. The test harness supplies the panel plugins.
const Header = defineComponent({
    setup() {
        const { user, authenticated } = useAuth();
        const { manageThemes } = usePermissions();
        const branding = useBranding();
        const { locale, availableLocales, pending, error, updateLocale, t } =
            useLocale();
        return {
            user,
            authenticated,
            manageThemes,
            branding,
            locale,
            availableLocales,
            pending,
            error,
            updateLocale,
            t,
        };
    },
    template:
        '<header><span v-if="error" role="alert">{{error}}</span>{{ branding.name }} {{ user?.name }} {{ t(":count addresses added.",{count:"3"}) }}</header>',
});
it('keeps the current locale on rejection and accepts an explicit retry', async () => {
    const view = mountHeader();
    view.vm.updateLocale('tr');
    const first = patch.mock.calls[0][2];
    first.onStart();
    first.onError({ locale: ['Language unavailable.'] });
    first.onFinish();
    await view.vm.$nextTick();
    expect(view.get('[role=alert]').text()).toBe('Language unavailable.');
    expect(view.vm.locale).toBe('en');
    expect(view.vm.pending).toBe(false);
    view.vm.updateLocale('tr');
    const retry = patch.mock.calls[1][2];
    retry.onStart();
    expect(view.vm.error).toBeNull();
    retry.onFlash({ toast: { type: 'error', message: 'Denied' } });
    await retry.onSuccess({ props: { locale: 'tr' } });
    retry.onFinish();
    expect(document.documentElement.lang).toBe('en');
    expect(view.vm.error).toBe('Denied');
    view.unmount();
});

const mountHeader = () =>
    mount(Header, {
        global: {
            plugins: [(app: App) => installI18n(app, page.props.locale)],
        },
    });

afterEach(() => {
    patch.mockClear();
    vi.unstubAllGlobals();
    document.documentElement.lang = 'en';
    document.documentElement.classList.remove('dark');
    localStorage.removeItem('appearance');
    document.cookie = 'appearance=;path=/;max-age=0';
    page.props.auth.user = null;
    page.props.manageThemes = false;
    page.props.locale = 'en';
    page.props.branding = { name: 'First', logo_url: null };
});

it('reacts to replaced page props without forwarding private user fields', async () => {
    const view = mountHeader();
    expect(view.vm.user).toBeNull();
    expect(view.vm.authenticated).toBe(false);
    expect(view.vm.manageThemes).toBe(false);
    expect(isReadonly(view.vm.branding)).toBe(true);
    expect(isReadonly(view.vm.availableLocales)).toBe(true);
    page.props = {
        ...page.props,
        branding: { name: 'Second', logo_url: '/logo' },
        auth: {
            user: {
                name: 'Alex',
                email: 'alex@example.org',
                internal: 'private',
            },
        },
        manageThemes: true,
    };
    await view.vm.$nextTick();
    expect(view.text()).toContain('Second Alex');
    expect(view.vm.branding.logo_url).toBe('/logo');
    expect(view.vm.authenticated).toBe(true);
    expect(view.vm.user).not.toHaveProperty('internal');
    expect(Object.isFrozen(view.vm.user)).toBe(true);
    expect(view.vm.manageThemes).toBe(true);
    page.props.manageThemes = false;
    page.props.auth.user = null;
    expect(view.vm.manageThemes).toBe(false);
    expect(view.vm.user).toBeNull();
    expect(patch).not.toHaveBeenCalled();
    view.unmount();
});

it('uses the confirmed locale and releases pending state after cancelled visits', async () => {
    const view = mountHeader();
    expect(view.text()).toContain('3 addresses added.');
    view.vm.updateLocale('unknown');
    view.vm.updateLocale('en');
    expect(patch).not.toHaveBeenCalled();
    view.vm.updateLocale('tr');
    expect(view.vm.pending).toBe(false);
    patch.mock.calls[0][2].onStart();
    view.vm.updateLocale('tr');
    expect(patch).toHaveBeenCalledOnce();
    expect(view.vm.pending).toBe(true);
    patch.mock.calls[0][2].onFinish();
    expect(view.vm.pending).toBe(false);
    expect(view.vm.locale).toBe('en');
    view.vm.updateLocale('tr');
    page.props.locale = 'tr';
    const options = patch.mock.calls[1][2];
    options.onStart();
    await options.onSuccess(page);
    options.onFinish();
    await flushPromises();
    expect(document.documentElement.lang).toBe('tr');
    expect(view.text()).toContain('3 adres eklendi.');
    expect(view.vm.locale).toBe('tr');
    view.unmount();
});

it('shares the bootstrap listener and keeps system changes separate from explicit choices', async () => {
    const media = { matches: false, addEventListener: vi.fn() };
    vi.stubGlobal('matchMedia', () => media);
    const { initializeTheme } = await import('@/composables/useAppearance');
    initializeTheme();
    initializeTheme();
    const component = defineComponent({
        setup: useAppearance,
        template: '<span>{{resolvedAppearance}}</span>',
    });
    const first = mount(component);
    const second = mount(component);
    expect(media.addEventListener).toHaveBeenCalledOnce();
    const change = media.addEventListener.mock.calls[0][1];
    media.matches = true;
    change(media);
    await second.vm.$nextTick();
    expect(second.text()).toBe('dark');
    expect(document.documentElement.classList.contains('dark')).toBe(true);
    first.vm.updateAppearance('light');
    expect(second.vm.appearance).toBe('light');
    expect(localStorage.getItem('appearance')).toBe('light');
    expect(document.cookie).toContain('appearance=light');
    change(media);
    expect(second.vm.resolvedAppearance).toBe('light');
    expect(document.documentElement.classList.contains('dark')).toBe(false);
    first.vm.updateAppearance('system');
    expect(second.vm.resolvedAppearance).toBe('dark');
    first.unmount();
    second.unmount();
});
