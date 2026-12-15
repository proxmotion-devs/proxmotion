import { mount } from '@vue/test-utils';
import { expect, expectTypeOf, it, vi } from 'vite-plus/test';
import { defineComponent, h, nextTick, reactive } from 'vue';
import { renderToString } from 'vue/server-renderer';
import {
    useFormatters,
    type ThemeFormatters,
    type ThemeForm,
    type ThemeFilters,
    type ThemeConfirmation,
    type ThemeTable,
    type ThemePaginator,
    type ThemeSelection,
} from '@proxmotion/theme-sdk';

const page = reactive({ props: { locale: 'en' } });
vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

it('keeps drafts writable and derived state read-only through the public entry point', () => {
    type Fields = { name: string };
    type Form = ThemeForm<Fields>;
    expectTypeOf<Form['submit']>().parameters.toEqualTypeOf<[]>();
    expectTypeOf<Form['errors']['value'][string]>().toEqualTypeOf<
        string | undefined
    >();
    expectTypeOf<ThemeTable<Fields>['selection']>().toEqualTypeOf<
        ThemeSelection<string> | undefined
    >();
    expectTypeOf<ThemePaginator['links'][number]['url']>().toEqualTypeOf<
        string | null
    >();
    expectTypeOf<
        ThemeConfirmation<'remove'>['confirm']
    >().parameters.toEqualTypeOf<[]>();
    expectTypeOf(useFormatters).returns.toEqualTypeOf<ThemeFormatters>();
    function bindings(form: Form, filters: ThemeFilters<Fields>) {
        form.values.name = 'sample';
        filters.draft.name = 'sample';
        // @ts-expect-error Only the controller can mark a form as processing.
        form.processing.value = true;
        // @ts-expect-error A draft must be applied through the controller.
        filters.applied.value.name = 'other';
        // @ts-expect-error A theme cannot pass an endpoint to submit.
        form.submit('/admin');
    }
    expectTypeOf(bindings).toBeFunction();
});

it('updates extracted formatters in place on a page locale change', async () => {
    page.props.locale = 'en';
    const view = mount({
        setup() {
            const {
                formatNumber,
                formatPercent,
                formatBytes,
                formatTraffic,
                formatMib,
                formatByteRate,
                formatBitRate,
                formatUsageValue,
            } = useFormatters();
            return () =>
                [
                    formatNumber(1234.56),
                    formatPercent(12.56),
                    formatBytes(1536),
                    formatTraffic(1500),
                    formatMib(1536),
                    formatByteRate(1500000),
                    formatBitRate(1550000),
                    formatUsageValue('MB/s', 2.5),
                ].join(' | ');
        },
    });
    expect(view.text()).toBe(
        '1,234.6 | 12.6% | 1.5 KiB | 1.5 KB | 1.5 GiB | 1.5 MB/s | 12.4 Mbps | 2.5 MB/s',
    );
    page.props.locale = 'tr';
    await nextTick();
    expect(view.text()).toBe(
        '1.234,6 | %12,6 | 1,5 KiB | 1,5 KB | 1,5 GiB | 1,5 MB/s | 12,4 Mbps | 2,5 MB/s',
    );
    view.unmount();
});

it.each(['en', 'tr'])(
    'distinguishes missing, zero and unlimited in %s',
    (locale) => {
        page.props.locale = locale;
        const view = mount({
            setup() {
                const f = useFormatters();
                expect(f.formatDateTime(null)).toBe('—');
                expect(f.formatBytes(undefined)).toBe('—');
                expect(f.formatTraffic(null)).toBe('∞');
                expect(f.formatBitRate(null)).toBe('—');
                expect(f.formatByteRate(undefined)).toBe('—');
                expect(f.formatTraffic(0)).toBe('0 B');
                expect(f.formatMib(0)).toBe('0 B');
                expect(f.formatBitRate(0)).toBe('0 bps');
                expect(f.percentage(0, 5)).toBe(0);
                expect(f.percentage(1, 3)).toBe(33);
                expect(f.percentage(1, 0)).toBeNull();
                return () => null;
            },
        });
        view.unmount();
    },
);

it.each(['en', 'tr'])(
    'uses UTC through the first render and browser time after mount in %s',
    async (locale) => {
        page.props.locale = locale;
        const iso = '2026-12-15T23:45:00Z';
        const expected = (timeZone?: string) =>
            new Intl.DateTimeFormat(locale, {
                dateStyle: 'medium',
                timeStyle: 'short',
                timeZone,
            }).format(new Date(iso));
        const utc = expected('UTC'),
            local = expected();
        const component = defineComponent({
            setup() {
                const { formatDateTime } = useFormatters();
                return () => h('span', formatDateTime(iso));
            },
        });
        expect(await renderToString(h(component))).toBe(
            '<span>' + utc + '</span>',
        );
        const spy = vi.spyOn(Intl, 'DateTimeFormat');
        try {
            const view = mount(component);
            expect(view.text()).toBe(utc);
            expect(spy).toHaveBeenCalledWith(
                locale,
                expect.objectContaining({ timeZone: 'UTC' }),
            );
            await nextTick();
            expect(view.text()).toBe(local);
            expect(spy).toHaveBeenLastCalledWith(
                locale,
                expect.objectContaining({ timeZone: undefined }),
            );
            view.unmount();
        } finally {
            spy.mockRestore();
        }
    },
);
