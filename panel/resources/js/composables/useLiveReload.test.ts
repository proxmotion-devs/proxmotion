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
type Visit = { prefetch: boolean; headers?: Record<string, string> };
type VisitListener = (event: { detail: { visit: Visit } }) => void;
const listeners: Record<string, VisitListener[]> = { start: [], finish: [] };
const off = vi.fn();
let remover: typeof off | undefined = off;

vi.mock('@inertiajs/vue3', () => ({
    router: {
        reload: (options: unknown) => reload(options),
        on: (type: string, listener: VisitListener) => {
            listeners[type]?.push(listener);

            return remover;
        },
    },
}));

const fire = (type: 'start' | 'finish', visit: Visit) =>
    listeners[type].forEach((listener) => listener({ detail: { visit } }));
const startVisit = (visit: Visit) => fire('start', visit);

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
        off.mockReset();
        remover = off;
        listeners.start = [];
        listeners.finish = [];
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
                headers: { 'X-Live-Refresh': '1' },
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

    it('cancels an unfinished refresh when the user starts another visit', () => {
        mount(Host);
        vi.advanceTimersByTime(15_000);
        const cancel = vi.fn();
        reload.mock.calls[0][0].onCancelToken({ cancel });

        // Its own start and prefetches leave it running.
        startVisit({ prefetch: false, headers: { 'X-Live-Refresh': '1' } });
        startVisit({ prefetch: true });
        expect(cancel).not.toHaveBeenCalled();

        // E.g. "Show more", an async reload too: the refresh asked for with the old query is dropped.
        startVisit({
            prefetch: false,
            headers: { 'Cache-Control': 'no-cache' },
        });
        expect(cancel).toHaveBeenCalledOnce();
    });

    it('starts no refresh while a visit of the user runs', () => {
        mount(Host);
        const visit = { prefetch: false };
        startVisit(visit);

        vi.advanceTimersByTime(45_000);
        expect(reload).not.toHaveBeenCalled();

        fire('finish', visit);
        vi.advanceTimersByTime(15_000);
        expect(reload).toHaveBeenCalledOnce();
    });

    it('stops listening for visits when the page is left', () => {
        const wrapper = mount(Host);
        wrapper.unmount();

        expect(off).toHaveBeenCalledTimes(2);
    });

    it('leaves a page whose router returns no listener remover', () => {
        remover = undefined;
        const wrapper = mount(Host);

        expect(() => wrapper.unmount()).not.toThrow();
    });

    it('stops when the page is left', () => {
        const wrapper = mount(Host);
        wrapper.unmount();

        vi.advanceTimersByTime(60_000);
        expect(reload).not.toHaveBeenCalled();
    });
});
