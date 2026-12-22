import { afterEach, expect, it, vi } from 'vite-plus/test';
import { initializeFlashToast } from './flashToast';

const mocks = vi.hoisted(() => ({
    listen: vi.fn(),
    success: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({ router: { on: mocks.listen } }));
vi.mock('vue-sonner', () => ({ toast: { success: mocks.success } }));

afterEach(() => vi.unstubAllGlobals());

it('starts an announced download and shows toasts', () => {
    const assign = vi.fn();
    vi.stubGlobal('location', { assign });
    initializeFlashToast();
    const flash = (value: Record<string, unknown>) =>
        mocks.listen.mock.calls[0][1]({ detail: { flash: value } });

    flash({ toast: { type: 'success', message: 'Saved.' } });
    expect(mocks.success).toHaveBeenCalledWith('Saved.');
    expect(assign).not.toHaveBeenCalled();

    flash({ download: 'https://panel.example.com/file' });
    expect(assign).toHaveBeenCalledWith('https://panel.example.com/file');
});
