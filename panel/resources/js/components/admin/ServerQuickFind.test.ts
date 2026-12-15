import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import ServerQuickFind from '@/components/admin/ServerQuickFind.vue';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    router: { visit, on: vi.fn() },
    Link: {
        props: ['href'],
        template: '<a :href="href?.url ?? href"><slot /></a>',
    },
}));

const mountFind = () =>
    mount(ServerQuickFind, {
        global: { mocks: { $t: (key: string) => key } },
        attachTo: document.body,
    });

describe('ServerQuickFind', () => {
    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        visit.mockClear();
        document.body.innerHTML = '';
    });

    it('opens the server list searched for what was typed', async () => {
        const wrapper = mountFind();
        await wrapper.find('input').setValue('  203.0.113.45 ');
        await wrapper.find('form').trigger('submit');

        expect(visit).toHaveBeenCalledOnce();
        expect(visit.mock.calls[0][0].url).toBe(
            '/admin/servers?search=203.0.113.45',
        );
        wrapper.unmount();
    });

    it('opens the whole list when nothing was typed', async () => {
        const wrapper = mountFind();
        await wrapper.find('form').trigger('submit');

        expect(visit.mock.calls[0][0].url).toBe('/admin/servers');
        wrapper.unmount();
    });

    it('opens a search box in a sheet on phones', async () => {
        const wrapper = mountFind();
        await wrapper
            .find('[data-test="server-quick-find-phone"]')
            .trigger('click');
        await flushPromises();

        const input = document.querySelector<HTMLInputElement>(
            '[data-test="server-quick-find-phone-input"]',
        );
        expect(input).not.toBeNull();
        expect(document.activeElement).toBe(input);

        input!.value = 'web1';
        input!.dispatchEvent(new Event('input'));
        input!.form!.dispatchEvent(new Event('submit'));

        expect(visit.mock.calls[0][0].url).toBe('/admin/servers?search=web1');
        wrapper.unmount();
    });

    it('takes focus on Ctrl+K', () => {
        const wrapper = mountFind();
        window.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'k', ctrlKey: true }),
        );

        expect(document.activeElement).toBe(wrapper.find('input').element);
        wrapper.unmount();
    });

    const response = (hostname: string) =>
        new Response(
            JSON.stringify({
                groups: [
                    {
                        type: 'server',
                        items: [
                            {
                                key: 'demo',
                                label: hostname,
                                vmid: 101,
                                node: 'node-a',
                                address: '203.0.113.2',
                                status: 'active',
                            },
                        ],
                    },
                ],
            }),
        );

    it('debounces edits and opens the selected server', async () => {
        vi.useFakeTimers();
        const request = vi.fn().mockResolvedValue(response('web01'));
        vi.stubGlobal('fetch', request);
        const view = mountFind();
        const input = view.get('input');
        await input.setValue('w');
        await vi.advanceTimersByTimeAsync(300);
        await input.setValue('we');
        await vi.advanceTimersByTimeAsync(200);
        await input.setValue('web');
        await vi.advanceTimersByTimeAsync(249);
        expect(request).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(1);
        expect(request).toHaveBeenCalledOnce();
        expect(request.mock.calls[0][0]).toBe('/admin/search?search=web');
        expect(view.get('[role=option]').text()).toContain('web01');
        await input.trigger('keydown', { key: 'ArrowUp' });
        expect(input.attributes('aria-activedescendant')).toBe(
            view.get('[role=option]').attributes('id'),
        );
        await view.get('form').trigger('submit');
        expect(visit.mock.calls[0][0].url).toBe('/admin/servers/demo');
        view.unmount();
    });

    it('ignores stale results even if the old request completes after cancellation', async () => {
        vi.useFakeTimers();
        const first = Promise.withResolvers<Response>();
        const request = vi
            .fn()
            .mockReturnValueOnce(first.promise)
            .mockResolvedValueOnce(response('new'));
        vi.stubGlobal('fetch', request);
        const view = mountFind();
        const input = view.get('input');
        await input.setValue('old');
        await vi.advanceTimersByTimeAsync(250);
        await input.setValue('new');
        expect(request.mock.calls[0][1].signal.aborted).toBe(true);
        await vi.advanceTimersByTimeAsync(250);
        first.resolve(response('old'));
        await vi.advanceTimersByTimeAsync(1);
        expect(view.get('[role=option]').text()).toContain('new');
        await input.trigger('keydown', { key: 'Escape' });
        expect(view.find('[role=listbox]').exists()).toBe(false);
        window.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'k', ctrlKey: true }),
        );
        await vi.advanceTimersByTimeAsync(1);
        expect(view.find('[role=listbox]').exists()).toBe(true);
        await input.setValue('');
        await vi.advanceTimersByTimeAsync(300);
        expect(request).toHaveBeenCalledTimes(2);
        view.unmount();
    });

    it('keeps partial results navigable across groups and skips headings', async () => {
        vi.useFakeTimers();
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(
                new Response(
                    JSON.stringify({
                        incomplete: true,
                        groups: [
                            {
                                type: 'location',
                                items: [{ key: 'demo', label: 'Demo' }],
                            },
                            {
                                type: 'page',
                                items: [
                                    {
                                        key: 'settings.backups',
                                        label: 'Backups',
                                    },
                                ],
                            },
                        ],
                    }),
                ),
            ),
        );
        const view = mountFind();
        const input = view.get('input');
        await input.setValue('back');
        await vi.advanceTimersByTimeAsync(250);
        expect(view.text()).toContain('Some results are unavailable.');
        expect(view.findAll('[role=group]')).toHaveLength(2);
        await input.trigger('keydown', { key: 'ArrowDown' });
        await input.trigger('keydown', { key: 'ArrowDown' });
        expect(view.get('[aria-selected=true]').text()).toBe('Backups');
        await view.get('form').trigger('submit');
        expect(visit.mock.calls[0][0].url).toBe('/admin/settings/backups');
        view.unmount();
    });

    it('keeps list navigation available when suggestions fail', async () => {
        vi.useFakeTimers();
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(new Response(null, { status: 429 })),
        );
        const view = mountFind();
        await view.get('input').setValue('fail');
        await vi.advanceTimersByTimeAsync(250);
        expect(view.get('[role=status]').text()).toContain('unavailable');
        await view.findAll('form button').at(-1)!.trigger('click');
        expect(visit.mock.calls[0][0].url).toBe('/admin/servers?search=fail');
        view.unmount();
    });
});
