import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import AddressesDialog from '@/components/servers/AddressesDialog.vue';
import type { AddressPoolOption, ServerAddress } from '@/types/admin';

const { submit } = vi.hoisted(() => ({ submit: vi.fn() }));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (data: Record<string, unknown>) =>
            reactive({
                ...data,
                errors: {},
                processing: false,
                clearErrors: () => undefined,
                submit,
            }),
    };
});

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

const address = (
    value: string,
    overrides: Partial<ServerAddress> = {},
): ServerAddress => ({
    address: value,
    version: 4,
    primary: false,
    pool: { uuid: 'main', name: 'Main' },
    ptr: null,
    ptr_pending: false,
    ...overrides,
});

const pools: AddressPoolOption[] = [
    {
        value: 'main',
        label: 'Main (203.0.113.0/29)',
        version: 4,
        free: 2,
        addresses: ['203.0.113.5', '203.0.113.6'],
    },
];

const mountDialog = (props: Record<string, unknown> = {}) =>
    mount(AddressesDialog, {
        props: {
            server: 'x',
            addresses: [
                address('203.0.113.2', { primary: true }),
                address('203.0.113.3'),
            ],
            pools,
            ...props,
        },
        global: {
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    replace?.address ? `${key} ${replace.address}` : key,
            },
            stubs: {
                FormDialog: {
                    // Declared, so the parent's @submit is not also bound to the <form>.
                    emits: ['submit'],
                    template:
                        '<form @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
            },
        },
    });

const open = async (wrapper: ReturnType<typeof mountDialog>) => {
    await wrapper.find('button').trigger('click');
    await flushPromises();
};

