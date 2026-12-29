import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { reactive } from 'vue';
import { deviceStatus, useDeviceForm, type DeviceFormProps } from './devices';

const { post, submit } = vi.hoisted(() => ({
    post: vi.fn(),
    submit: vi.fn(),
}));
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        router: { post },
        usePage: () => ({ props: { locale: 'en' } }),
        useForm: (values: object) =>
            reactive({
                ...values,
                errors: {} as Record<string, string>,
                isDirty: false,
                processing: false,
                submit,
                defaults: vi.fn(),
                clearErrors: vi.fn(),
                setError(errors: Record<string, string>) {
                    Object.assign(this.errors, errors);
                },
            }),
    };
});
vi.mock('@/lib/unsavedChanges', () => ({ useUnsavedChanges: vi.fn() }));

const props = (more = {}) =>
    reactive({
        extension: 'ups',
        options: {
            scheme: 'https',
            port: 443,
            auth: 'basic',
            settings: [
                { key: 'bay', type: 'number', default: 0 },
                { key: 'fans', type: 'boolean', default: null },
                { key: 'site', type: 'text', default: null },
            ],
            nodes: [],
            locations: [],
        },
        certificate: null,
        ...more,
    }) as unknown as DeviceFormProps;

beforeEach(() => {
    post.mockReset();
    submit.mockReset();
});

it('starts with what the extension declares', () => {
    const { form } = useDeviceForm(props(), vi.fn());
    expect(form.port).toBe(443);
    expect(form.settings).toEqual({ bay: 0, fans: false, site: '' });
});

it('keeps the settings of a device, and its password out of the form', () => {
    const { form } = useDeviceForm(
        props({
            device: {
                uuid: 'u1',
                name: 'Rack',
                host: '192.0.2.10',
                port: 8443,
                username: 'reader',
                has_password: true,
                settings: { bay: 3, fans: true, site: null },
                is_enabled: false,
            },
        }),
        vi.fn(),
    );
    expect(form).toMatchObject({ port: 8443, password: '', is_enabled: false });
    expect(form.settings).toEqual({ bay: 3, fans: true, site: '' });
});

it('uses a certificate only for the address that showed it, once trusted', () => {
    const page = props();
    const { form, found, pinned, askCertificate, trust } = useDeviceForm(
        page,
        vi.fn(),
    );
    askCertificate();
    expect(post).not.toHaveBeenCalled();
    form.host = 'BMC.example.com ';
    askCertificate();
    expect(post.mock.calls[0][1]).toEqual({
        host: 'BMC.example.com ',
        port: 443,
    });
    (page as { certificate: unknown }).certificate = {
        host: 'bmc.example.com',
        port: 443,
        public_key: 'sha256//key',
    };
    expect(found.value).not.toBeNull();
    expect(form.public_key).toBe('');
    trust();
    expect(pinned.value).toBe(true);
    form.host = 'other.example.com';
    expect(found.value).toBeNull();
});

it('closes once the device was saved', () => {
    const done = vi.fn();
    const { submit: save } = useDeviceForm(props(), done);
    save();
    expect(submit.mock.calls[0][0].url).toContain('/extensions/ups/devices');
    expect(done).not.toHaveBeenCalled();
    submit.mock.calls[0][1].onSuccess();
    expect(done).toHaveBeenCalledOnce();
});

it('shows a device that is not read as paused', () => {
    expect(deviceStatus({ is_enabled: false, status: 'ok' }).label).toBe(
        'Paused',
    );
    expect(deviceStatus({ is_enabled: true, status: 'denied' }).tone).toBe(
        'danger',
    );
});
