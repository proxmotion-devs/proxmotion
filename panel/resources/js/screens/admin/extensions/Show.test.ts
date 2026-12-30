import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { useExtension, type Props } from './Show';

const { visit, shared } = vi.hoisted(() => ({
    visit: vi.fn(),
    shared: {} as Record<string, unknown>,
}));
vi.mock('@inertiajs/vue3', () => ({
    router: { visit },
    setLayoutProps: vi.fn(),
    usePage: () => ({ props: shared }),
}));
vi.mock('@/composables/useLiveReload', () => ({ useLiveReload: vi.fn() }));

const props = (confirmed = true) =>
    ({
        extension: { key: 'ups', name: 'UPS', enabled: true },
        devices: { data: [] },
        form: null,
        manage: true,
        confirmed,
    }) as unknown as Props;

beforeEach(() => visit.mockReset());

it('asks for the password before any change', () => {
    const page = useExtension(props(false));
    page.add();
    page.setEnabled(false);
    page.askUninstall();
    page.askRollback();
    page.askDelete();
    expect(page.adding.value).toBe(false);
    expect(page.uninstalling.value).toBe(false);
    expect(page.deleting.value).toBe(false);
    expect(page.goingBack.value).toBe(false);
    expect(visit).toHaveBeenCalledTimes(5);
    for (const [route] of visit.mock.calls)
        expect(route.url).toContain('unlock-extensions?extension=ups');
});

it('disables the extension and says why that was refused', () => {
    const { setEnabled, refusal } = useExtension(props());
    setEnabled(false);
    const [route, options] = visit.mock.calls[0];
    expect(route.url).toContain('/admin/extensions/ups/state');
    expect(options.data).toEqual({ enabled: false });
    options.onError({ package: 'Other extensions need it.' });
    expect(refusal.value).toBe('Other extensions need it.');
});

it('goes back to the version the administrator saw', () => {
    const shown = props();
    shown.extension.previous = {
        version: '1.0.0',
        problems: [],
        unencrypted: false,
    };
    const { askRollback, goBack, goingBack } = useExtension(shown);
    askRollback();
    expect(goingBack.value).toBe(true);
    expect(visit).not.toHaveBeenCalled();
    goBack();
    const [route, options] = visit.mock.calls[0];
    expect(route.url).toContain('/admin/extensions/ups/rollback');
    expect(options.data).toEqual({ version: '1.0.0' });
    expect(goingBack.value).toBe(false);
});

it('deletes the history only once its key was typed', () => {
    const { askDelete, deleteHistory, typed, deleting } = useExtension(props());
    askDelete();
    typed.value = 'UPS';
    deleteHistory();
    expect(visit).not.toHaveBeenCalled();
    typed.value = ' ups ';
    deleteHistory();
    expect(visit.mock.calls[0][1].data).toEqual({ confirm: 'ups' });
    visit.mock.calls[0][1].onFinish();
    expect(deleting.value).toBe(false);
});

it('links to the pages of a module and leaves out the devices it cannot have', () => {
    const module = props();
    module.extension.details = {
        connection: null,
    } as unknown as Props['extension']['details'];
    const pages = [{ title: 'Summary', href: '/admin/modules/ups' }];
    shared.modules = [
        { key: 'other', name: 'Other', pages: [] },
        { key: 'ups', name: 'UPS', pages },
    ];
    expect(useExtension(module).modulePages.value).toEqual(pages);
    expect(useExtension(module).hasDevices.value).toBe(false);
    delete shared.modules;
    expect(useExtension(module).modulePages.value).toEqual([]);
    expect(useExtension(props()).hasDevices.value).toBe(true);
});
