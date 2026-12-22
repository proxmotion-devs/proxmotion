import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { type Props, useShow } from '@/screens/errors/Show';

const inertiaReload = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', () => ({
    router: { reload: inertiaReload },
    setLayoutProps: vi.fn(),
    usePage: () => ({ props: {} }),
}));

const reload = vi.fn();
const request = vi.fn();

function open(status: Props['status'], stopped = false) {
    let screen!: ReturnType<typeof useShow>;
    const page = mount(
        {
            props: ['status', 'stopped'],
            setup(props: Props) {
                screen = useShow(props);

                return () => null;
            },
        },
        { props: { status, stopped } },
    );

    return { page, screen };
}

beforeEach(() => {
    vi.useFakeTimers();
    vi.clearAllMocks();
    vi.stubGlobal('fetch', request);
    vi.spyOn(window.location, 'reload').mockImplementation(reload);
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

it('loads the page again once maintenance is over', async () => {
    request
        .mockResolvedValueOnce({ status: 503 })
        .mockRejectedValueOnce(new TypeError('unreachable'))
        // A redirect that is not followed has the status 0.
        .mockResolvedValue({ status: 0 });
    const { page } = open(503);

    await vi.advanceTimersByTimeAsync(10_000);
    expect(reload).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(20_000);
    expect(reload).toHaveBeenCalledOnce();
    expect(request).toHaveBeenCalledTimes(3);
    page.unmount();
});

it('stops asking when the page is left', async () => {
    request.mockResolvedValue({ status: 503 });
    const { page } = open(503);
    page.unmount();
    await vi.advanceTimersByTimeAsync(20_000);

    expect(request).not.toHaveBeenCalled();
});

it('retries a server error in place and never by itself', async () => {
    const { page, screen } = open(500);
    await vi.advanceTimersByTimeAsync(20_000);
    expect(request).not.toHaveBeenCalled();

    screen.retry();
    expect(inertiaReload).toHaveBeenCalledOnce();
    expect(reload).not.toHaveBeenCalled();
    page.unmount();
});

it('says when an update stopped instead of promising it is over soon', () => {
    const { page, screen } = open(503, true);
    expect(screen.text.value.title).toBe('The update stopped');
    page.unmount();
});
