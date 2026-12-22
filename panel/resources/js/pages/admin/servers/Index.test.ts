import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import { nextTick, reactive } from 'vue';
import Index from '@/pages/admin/servers/Index.vue';
import type { ServerListItem } from '@/types/admin';

const { submit } = vi.hoisted(() => ({ submit: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    Link: {
        props: ['href'],
        template: '<a :href="href?.url ?? href"><slot /></a>',
    },
    router: { visit: vi.fn() },
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            errors: {},
            clearErrors: vi.fn(),
            processing: false,
            submit,
        }),
    usePage: () => ({ props: { locale: 'en' } }),
}));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

const server = (overrides: Partial<ServerListItem> = {}): ServerListItem => ({
    uuid: 'server-1',
    hostname: 'web1.example.com',
    vm_name: null,
    status: 'active',
    can_terminate: true,
    vmid: 101,
    billing_system: 'WHMCS',
    external_id: '4711',
    external_client_id: null,
    node: 'pve1',
    location: 'Istanbul',
    package: 'VPS S',
    addresses: ['203.0.113.5', '2001:db8::5'],
    unprotected: false,
    card_drift: false,
    ...overrides,
});

const render = (
    servers: ServerListItem[],
    search = '',
    power?: Record<string, string | null>,
) =>
    mount(Index, {
        attachTo: document.body,
        props: {
            power,
            servers: {
                data: servers,
                current_page: 1,
                last_page: 1,
                total: servers.length,
                links: [],
            },
            showTerminated: false,
            status: null,
            search,
        },
        global: { mocks: { $t: (key: string) => key } },
    });

