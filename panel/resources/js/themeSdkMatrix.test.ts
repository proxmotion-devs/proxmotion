import { mount, enableAutoUnmount, flushPromises } from '@vue/test-utils';
import { afterEach, it, expect, vi } from 'vite-plus/test';
import { type App, nextTick } from 'vue';
import { installI18n } from '@/lib/i18n';
import { updateTheme } from '@/composables/useAppearance';
import Servers from '@/pages/admin/servers/Index.vue';
import type { ServerListProps } from '@proxmotion/theme-sdk';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href.url??href"><slot/></a>',
    },
    router: { visit },
}));
enableAutoUnmount(afterEach);
afterEach(() => {
    vi.clearAllMocks();
    updateTheme('light');
});

const compass = import.meta.env.PANEL_THEME === 'compass';
for (const locale of ['en', 'tr']) {
    for (const mode of ['light', 'dark'] as const) {
        it(`renders the selected server controls in ${locale} / ${mode}`, async () => {
            updateTheme(mode);
            const tr = locale === 'tr';
            const url = '/admin/servers?search=web&page=2';
            const props: ServerListProps = {
                search: 'web',
                status: null,
                showTerminated: false,
                servers: {
                    current_page: 1,
                    last_page: 2,
                    total: 51,
                    links: [
                        { url: null, label: '&laquo;', active: false },
                        { url: null, label: '1', active: true },
                        { url, label: '2', active: false },
                        { url, label: '&raquo;', active: false },
                    ],
                    data: [
                        {
                            uuid: 'demo',
                            hostname: 'web.example',
                            vm_name: null,
                            status: 'active',
                            can_terminate: true,
                            vmid: 101,
                            billing_system: null,
                            external_id: null,
                            external_client_id: null,
                            node: 'node',
                            location: 'west',
                            package: 'small',
                            addresses: [],
                            unprotected: false,
                            card_drift: false,
                        },
                    ],
                },
            };
            const view = mount(Servers, {
                attachTo: document.body,
                props,
                global: { plugins: [(app: App) => installI18n(app, locale)] },
            });
            expect(document.documentElement.classList.contains('dark')).toBe(
                mode === 'dark',
            );
            expect(view.find('[data-compass="server-tools"]').exists()).toBe(
                compass,
            );
            expect(view.find('[data-compass="pager"]').exists()).toBe(compass);
            const pager = view.get('[data-test="pagination"]');
            expect(pager.get('[aria-disabled="true"]').text()).toBe(
                tr ? 'Geri' : 'Previous',
            );
            expect(
                pager
                    .findAll('a')
                    .find((a) => a.text() === (tr ? 'İleri' : 'Next'))
                    ?.attributes('href'),
            ).toBe(url);
            const input = view.get<HTMLInputElement>('input[type="search"]');
            expect(input.attributes('aria-label')).toBe(
                tr ? 'Sunucularda ara' : 'Search servers',
            );
            input.element.focus();
            expect(document.activeElement).toBe(input.element);
            await input.setValue('  edge  ');
            expect(visit).not.toHaveBeenCalled();
            await view.get('[role="search"]').trigger('submit');
            expect(visit.mock.calls[0][0].url).toBe(
                '/admin/servers?search=edge',
            );
            const all = view.get<HTMLElement>(
                '[data-test="select-all-servers"]',
            );
            all.element.click();
            await nextTick();
            const button = view
                .findAll('button')
                .find((b) =>
                    b
                        .text()
                        .includes(
                            tr
                                ? 'Seçili sunucuları sil'
                                : 'Delete selected servers',
                        ),
                )!;
            await button.trigger('click');
            await flushPromises();
            const confirm = document.querySelector<HTMLInputElement>(
                '#bulk-termination-confirmation',
            )!;
            expect(confirm.closest('form')?.textContent).toContain(
                tr ? 'ONAYLIYORUM' : 'I CONFIRM',
            );
            confirm.focus();
            confirm.dispatchEvent(
                new KeyboardEvent('keydown', {
                    key: 'Escape',
                    bubbles: true,
                    cancelable: true,
                }),
            );
            await flushPromises();
            if (compass) {
                expect(
                    view.find('#bulk-termination-confirmation').exists(),
                ).toBe(false);
            } else {
                expect(
                    view.getComponent({ name: 'FormDialog' }).props('open'),
                ).toBe(false);
            }
            expect(visit).toHaveBeenCalledOnce();
        });
    }
}