describe('AddressesDialog', () => {
    beforeEach(() => submit.mockReset());

    it('names the pool and the network card of each current address', () => {
        const wrapper = mountDialog({
            addresses: [
                address('203.0.113.2', { primary: true, card: 0 }),
                address('203.0.113.3', { card: false }),
            ],
        });
        const rows = wrapper.findAll('[data-test=current-addresses] li');

        expect(rows[0].text()).toContain('Main');
        expect(rows[0].get('[data-test="card-203.0.113.2"]').text()).toBe(
            'net0',
        );
        expect(rows[0].text()).not.toContain('\u00b7');
        expect(rows[1].text()).toContain('Main');
        expect(rows[1].text()).not.toContain('net');
    });

    it('gives a server without addresses its first one', async () => {
        const wrapper = mountDialog({ addresses: [], guest: 'stopped' });
        await open(wrapper);

        expect(wrapper.find('[data-test="add-row-0"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="address-preview"]').text()).toContain(
            'Next free IPv:version address',
        );
        expect(wrapper.find('[data-test="guest-note"]').exists()).toBe(true);

        await wrapper.find('form').trigger('submit');
        const form = submit.mock.contexts.at(-1) as Record<string, unknown>;
        expect(form.add).toEqual([
            { ip_version: 4, pool: null, address: null, primary: true },
        ]);
    });

    it('starts with the address seen inside the server', async () => {
        const wrapper = mountDialog();
        (
            wrapper.vm as unknown as { openDialog: (address: string) => void }
        ).openDialog('203.0.113.6');
        await flushPromises();
        await wrapper.find('form').trigger('submit');

        const form = submit.mock.contexts.at(-1) as Record<string, unknown>;
        expect(form.add).toEqual([
            {
                ip_version: 4,
                pool: null,
                address: '203.0.113.6',
                primary: false,
            },
        ]);
    });

    it('says why no address can be added', async () => {
        const full = [{ ...pools[0], free: 0, addresses: [] }];

        expect(
            mountDialog({ addresses: [], pools: full })
                .find('button')
                .attributes('disabled'),
        ).toBeDefined();

        const wrapper = mountDialog({
            pools: full,
            refused: [{ label: 'Old', reason: 'The pool is not active.' }],
        });
        await open(wrapper);
        expect(wrapper.find('[data-test="exhausted-pools"]').exists()).toBe(
            true,
        );
        expect(wrapper.find('[data-test="refused-pools"]').text()).toContain(
            'The pool is not active.',
        );
    });

    it('asks for a new primary before the primary is removed', async () => {
        const wrapper = mountDialog();
        await open(wrapper);

        await wrapper.find('[data-test="remove-203.0.113.2"]').setValue(true);
        expect(wrapper.text()).toContain(
            'Choose a new primary address before removing :address. 203.0.113.2',
        );
        expect(wrapper.find('[data-test="release-warning"]').exists()).toBe(
            true,
        );

        await wrapper.find('#primary_ipv4').setValue('203.0.113.3');
        expect(wrapper.text()).not.toContain('Choose a new primary address');

        await wrapper.find('form').trigger('submit');

        expect(submit).toHaveBeenCalledOnce();
        const form = submit.mock.contexts.at(-1) as Record<string, unknown>;
        expect(form.remove).toEqual(['203.0.113.2']);
        expect(form.primary_ipv4).toBe('203.0.113.3');
        expect(form.primary_ipv6).toBeNull();
        expect(form.add).toEqual([]);
    });

    it('adds the next free or a specific address, which may become the primary', async () => {
        const wrapper = mountDialog();
        await open(wrapper);

        await wrapper.find('[data-test="add-row"]').trigger('click');
        await wrapper.find('[data-test="add-row"]').trigger('click');
        const second = wrapper.find('[data-test="add-row-1"]');
        await second.findAll('select')[0].setValue('main');
        await second.findAll('select')[1].setValue('specific');
        await second.find('input').setValue(' 203.0.113.6 ');

        expect(
            wrapper
                .findAll('#primary_ipv4 option')
                .map((option) => option.text()),
        ).toEqual([
            'Choose…',
            '203.0.113.2',
            '203.0.113.3',
            'Next free address (added)',
            ':address (added)',
        ]);
        expect(
            second
                .findAll('datalist option')
                .map((option) => option.attributes('value')),
        ).toEqual(['203.0.113.5', '203.0.113.6']);

        await wrapper.find('form').trigger('submit');

        const form = submit.mock.contexts.at(-1) as Record<string, unknown>;
        expect(form.add).toEqual([
            { ip_version: 4, pool: null, address: null, primary: false },
            {
                ip_version: 4,
                pool: 'main',
                address: '203.0.113.6',
                primary: false,
            },
        ]);
        expect(form.primary_ipv4).toBeNull();
    });

    it('replaces the primary with an added next free address', async () => {
        const wrapper = mountDialog();
        await open(wrapper);

        await wrapper.find('[data-test="add-row"]').trigger('click');
        await wrapper.find('[data-test="remove-203.0.113.2"]').setValue(true);
        const added = wrapper
            .findAll('#primary_ipv4 option')
            .find((option) => option.text() === 'Next free address (added)');
        await wrapper
            .find('#primary_ipv4')
            .setValue(added?.attributes('value'));
        expect(wrapper.text()).not.toContain('Choose a new primary address');

        await wrapper.find('form').trigger('submit');

        const form = submit.mock.contexts.at(-1) as Record<string, unknown>;
        expect(form.add).toEqual([
            { ip_version: 4, pool: null, address: null, primary: true },
        ]);
        expect(form.remove).toEqual(['203.0.113.2']);
        expect(form.primary_ipv4).toBeNull();
    });

    it('forgets a removed row that was the primary', async () => {
        const wrapper = mountDialog();
        await open(wrapper);

        await wrapper.find('[data-test="add-row"]').trigger('click');
        const added = wrapper
            .findAll('#primary_ipv4 option')
            .find((option) => option.text() === 'Next free address (added)');
        await wrapper
            .find('#primary_ipv4')
            .setValue(added?.attributes('value'));
        await wrapper
            .find('[data-test="add-row-0"]')
            .find('button')
            .trigger('click');

        expect(
            (wrapper.find('#primary_ipv4').element as HTMLSelectElement).value,
        ).toBe('203.0.113.2');
    });

    it('sends nothing when nothing changed', async () => {
        const wrapper = mountDialog();
        await open(wrapper);

        await wrapper.find('form').trigger('submit');

        expect(submit).not.toHaveBeenCalled();
    });
});
