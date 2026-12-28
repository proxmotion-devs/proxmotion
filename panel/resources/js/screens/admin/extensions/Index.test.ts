import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { reactive } from 'vue';
import {
    useExtensions,
    type ExtensionInspection,
    type InstalledExtension,
    type Props,
} from './Index';

const { submit, visit, errors } = vi.hoisted(() => ({
    errors: {} as Record<string, string>,
    submit: vi.fn(),
    visit: vi.fn(),
}));
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        router: { visit },
        usePage: () => ({ props: { errors } }),
        useForm: (values: object) =>
            reactive({
                ...values,
                processing: false,
                submit,
                reset() {
                    Object.assign(this, values);
                },
                clearErrors: vi.fn(),
            }),
    };
});

const installed = (key: string, category: string) =>
    ({
        key,
        name: key.toUpperCase(),
        details: { category, publisher: 'Example', description: 'Reads it' },
    }) as InstalledExtension;
const inspection = (values: Partial<ExtensionInspection> = {}) =>
    ({
        digest: 'abc',
        details: {},
        objections: [],
        new_publisher: false,
        allowed: true,
        ...values,
    }) as ExtensionInspection;
const props = (values: Partial<Props> = {}) =>
    reactive({
        extensions: [],
        inspection: null,
        manage: true,
        confirmed: true,
        ...values,
    }) as Props;
const file = new File(['x'], 'a.proxext');
const pick = () => ({ target: { files: [file], value: 'a' } }) as never;

beforeEach(() => {
    submit.mockReset();
    visit.mockReset();
});

it('finds extensions by text and category', () => {
    const { rows, search, category } = useExtensions(
        props({
            extensions: [
                installed('ups', 'power'),
                installed('nas', 'storage'),
                { key: 'old', name: 'Old', details: null } as never,
            ],
        }),
    );
    expect(rows.value).toHaveLength(3);
    search.value = ' EXAMPLE ';
    expect(rows.value.map((row) => row.key)).toEqual(['ups', 'nas']);
    category.value = 'storage';
    expect(rows.value.map((row) => row.key)).toEqual(['nas']);
});

it('installs only the package the server looked at', () => {
    const page = props();
    const { choose, install, installable, form } = useExtensions(page);

    install();
    expect(submit).not.toHaveBeenCalled();

    choose(pick());
    page.inspection = inspection();
    expect(installable.value).toBe(false);
    submit.mock.calls[0][1].onSuccess();
    expect(installable.value).toBe(true);

    install();
    expect(submit).toHaveBeenCalledTimes(2);
    expect(form).toMatchObject({ digest: 'abc', trusted: true });
});

it.each([
    { allowed: false },
    { objections: [{ key: 'It is too new.', params: {} }] },
])('does not install what may not be installed', (values) => {
    const { choose, install, installable } = useExtensions(
        props({ inspection: inspection(values) }),
    );
    choose(pick());
    submit.mock.calls[0][1].onSuccess();
    expect(installable.value).toBe(false);
    install();
    expect(submit).toHaveBeenCalledTimes(1);
});

it('says why an action was refused', () => {
    expect(useExtensions(props()).refusal.value).toBeNull();
    errors.package = 'Other extensions need it.';
    expect(useExtensions(props()).refusal.value).toBe(errors.package);
    delete errors.package;
});

it('uninstalls the extension that was asked about', () => {
    const { removing, uninstall } = useExtensions(props());
    uninstall();
    expect(visit).not.toHaveBeenCalled();
    removing.value = installed('ups', 'power');
    uninstall();
    expect(visit).toHaveBeenCalledOnce();
    expect(removing.value).toBeUndefined();
});
