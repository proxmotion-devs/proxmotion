import { mount } from '@vue/test-utils';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { defineComponent } from 'vue';
import { useLiveReload } from '@/composables/useLiveReload';

const reload = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    router: { reload: (options: unknown) => reload(options) },
}));

const Host = defineComponent({
    setup() {
        return useLiveReload(
            () => 15,
            () => ['live'],
        );
    },
    template: '<div />',
});

const setHidden = (hidden: boolean) =>
    Object.defineProperty(document, 'hidden', {
        configurable: true,
        get: () => hidden,
    });

describe('useLiveReload', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        reload.mockReset();
        setHidden(false);
    });

    afterEach(() => vi.useRealTimers());

    it('reloads the props every interval while visible', () => {
        mount(Host);

        vi.advanceTimersByTime(15_000);
        expect(reload).toHaveBeenCalledWith(
            expect.objectContaining({
                only: ['live'],
                async: true,
                showProgress: false,
            }),
        );
    });

    it('waits while the tab is hidden and reloads when it comes back', () => {
        mount(Host);
        setHidden(true);

        vi.advanceTimersByTime(60_000);
        expect(reload).not.toHaveBeenCalled();

        setHidden(false);
        document.dispatchEvent(new Event('visibilitychange'));
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('never starts a reload while one runs', () => {
        mount(Host);

        vi.advanceTimersByTime(45_000);
        expect(reload).toHaveBeenCalledTimes(1);

        (reload.mock.calls[0][0] as { onFinish: () => void }).onFinish();
        vi.advanceTimersByTime(15_000);
        expect(reload).toHaveBeenCalledTimes(2);
    });

    it('cancels an unfinished refresh when the owner leaves', () => {
        const wrapper = mount(Host);
        vi.advanceTimersByTime(15_000);
        const cancel = vi.fn();
        reload.mock.calls[0][0].onCancelToken({ cancel });
        wrapper.unmount();
        expect(cancel).toHaveBeenCalledOnce();
    });

    it('stops when the page is left', () => {
        const wrapper = mount(Host);
        wrapper.unmount();

        vi.advanceTimersByTime(60_000);
        expect(reload).not.toHaveBeenCalled();
    });
});
