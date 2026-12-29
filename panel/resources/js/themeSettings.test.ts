import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { nextTick, reactive, type App } from 'vue';
import { initializeThemeStyle } from '@/lib/themeStyle';
import { installI18n } from '@/lib/i18n';
import Appearance from '@/pages/settings/Appearance.vue';
import {
    useThemeSetting,
    type AppearanceProps,
    type ThemeSettingField,
} from '@proxmotion/theme-sdk';

const page = reactive({
    props: {
        locale: 'en',
        availableLocales: ['en', 'tr'],
        auth: { user: null },
        themeSettings: undefined as AppearanceProps['themeSettings'],
    },
});
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => page,
    setLayoutProps: vi.fn(),
    Head: { render: () => null },
    Link: { template: '<a><slot/></a>' },
}));
const global = { plugins: [(app: App) => installI18n(app, 'en')] };
const field = (change: Partial<ThemeSettingField>): ThemeSettingField => ({
    key: 'x',
    type: 'text',
    label: 'X',
    description: null,
    group: null,
    default: '',
    options: [],
    min: null,
    max: null,
    step: null,
    unit: '',
    maxLength: 200,
    ...change,
});
const fields = [
    field({
        key: 'layout',
        type: 'select',
        label: 'Placement',
        default: 'box',
        options: [
            { value: 'box', label: 'Box' },
            { value: 'dock', label: 'Dock' },
        ],
    }),
    field({
        key: 'radius',
        type: 'range',
        label: 'Corners',
        default: 0.5,
        min: 0,
        max: 1,
        step: 0.25,
        unit: 'rem',
    }),
    field({ key: 'dense', type: 'boolean', label: 'Dense', default: false }),
];
const props = (values: Record<string, string | number | boolean>) => ({
    themeSettingsForm: { theme: 'default', name: 'Default', fields },
    themeSettings: { values, css: '' },
});
const saved = { layout: 'box', radius: 0.5, dense: false };

beforeEach(() => vi.restoreAllMocks());

it('saves what was adjusted and offers the defaults only when something differs', async () => {
    const put = vi.spyOn(router, 'put').mockImplementation(() => {});
    const v = mount(Appearance, { global, props: props(saved) });
    const button = (text: string) =>
        v.findAll('button').find((b) => b.text().includes(text));
    expect(button('Save')!.attributes('disabled')).toBeDefined();
    expect(button("Use the theme's defaults")).toBeUndefined();

    await v.get('input[type=range]').setValue('0.75');
    await v.get('input[type=checkbox]').setValue(true);
    const select = v
        .findAll('select')
        .find((s) => s.find('option[value=dock]').exists())!;
    await select.setValue('dock');
    await v.get('form').trigger('submit');
    expect(put.mock.calls[0]![0]).toBe('/settings/appearance/settings');
    expect(put.mock.calls[0]![1]).toEqual({
        theme: 'default',
        values: { layout: 'dock', radius: 0.75, dense: true },
    });

    // A refusal answers with the values of before and keeps the entries.
    await v.setProps(props(saved));
    expect(button('Save')!.attributes('disabled')).toBeUndefined();

    await v.setProps(props({ layout: 'dock', radius: 0.75, dense: true }));
    await nextTick();
    expect(button('Save')!.attributes('disabled')).toBeDefined();
    await button("Use the theme's defaults")!.trigger('click');
    expect(put.mock.calls[1]![1]).toEqual({ theme: 'default', values: null });
    v.unmount();
});

it('shows no form for a theme without settings', () => {
    const v = mount(Appearance, { global });
    expect(v.find('form').exists()).toBe(false);
    v.unmount();
});

it('reads a setting, or the fallback where the theme has none', () => {
    page.props.themeSettings = undefined;
    const layout = useThemeSetting<string>('layout', 'box');
    expect(layout.value).toBe('box');
    page.props.themeSettings = { values: { layout: 'dock' }, css: '' };
    expect(layout.value).toBe('dock');
    page.props.themeSettings = { values: { layout: 3 }, css: '' };
    expect(layout.value).toBe('box');
});

it('applies saved values to the open page', () => {
    let listener: (event: unknown) => void = () => {};
    vi.spyOn(router, 'on').mockImplementation(((
        _: string,
        callback: (event: unknown) => void,
    ) => {
        listener = callback;
        return () => {};
    }) as never);
    document.head.innerHTML = '<style id="theme-settings"></style>';
    initializeThemeStyle();
    const answer = (themeSettings?: object) =>
        listener({ detail: { page: { props: { themeSettings } } } });
    answer({ css: 'html:root{--radius:1rem;}' });
    const style = document.getElementById('theme-settings')!;
    expect(style.textContent).toContain('--radius:1rem');
    answer();
    expect(style.textContent).toContain('--radius:1rem');
    answer({ css: '' });
    expect(style.textContent).toBe('');
});
