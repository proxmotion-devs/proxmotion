import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { useExtension, type Props } from './Show';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({
    router: { visit },
    setLayoutProps: vi.fn(),
    usePage: () => ({ props: {} }),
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
    page.askDelete();
    expect(page.adding.value).toBe(false);
    expect(page.uninstalling.value).toBe(false);
    expect(page.deleting.value).toBe(false);
    expect(visit).toHaveBeenCalledTimes(4);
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
