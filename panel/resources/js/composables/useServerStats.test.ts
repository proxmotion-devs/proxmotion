import { flushPromises, mount } from '@vue/test-utils';
import { expect, it, vi } from 'vite-plus/test';
import { useServerStats } from '@/composables/useServerStats';

const socket = vi.hoisted(() => ({
    listen: vi.fn(),
    leave: vi.fn(),
    private: vi.fn(),
}));
vi.mock('@/lib/echo', () => ({
    echo: () => socket,
    onConnection: (_: unknown, notify: (connected: boolean) => void) =>
        notify(true),
}));

it('merges live stats into history and leaves the channel on unmount', async () => {
    socket.private.mockReturnValue(socket);
    vi.stubGlobal(
        'fetch',
        vi.fn().mockResolvedValue(Response.json({ stats: null, history: [] })),
    );
    try {
        const view = mount({
            setup() {
                const { live, stats } = useServerStats('demo');
                return () =>
                    live.value ? String(stats.value?.time) : 'offline';
            },
        });
        await flushPromises();
        expect(socket.private).toHaveBeenCalledWith('admin.servers.demo');
        const receive = socket.listen.mock.calls[0][1];
        receive({ time: 30 });
        receive({ time: 20 });
        await flushPromises();
        expect(view.text()).toBe('30');
        view.unmount();
        expect(socket.leave).toHaveBeenCalledWith('admin.servers.demo');
    } finally {
        vi.unstubAllGlobals();
    }
});
