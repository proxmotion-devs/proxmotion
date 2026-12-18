import { router } from '@inertiajs/vue3';
import { mount, flushPromises, enableAutoUnmount } from '@vue/test-utils';
import { it, expect, vi, afterEach } from 'vite-plus/test';
import { nextTick } from 'vue';
import {
    useLocationEditor,
    type Location,
    type LocationEditor,
} from '@proxmotion/theme-sdk';
import Index from '@/pages/admin/locations/Index.vue';
import { hasUnsavedChanges } from '@/lib/unsavedChanges';

vi.mock('laravel-vue-i18n', async (original) => ({
    ...(await original<typeof import('laravel-vue-i18n')>()),
    trans: (key: string) => key,
}));
vi.mock(import('@inertiajs/vue3'), async (original) => ({
    ...(await original()),
    Head: { template: '<div />' } as never,
}));
enableAutoUnmount(afterEach);
afterEach(() => vi.restoreAllMocks());
const item: Location = {
    uuid: 'loc-1',
    name: 'West',
    code: 'west',
    country_code: null,
    description: null,
    hostname_template: null,
    protected_networks: ['192.0.2.0/24', '198.51.100.0/24'],
    clusters_count: 0,
    ip_pools_count: 0,
};
const success = {
    flash: { toast: { type: 'success', message: 'Saved' } },
} as never;
function visits() {
    return vi.spyOn(router, 'visit').mockImplementation((_, options) => {
        options?.onStart?.(null as never);
    });
}
function setup() {
    const visit = visits();
    let editor!: LocationEditor;
    mount({
        setup() {
            editor = useLocationEditor();
            return () => null;
        },
    });
    return { editor, visit, form: editor.form };
}
it('sends only whitelisted create values, handles a cancelled start and suppresses duplicate writes', async () => {
    const { editor, form, visit } = setup();
    editor.openForm(null);
    form.values.name = 'West';
    Object.assign(form.values, { uuid: 'ignored' });
    await nextTick();
    expect(hasUnsavedChanges()).toBe(true);
    visit.mockImplementationOnce(() => {});
    form.submit();
    expect(form.processing.value).toBe(false);
    form.submit();
    form.submit();
    expect(visit).toHaveBeenCalledTimes(2);
    const [route, options] = visit.mock.calls[1];
    expect(route).toEqual({ url: '/admin/locations', method: 'post' });
    expect(options?.data).toEqual({
        name: 'West',
        code: '',
        description: '',
        country_code: '',
        hostname_template: '',
        protected_networks: '',
    });
    options?.onSuccess?.(success);
    expect(editor.dialogOpen.value).toBe(false);
    expect(hasUnsavedChanges()).toBe(false);
});
it('preserves dirty input, handles dotted validation and isolates later sessions', async () => {
    const { editor, form, visit } = setup();
    editor.openForm(item);
    expect(form.values.protected_networks).toBe(
        item.protected_networks.join('\n'),
    );
    form.values.name = 'draft';
    await nextTick();
    editor.openForm({ ...item, name: 'refresh' });
    expect(form.values.name).toBe('draft');
    form.submit();
    const [route, options] = visit.mock.calls[0];
    expect(route).toEqual({ url: '/admin/locations/loc-1', method: 'put' });
    options?.onError?.({ 'protected_networks.1': 'Invalid', other: 'Summary' });
    options?.onFinish?.(null as never);
    expect(form.errors.value['protected_networks.1']).toBe('Invalid');
    expect(form.error.value).toBe('Summary');
    expect(form.values.name).toBe('draft');
    form.reset();
    await nextTick();
    expect(form.values.name).toBe('West');
    expect(form.errors.value).toEqual({});
    expect(form.isDirty.value).toBe(false);
    form.values.name = 'another';
    await nextTick();
    editor.dialogOpen.value = false;
    expect(editor.discardOpen.value).toBe(true);
    editor.discardOpen.value = false;
    expect(form.values.name).toBe('another');
    editor.openForm({ ...item, uuid: 'loc-2', name: 'East' });
    expect(editor.discardOpen.value).toBe(true);
    editor.discard();
    options?.onSuccess?.(success);
    options?.onError?.({ name: 'Late' });
    expect(form.values.name).toBe('East');
    expect(form.errors.value).toEqual({});
    expect(editor.dialogOpen.value).toBe(true);
});
it('keeps original defaults on a rejected redirect and permits a manual retry', async () => {
    const { editor, visit, form } = setup();
    editor.openForm(item);
    form.values.code = 'new';
    form.submit();
    const options = visit.mock.calls[0][1]!;
    options.onFlash?.({ toast: { type: 'error', message: 'Rejected' } });
    options.onSuccess?.({ flash: {} } as never);
    options.onFinish?.(null as never);
    await nextTick();
    expect(form.error.value).toBe('Rejected');
    expect(form.isDirty.value).toBe(true);
    expect(form.values.code).toBe('new');
    form.reset();
    expect(form.values.code).toBe('west');
    form.submit();
    expect(visit).toHaveBeenCalledTimes(2);
});
it('keeps uncertain outcomes scoped to the original record after discarding a draft', async () => {
    const { editor, visit, form } = setup();
    editor.openForm(item);
    form.values.name = 'modified';
    await nextTick();
    form.submit();
    const request = visit.mock.calls[0][1]!;
    request.onSuccess?.({ flash: {} } as never);
    request.onFinish?.(null as never);
    expect(editor.needsRefresh.value).toBe(true);
    editor.openForm({ ...item, uuid: 'other' });
    editor.discard();
    await nextTick();
    expect(editor.needsRefresh.value).toBe(false);
    editor.openForm(item);
    expect(editor.needsRefresh.value).toBe(true);
    form.submit();
    expect(visit).toHaveBeenCalledTimes(1);
});
it('requires a successful read after an uncertain write and never retries automatically', () => {
    const { editor, visit, form } = setup();
    const reload = vi.spyOn(router, 'reload').mockImplementation(() => {});
    editor.openForm(item);
    form.values.name = 'draft';
    form.submit();
    const options = visit.mock.calls[0][1]!;
    options.onNetworkError?.(new Error('private'));
    options.onFinish?.(null as never);
    expect(form.error.value).toContain('Refresh locations');
    form.submit();
    editor.refresh();
    expect(reload.mock.calls[0][0]?.only).toEqual(['locations']);
    reload.mock.calls[0][0]?.onSuccess?.({
        props: { locations: [item] },
        flash: {},
    } as never);
    expect(form.values.name).toBe('draft');
    expect(visit).toHaveBeenCalledTimes(1);
    form.submit();
    expect(visit).toHaveBeenCalledTimes(2);
});
it('associates errors with the textarea and focuses the first invalid field or summary', async () => {
    const visit = visits();
    const view = mount(Index, {
        attachTo: document.body,
        props: { locations: [] },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { SearchFocus: true },
        },
    });
    await view
        .findAll('button')
        .find((b) => b.text().includes('Add location'))!
        .trigger('click');
    await flushPromises();
    const control = document.querySelector<HTMLTextAreaElement>(
        '#protected_networks',
    )!;
    const form = control.closest('form')!;
    form.dispatchEvent(new Event('submit'));
    const options = visit.mock.calls[0][1]!;
    options.onError?.({ 'protected_networks.0': 'Bad CIDR' });
    options.onFinish?.(null as never);
    await flushPromises();
    expect(document.activeElement).toBe(control);
    expect(control.getAttribute('aria-invalid')).toBe('true');
    expect(
        control
            .getAttribute('aria-describedby')
            ?.split(' ')
            .map((id) => document.getElementById(id)?.textContent),
    ).toContain('Bad CIDR');
    form.dispatchEvent(new Event('submit'));
    visit.mock.calls[1][1]?.onError?.({ general: '<b>Rejected</b>' });
    visit.mock.calls[1][1]?.onFinish?.(null as never);
    await flushPromises();
    expect(document.activeElement?.getAttribute('role')).toBe('alert');
    expect(document.activeElement?.textContent).toBe('<b>Rejected</b>');
});