describe('servers/Index', () => {
    it('shares selection across layouts and clears it on a filter change', async () => {
        const wrapper = render([
            server(),
            server({ uuid: 'deleted', can_terminate: false }),
        ]);
        const checkboxes = wrapper.findAll(
            '[aria-label="Select server :name"]',
        );

        expect(checkboxes).toHaveLength(2);
        await checkboxes[0].trigger('click');
        expect(checkboxes[1].attributes('aria-checked')).toBe('true');
        expect(wrapper.text()).toContain('Delete selected servers (:count)');

        await wrapper.setProps({ search: 'web' });
        expect(checkboxes[0].attributes('aria-checked')).toBe('false');
        expect(wrapper.text()).not.toContain(
            'Delete selected servers (:count)',
        );
        wrapper.unmount();
    });

    it('keeps both layouts aligned across deferred updates, page changes and eligibility changes', async () => {
        const wrapper = render([server()]);
        const checks = () =>
            wrapper.findAll('[aria-label="Select server :name"]');
        const states = () => checks().map((c) => c.attributes('aria-checked'));
        await checks()[1].trigger('click');
        await wrapper.setProps({ power: { 'server-1': 'running' } });
        expect(states()).toEqual(['true', 'true']);
        const paginator = wrapper.props('servers');
        await wrapper.setProps({
            servers: { ...paginator, current_page: 2, last_page: 2 },
        });
        expect(states()).toEqual(['false', 'false']);
        await checks()[0].trigger('click');
        await wrapper.setProps({
            servers: {
                ...paginator,
                current_page: 2,
                last_page: 2,
                data: [server({ can_terminate: false })],
            },
        });
        expect(checks()).toHaveLength(0);
        expect(
            wrapper
                .find('[data-test="select-all-servers"]')
                .attributes('disabled'),
        ).toBeDefined();
        expect(wrapper.text()).not.toContain('Delete selected servers');
        wrapper.unmount();
    });

    it('keeps confirmation targets fixed and discards a stale choice', async () => {
        const wrapper = render([server()]);
        await wrapper
            .find('[aria-label="Select server :name"]')
            .trigger('click');
        await wrapper
            .findAll('button')
            .find((b) => b.text().includes('Delete selected servers'))!
            .trigger('click');
        const dialog = () =>
            document
                .querySelector('#bulk-termination-confirmation')
                ?.closest('form');
        const added = server({ uuid: 'new', hostname: 'later.example.com' });
        const paginator = wrapper.props('servers');
        await wrapper.setProps({
            servers: { ...paginator, data: [added, server()] },
        });
        expect(dialog()?.textContent).toContain('web1.example.com');
        expect(dialog()?.textContent).not.toContain('later.example.com');
        await wrapper.setProps({ servers: { ...paginator, data: [added] } });
        await nextTick();
        expect(wrapper.text()).not.toContain('Delete selected servers');
        expect(wrapper.getComponent({ name: 'FormDialog' }).props('open')).toBe(
            false,
        );
        wrapper.unmount();
    });

    it('shows the selected targets and requires the confirmation phrase', async () => {
        const wrapper = render([
            server(),
            server({ uuid: 'server-2', hostname: 'web2.example.com' }),
        ]);
        await wrapper
            .find('[aria-label="Select server :name"]')
            .trigger('click');
        await wrapper
            .findAll('button')
            .find((button) =>
                button.text().includes('Delete selected servers'),
            )!
            .trigger('click');
        await nextTick();

        const input = document.querySelector<HTMLInputElement>(
            '#bulk-termination-confirmation',
        )!;
        const form = input.closest('form')!;
        const button = form.querySelector<HTMLButtonElement>(
            'button[type="submit"]',
        )!;
        expect(form.textContent).toContain('web1.example.com');
        expect(form.textContent).not.toContain('web2.example.com');
        expect(button.disabled).toBe(true);

        input.value = 'DELETE 2';
        input.dispatchEvent(new Event('input'));
        await nextTick();
        expect(button.disabled).toBe(true);

        input.value = 'I CONFIRM';
        input.dispatchEvent(new Event('input'));
        await nextTick();
        expect(button.disabled).toBe(false);
        form.dispatchEvent(new Event('submit'));
        expect(submit).toHaveBeenCalledWith(
            { url: '/admin/servers/bulk-terminate', method: 'post' },
            expect.any(Object),
        );
        wrapper.unmount();
    });
    it('lists each server on phones as one row with what a ticket names', () => {
        const rows = render([server()]).find('[data-test="server-rows"]');
        const row = rows.find('a');

        expect(row.attributes('href')).toBe('/admin/servers/server-1');
        expect(row.text()).toContain('web1.example.com');
        expect(row.text()).toContain('Active');
        // The primary address only, and the billing service ID.
        expect(row.text()).toContain('203.0.113.5');
        expect(row.text()).not.toContain('2001:db8::5');
        // How many more it has, so the row does not look like the whole list.
        expect(row.text()).toContain('+:count more');
        expect(row.text()).toContain('4711');
        expect(row.text()).toContain('pve1');
        // The table's VMID column is not on screen while the rows are.
        expect(row.text()).toContain('VMID');
    });

    it('shows the power state Proxmox reports once it has loaded', () => {
        // Still loading: nothing, rather than a guess.
        expect(
            render([server()]).find('[data-test="server-power"]').exists(),
        ).toBe(false);

        const states = (power: string | null) =>
            render([server()], '', { 'server-1': power })
                .findAll('[data-test="server-power"]')
                .map((state) => state.text());

        // Once in the phone rows and once in the table.
        expect(states('running')).toEqual(['Powered on', 'Powered on']);
        expect(states('stopped')).toEqual(['Powered off', 'Powered off']);
        expect(states(null)).toEqual([
            'Power state unknown',
            'Power state unknown',
        ]);
    });

    it('asks nothing about deleted servers', () => {
        expect(
            render([server({ status: 'terminated' })], '', { 'server-1': null })
                .find('[data-test="server-power"]')
                .exists(),
        ).toBe(false);
    });

    it('says why the phone list is empty', () => {
        expect(
            render([], 'nothing').find('[data-test="server-rows"]').text(),
        ).toBe('No servers match the search.');
    });
});
