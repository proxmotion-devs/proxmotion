import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { nextTick, reactive } from 'vue';
import CompassStorages from '../../../../../themes/compass/components/admin/ExtensionDeviceStorages.vue';
import DefaultStorages from '../../../../../themes/default/components/admin/ExtensionDeviceStorages.vue';
import type { DeviceStoragesProps } from './storages';

const { submit } = vi.hoisted(() => ({ submit: vi.fn() }));
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<object>()),
    usePage: () => ({
        props: { locale: 'en', timezone: 'UTC', auth: { permissions: [] } },
    }),
    useForm: (data: { storages: number[] }) => {
        let defaults = data;
        const form: Record<string, unknown> = reactive({
            ...data,
            errors: {},
            processing: false,
            isDirty: false,
            clearErrors: vi.fn(),
            defaults: (next: { storages: number[] }) => (defaults = next),
            reset: () => (form.storages = defaults.storages),
            submit: (route: { url: string; method: string }) =>
                submit(route.method, route.url, form.storages),
        });

        return form;
    },
}));
vi.mock('@/lib/unsavedChanges', () => ({ useUnsavedChanges: vi.fn() }));

const props: DeviceStoragesProps = {
    extension: 'qnap',
    device: 'u1',
    storages: [
        {
            id: 1,
            name: 'nas',
            type: 'nfs',
            server: 'nas.example.com',
            target: '/pve',
            cluster: 'dc1',
            chosen: false,
            state: 'unreachable',
            unreachable: ['pve1', 'pve2'],
            total_bytes: 100,
            used_bytes: 25,
            servers: 3,
            backups: 7,
            jobs: 1,
        },
    ],
    choices: [
        { id: 2, label: 'dc1 / nas-10g', chosen: true },
        { id: 3, label: 'dc1 / other', chosen: false },
    ],
};
const open = (component: typeof DefaultStorages, changes = {}) =>
    mount(component, {
        props: { ...props, ...changes },
        global: {
            mocks: {
                $t: (key: string, values: Record<string, unknown> = {}) =>
                    Object.entries(values).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, String(value)),
                        key,
                    ),
            },
            stubs: {
                FormDialog: {
                    emits: ['submit'],
                    template:
                        '<form @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
            },
        },
    });

beforeEach(() => submit.mockReset());

it.each([
    ['default', DefaultStorages],
    ['compass', CompassStorages],
])('shows and chooses the storages of a device in %s', async (_, component) => {
    const page = open(component as typeof DefaultStorages);
    expect(page.text()).toContain('Not reachable from: pve1, pve2');
    expect(page.text()).toContain('Backups: 7');

    await page.get('[data-test="choose-storages"]').trigger('click');
    await nextTick();
    const boxes = page.findAll('input[type="checkbox"], [role="checkbox"]');
    expect(boxes).toHaveLength(2);
    if (boxes[1].element.tagName === 'INPUT') await boxes[1].setValue(true);
    else await boxes[1].trigger('click');
    await page.get('form').trigger('submit');
    expect(submit).toHaveBeenCalledWith(
        'put',
        expect.stringContaining('/devices/u1/storages'),
        [2, 3],
    );
});

it('offers nothing to choose without the permission', () => {
    const page = open(DefaultStorages, { choices: null, storages: [] });
    expect(page.find('[data-test="choose-storages"]').exists()).toBe(false);
    expect(page.text()).toContain('No storage of Proxmox uses this device.');
});
