import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vite-plus/test';
import { reactive } from 'vue';
import OsIcon from '@/components/admin/OsIcon.vue';
import OsIconPicker from '@/components/admin/OsIconPicker.vue';
import { osIconFields, submitWithIcon } from '@/lib/osIcons';

const global = { mocks: { $t: (key: string) => key } };
const presets = [
    { value: 'debian', label: 'Debian', url: '/images/os/debian.svg' },
    { value: 'ubuntu', label: 'Ubuntu', url: '/images/os/ubuntu.svg' },
];
const icon = { url: 'https://cdn.example.com/a.svg', fallback: '/debian.svg' };

it('falls back to the built-in icon, then to a generic one', async () => {
    const wrapper = mount(OsIcon, { props: { icon }, global });
    const image = () => wrapper.find('[data-test="os-icon"]');

    expect(image().attributes()).toMatchObject({
        src: icon.url,
        referrerpolicy: 'no-referrer',
        alt: '',
    });
    await image().trigger('error');
    expect(image().attributes('src')).toBe('/debian.svg');
    await image().trigger('error');
    expect(image().exists()).toBe(false);
    expect(wrapper.find('[data-test="os-icon-generic"]').exists()).toBe(true);

    await wrapper.setProps({ icon: { url: '/b.svg', fallback: null } });
    expect(image().attributes('src')).toBe('/b.svg');
});

it('previews each choice and goes back to the default', async () => {
    const form = reactive({ ...osIconFields(), errors: {} });
    const wrapper = mount(OsIconPicker, {
        props: { form, presets, inherited: icon },
        global,
    });
    const shown = () =>
        wrapper.find('[data-test="os-icon"]').attributes('src') ?? null;

    expect(shown()).toBe(icon.url);

    await wrapper.find('[data-test="icon-source-preset"]').setValue(true);
    await wrapper.find('[data-test="icon-preset-ubuntu"]').trigger('click');
    expect(form).toMatchObject({ icon_source: 'preset', icon_value: 'ubuntu' });
    expect(shown()).toBe('/images/os/ubuntu.svg');

    await wrapper.find('[data-test="icon-source-url"]').setValue(true);
    expect(form.icon_value).toBeNull();
    await wrapper.find('[data-test="icon-url"]').setValue('http://a.example');
    expect(shown()).toBe('/debian.svg');
    await wrapper.find('[data-test="icon-url"]').setValue('https://a.example');
    expect(shown()).toBe('https://a.example');

    await wrapper.find('[data-test="icon-source-default"]').setValue(true);
    expect(form).toMatchObject({ icon_source: null, icon_value: null });
    expect(shown()).toBe(icon.url);
});

it('keeps the uploaded icon until another is picked', async () => {
    const create = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:x');
    const revoke = vi.spyOn(URL, 'revokeObjectURL').mockReturnValue();
    const current = {
        icon_source: 'upload' as const,
        icon_value: 'a.svg',
        icon: { url: '/os-icons/a.svg', fallback: null },
    };
    const form = reactive({ ...osIconFields(current), errors: {} });
    const wrapper = mount(OsIconPicker, {
        props: { form, presets, current },
        global,
    });
    const shown = () => wrapper.find('[data-test="os-icon"]').attributes('src');

    expect(shown()).toBe('/os-icons/a.svg');
    form.icon_file = new File(['x'], 'b.svg');
    await wrapper.vm.$nextTick();
    expect(create).toHaveBeenCalledOnce();
    expect(shown()).toBe('blob:x');
    wrapper.unmount();
    expect(revoke).toHaveBeenCalledWith('blob:x');
});

it('sends a file with POST and everything else as it is', () => {
    let sent: Record<string, unknown> = {};
    const form = {
        ...osIconFields(),
        name: 'Debian',
        transform(change: (data: object) => Record<string, unknown>) {
            sent = change({ name: this.name, icon_source: this.icon_source });
        },
        submit: vi.fn(),
    };
    const options = { preserveScroll: true, onSuccess: () => {} };
    const send = () =>
        submitWithIcon(
            form as unknown as Parameters<typeof submitWithIcon>[0],
            { url: '/x', method: 'put' },
            options,
        );

    send();
    expect(form.submit).toHaveBeenLastCalledWith('put', '/x', options);
    expect(sent).not.toHaveProperty('_method');

    Object.assign(form, {
        icon_source: 'upload',
        icon_file: new File(['x'], 'b.svg'),
    });
    send();
    expect(form.submit).toHaveBeenLastCalledWith('post', '/x', options);
    expect(sent).toMatchObject({ _method: 'put', icon_file: form.icon_file });
});
