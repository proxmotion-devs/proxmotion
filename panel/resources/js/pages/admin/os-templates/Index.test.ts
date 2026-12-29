import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import { reactive } from 'vue';
import type { OperatingSystem } from '@/lib/osTemplates';
import Index from '@/pages/admin/os-templates/Index.vue';
import type { OsTemplate } from '@/types/admin';

const { submit } = vi.hoisted(() => ({ submit: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    Link: {
        props: ['href'],
        template: '<a :href="href?.url ?? href"><slot /></a>',
    },
    useForm: (initial: Record<string, unknown>) => {
        let defaults = { ...initial };
        const form = reactive({
            ...initial,
            errors: {},
            processing: false,
            clearErrors: () => {},
            defaults: (data: Record<string, unknown>) => {
                defaults = { ...defaults, ...data };
            },
            reset: () => Object.assign(form, defaults),
            transform: () => {},
            submit: () =>
                submit(
                    Object.fromEntries(
                        Object.keys(initial).map((key) => [key, form[key]]),
                    ),
                ),
        } as Record<string, unknown>);
        return form;
    },
}));

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

const systems: OperatingSystem[] = [
    {
        id: 1,
        name: 'Debian',
        platform: 'linux',
        kernel_family: 'linux',
        supports_lxc: true,
        icon: { url: null, fallback: null },
        icon_source: null,
        icon_value: null,
        apps: 0,
        versions: [{ id: 11, version: '13', templates: 0, apps: 0 }],
    },
    {
        id: 2,
        name: 'FreeBSD',
        platform: 'linux',
        kernel_family: 'freebsd',
        supports_lxc: false,
        icon: { url: null, fallback: null },
        icon_source: null,
        icon_value: null,
        apps: 0,
        versions: [{ id: 21, version: '14', templates: 1, apps: 0 }],
    },
    {
        id: 3,
        name: 'Windows Server',
        platform: 'windows',
        kernel_family: 'windows',
        supports_lxc: false,
        icon: { url: null, fallback: null },
        icon_source: null,
        icon_value: null,
        apps: 0,
        versions: [{ id: 31, version: '2022', templates: 0, apps: 0 }],
    },
];
const freeBsd: OsTemplate = {
    uuid: 'freebsd',
    name: 'FreeBSD 14',
    operating_system_version_id: 21,
    distribution: 'freebsd',
    version: '14',
    platform: 'linux',
    is_active: true,
    clone_mode: 'full',
    sort_order: 0,
    proxmox_template_ids: [],
    icon: { url: null, fallback: null },
    icon_source: null,
    icon_value: null,
};

function render(section: 'vm' | 'lxc' | 'systems' = 'vm') {
    return mount(Index, {
        props: {
            section,
            systems,
            templates: [freeBsd],
            proxmoxTemplates: [],
            found: [
                {
                    name: 'win2022',
                    proxmox_template_ids: [],
                    places: [],
                    guess: {
                        name: 'Windows Server 2022',
                        platform: 'windows',
                        operating_system_version_id: 31,
                    },
                },
            ],
            containerTemplates: [
                {
                    uuid: 'legacy',
                    name: 'Legacy',
                    operating_system_version_id: 21,
                    is_active: true,
                    archive_ids: [],
                },
            ],
            containerArchives: [],
            iconPresets: [],
        },
        global: {
            mocks: {
                $t: (key: string, params?: { name: string }) =>
                    key.replace(':name', params?.name ?? ''),
            },
            stubs: {
                GuideBox: true,
                OsSystems: true,
                ConfirmDelete: true,
                FormDialog: {
                    props: ['open', 'submitDisabled'],
                    emits: ['submit'],
                    template:
                        '<form v-if="open" @submit.prevent="$emit(\'submit\')"><slot /><button type="submit" :disabled="submitDisabled">Save</button></form>',
                },
            },
        },
    });
}

describe('OS templates catalog', () => {
    it('clears the VM version on platform change and keeps an edited name', async () => {
        submit.mockClear();
        const page = render();
        await page
            .findAll('button')
            .find((button) => button.text() === 'Add VM template')!
            .trigger('click');
        const platform = page.get<HTMLSelectElement>('#vm-platform');
        const version = page.get<HTMLSelectElement>('#os');
        expect(platform.element.selectedOptions[0]?.disabled).toBe(true);
        expect(version.element.disabled).toBe(true);

        await platform.setValue('linux');
        expect(version.text()).toContain('FreeBSD 14');
        expect(version.text()).not.toContain('Windows Server');
        await version.setValue('11');
        await page.get('#name').setValue('My VM template');
        await platform.setValue('windows');
        expect(version.element.selectedOptions[0]?.disabled).toBe(true);
        expect(version.text()).toContain('Windows Server 2022');
        expect(version.text()).not.toContain('Debian 13');
        await page.get('form').trigger('submit');
        expect(submit).not.toHaveBeenCalled();

        await version.setValue('31');
        await page.get('form').trigger('submit');
        expect(submit).toHaveBeenCalledWith(
            expect.objectContaining({
                name: 'My VM template',
                operating_system_version_id: 31,
            }),
        );
        expect(submit.mock.calls[0][0]).not.toHaveProperty('platform');
        page.unmount();
    });

    it('preselects the discovered Windows version and the saved FreeBSD version', async () => {
        const page = render();
        await page.get('[data-test="found-templates"] button').trigger('click');
        expect(page.get<HTMLSelectElement>('#vm-platform').element.value).toBe(
            'windows',
        );
        expect(page.get<HTMLSelectElement>('#os').element.value).toBe('31');

        await page.get('[aria-label="Edit FreeBSD 14"]').trigger('click');
        expect(page.get<HTMLSelectElement>('#vm-platform').element.value).toBe(
            'linux',
        );
        expect(page.get<HTMLSelectElement>('#os').element.value).toBe('21');
        page.unmount();
    });

    it('keeps the systems manager on its own tab and filters unsupported LXC versions', async () => {
        const page = render('lxc');
        expect(page.find('os-systems-stub').exists()).toBe(false);
        expect(page.text()).toContain('Unsupported for LXC');
        await page.get('[aria-label="Edit"]').trigger('click');
        const version = page.get<HTMLSelectElement>('#lxc-catalog-version');
        expect(version.text()).toContain('Debian 13');
        expect(version.text()).not.toContain('FreeBSD');
        expect(version.text()).not.toContain('Windows');
        expect(version.element.selectedOptions[0]?.disabled).toBe(true);

        await page.setProps({ section: 'systems' });
        expect(page.get('nav [aria-current="page"]').text()).toBe(
            'Operating systems',
        );
        expect(page.find('os-systems-stub').exists()).toBe(true);
        page.unmount();
    });
});
