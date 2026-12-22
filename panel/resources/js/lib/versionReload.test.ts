import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { toast } from 'vue-sonner';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import { initializeVersionReload, useShownOnce } from '@/lib/versionReload';

type Handler = (event: {
    detail: { url: URL; versionChange: boolean };
}) => void;

vi.mock('@inertiajs/vue3', () => ({ router: { on: vi.fn() } }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('vue-sonner', () => ({ toast: { info: vi.fn() } }));

const reload = vi.fn();

function answer(versionChange = true, address = window.location.href) {
    const handler = vi.mocked(router.on).mock.calls[0][1] as unknown as Handler;
    handler({ detail: { url: new URL(address), versionChange } });
}

beforeEach(() => {
    vi.clearAllMocks();
    initializeVersionReload(reload);
});

it('loads a polling page again after an update of the panel', () => {
    answer();

    expect(reload).toHaveBeenCalledOnce();
    expect(toast.info).not.toHaveBeenCalled();
});

it('leaves visits to another page and other redirects to Inertia', () => {
    answer(true, 'http://localhost/admin/servers');
    answer(false);

    expect(reload).not.toHaveBeenCalled();
});

it('asks while edits would be lost', () => {
    const page = mount({
        setup: () => useUnsavedChanges(() => true),
        template: '<p />',
    });
    answer();
    page.unmount();

    expect(reload).not.toHaveBeenCalled();
    expect(toast.info).toHaveBeenCalledOnce();
});

it('asks while something is being typed', () => {
    const page = mount({ template: '<input />' }, { attachTo: document.body });
    page.get('input').element.focus();
    answer();
    page.unmount();

    expect(reload).not.toHaveBeenCalled();
    expect(toast.info).toHaveBeenCalledOnce();
});

it.each(['<div role="dialog" />', '<dialog open />'])(
    'asks while a dialog is open: %s',
    (template) => {
        const page = mount({ template }, { attachTo: document.body });
        answer();
        page.unmount();

        expect(reload).not.toHaveBeenCalled();
        expect(toast.info).toHaveBeenCalledOnce();
    },
);

it('asks while the page shows a secret it cannot show again', () => {
    let secret: string | null = 'whsec_example';
    const page = mount({
        setup: () => useShownOnce(() => secret !== null),
        template: '<p />',
    });
    answer();
    expect(reload).not.toHaveBeenCalled();
    expect(toast.info).toHaveBeenCalledOnce();

    secret = null;
    answer();
    page.unmount();
    expect(reload).toHaveBeenCalledOnce();
});
