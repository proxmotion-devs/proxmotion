import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { reactive } from 'vue';
import {
    useExtensions,
    type ExtensionInspection,
    type InstalledExtension,
    type Props,
} from './Index';

const { submit, visit, errors, sent } = vi.hoisted(() => ({
    sent: [] as ((data: object) => object)[],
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
                transform(change: (data: object) => object) {
                    sent.push(change);
                    return this;
                },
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
        trust: 'trusted',
        expands: false,
        allowed: true,
        ...values,
    }) as ExtensionInspection;
const props = (values: Partial<Props> = {}) =>
    reactive({
        extensions: [],
        catalog: { enabled: true, extensions: [] },
        publishers: [],
        inspection: null,
        manage: true,
        confirmed: true,
        ...values,
    }) as Props;
const file = new File(['x'], 'a.proxext');
const pick = () => ({ target: { files: [file], value: 'a' } }) as never;

beforeEach(() => {
    submit.mockReset();
    sent.length = 0;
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
    // Its publisher is trusted already: nothing about that was agreed to here.
    expect(form).toMatchObject({ digest: 'abc', trusted: false });
});

it('trusts a publisher only when the page asked for that', () => {
    const { choose, install, form } = useExtensions(
        props({ inspection: inspection({ trust: 'unknown' }) }),
    );
    choose(pick());
    submit.mock.calls[0][1].onSuccess();
    install();
    expect(form.trusted).toBe(true);
    // A file chosen afterwards starts without that agreement.
    choose(pick());
    expect(form.trusted).toBe(false);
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

it('asks again before an update may do more', () => {
    const { choose, installable, form } = useExtensions(
        props({ inspection: inspection({ expands: true }) }),
    );
    choose(pick());
    submit.mock.calls[0][1].onSuccess();
    expect(installable.value).toBe(false);
    form.expansion = true;
    expect(installable.value).toBe(true);
});

it('lets the server download what the catalog offers', () => {
    const { offer, install, form } = useExtensions(
        props({ inspection: inspection() }),
    );
    offer('ups', '1.2.0');
    expect(sent[0](form)).toEqual({ listed: 'ups@1.2.0' });
    submit.mock.calls[0][1].onSuccess();
    install();
    expect(sent[1]({ ...form })).toMatchObject({
        listed: 'ups@1.2.0',
        digest: 'abc',
    });
    expect(sent[1]({ ...form })).not.toHaveProperty('package');
});

it('asks for the password before trust is changed', () => {
    const publisher = { id: 3 } as never;
    const locked = useExtensions(props({ confirmed: false }));
    locked.askWithdraw(publisher);
    expect(locked.withdrawing.value).toBeUndefined();
    expect(visit).toHaveBeenCalledOnce();
    const open = useExtensions(props());
    open.askWithdraw(publisher);
    expect(open.withdrawing.value).toEqual(publisher);
    open.setTrust(publisher, false);
    expect(visit.mock.calls[1][1]).toMatchObject({ data: { trusted: false } });
});

it('sends only the selected nodes and can revoke them all', () => {
    const form = document.createElement('form');
    const box = document.createElement('input');
    box.type = 'checkbox';
    box.name = 'nodes';
    box.value = '17';
    const feed = document.createElement('input');
    feed.type = 'checkbox';
    feed.name = 'feeds';
    feed.value = 'https://example.org/status.json';
    const schedule = document.createElement('input');
    schedule.type = 'checkbox';
    schedule.name = 'schedule';
    form.append(box, feed, schedule);
    form.addEventListener('submit', (event) => {
        useExtensions(props()).saveScope('sample', event);
    });
    box.checked = feed.checked = schedule.checked = true;
    form.dispatchEvent(new Event('submit'));
    expect(visit.mock.calls[0][1]).toMatchObject({ data: { nodes: [17] } });
    expect(visit.mock.calls[0][1]).toMatchObject({
        data: { feeds: [feed.value], schedule: true },
    });
    box.checked = feed.checked = schedule.checked = false;
    form.dispatchEvent(new Event('submit'));
    expect(visit.mock.calls[1][1]).toMatchObject({
        data: { nodes: [], feeds: [], schedule: false },
    });
});

it('says why an action was refused', () => {
    expect(useExtensions(props()).refusal.value).toBeNull();
    errors.package = 'Other extensions need it.';
    expect(useExtensions(props()).refusal.value).toBe(errors.package);
    delete errors.package;
});
