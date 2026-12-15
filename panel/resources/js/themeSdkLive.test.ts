import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { defineComponent, h, nextTick, reactive, ref } from 'vue';
import {
    useServerDetails,
    useServerStats,
    type ServerDetailsProps,
    type Task,
} from '@proxmotion/theme-sdk';

const { poll, start, stop, reload, socket, detach } = vi.hoisted(() => ({
    poll: vi.fn(),
    start: vi.fn(),
    stop: vi.fn(),
    reload: vi.fn(),
    socket: { private: vi.fn(), listen: vi.fn(), leave: vi.fn() },
    detach: vi.fn(),
}));
vi.mock('@inertiajs/vue3', () => ({
    router: { reload },
    setLayoutProps: vi.fn(),
    usePoll: poll,
    usePage: () => ({ url: '/admin/servers/one', props: { locale: 'en' } }),
}));
vi.mock('@/lib/echo', () => ({
    echo: () => socket,
    onConnection: (_: unknown, notify: (connected: boolean) => void) => {
        notify(true);
        return detach;
    },
}));
afterEach(() => {
    vi.unstubAllGlobals();
    vi.clearAllMocks();
    vi.useRealTimers();
});

it('keeps a single task owner after the request ends until the queued operation finishes', async () => {
    vi.useFakeTimers();
    poll.mockReturnValue({ start, stop });
    const task = reactive<Task>({
        uuid: 'task-1',
        status: 'queued',
        type: 'terminate',
        steps: [],
        error: null,
        created_at: null,
        finished_at: null,
        can_fail: false,
    });
    const props = reactive({
        server: { uuid: 'one', hostname: 'web', busy: false, status: 'active' },
        apps: [],
        tasks: [task],
        firewall: { rules: [] },
        sshKeys: { keys: [] },
        snapshots: { items: [] },
        backups: { items: [] },
    });
    const view = mount({
        setup() {
            const { busy, runningTasks } = useServerDetails(
                props as unknown as ServerDetailsProps,
            );
            const summary = () =>
                h(
                    'span',
                    busy.value ? runningTasks.value[0]?.status : task.status,
                );
            return () => h('section', [summary(), summary()]);
        },
    });
    expect(view.text()).toBe('queuedqueued');
    task.status = 'running';
    await nextTick();
    expect(view.text()).toBe('runningrunning');
    expect(start).toHaveBeenCalledOnce();
    task.status = 'failed';
    await nextTick();
    expect(view.text()).toBe('failedfailed');
    expect(stop).toHaveBeenCalledOnce();
    expect(poll).toHaveBeenCalledOnce();
    expect(socket.private).not.toHaveBeenCalled();
    view.unmount();
});

it('shares a stream between wrapped cards and disposes old task and stats reads on target change', async () => {
    vi.useFakeTimers();
    const fetchStats = vi.fn();
    let late!: (response: Response) => void;
    fetchStats
        .mockReturnValueOnce(
            new Promise<Response>((resolve) => {
                late = resolve;
            }),
        )
        .mockResolvedValue(
            Response.json({
                stats: { time: 20, status: 'stopped' },
                history: [],
            }),
        );
    vi.stubGlobal('fetch', fetchStats);
    poll.mockReturnValue({ start, stop });
    socket.private.mockReturnValue(socket);
    const target = reactive({
        server: {
            uuid: 'one',
            hostname: 'one',
            status: 'provisioning',
            busy: true,
        },
        apps: [],
        tasks: [],
    });
    const extra = ref(true);
    const Card = defineComponent({
        setup() {
            const { stats } = useServerStats(() => target.server.uuid);
            return () => h('span', String(stats.value?.time ?? '-'));
        },
    });
    const Page = defineComponent({
        setup() {
            useServerDetails(target as unknown as ServerDetailsProps);
            return () => h('section', [h(Card), extra.value ? h(Card) : null]);
        },
    });
    const view = mount({ render: () => h('main', [h(Page)]) });
    expect(poll).toHaveBeenCalledOnce();
    expect(poll.mock.calls[0][2].mode).toBe('rest');
    expect(start).toHaveBeenCalledOnce();
    const taskRead = poll.mock.calls[0][1]();
    const cancel = vi.fn();
    taskRead.onCancelToken({ cancel });
    expect(socket.private).toHaveBeenCalledExactlyOnceWith('admin.servers.one');
    expect(fetchStats).toHaveBeenCalledOnce();
    const oldSample = socket.listen.mock.calls[0][1];
    oldSample({ time: 10 });
    await nextTick();
    expect(view.text()).toBe('1010');
    extra.value = false;
    await nextTick();
    expect(socket.leave).not.toHaveBeenCalled();
    expect(view.text()).toBe('10');
    target.server.uuid = 'two';
    await nextTick();
    expect(cancel).toHaveBeenCalledOnce();
    expect(stop).toHaveBeenCalledOnce();
    expect(start).toHaveBeenCalledTimes(2);
    expect(fetchStats.mock.calls[0][1].signal.aborted).toBe(true);
    expect(socket.leave).toHaveBeenCalledExactlyOnceWith('admin.servers.one');
    expect(socket.private).toHaveBeenLastCalledWith('admin.servers.two');
    expect(detach).toHaveBeenCalledOnce();
    const cancelNext = vi.fn();
    poll.mock.calls[0][1]().onCancelToken({ cancel: cancelNext });
    taskRead.onFinish();
    late(Response.json({ stats: { time: 99 }, history: [] }));
    oldSample({ time: 100 });
    await flushPromises();
    expect(view.text()).toBe('20');
    target.server.busy = false;
    await nextTick();
    expect(cancelNext).toHaveBeenCalledOnce();
    const cancelIdle = vi.fn();
    reload.mockImplementation((options) =>
        options.onCancelToken({ cancel: cancelIdle }),
    );
    await vi.advanceTimersByTimeAsync(15000);
    expect(reload).toHaveBeenCalledOnce();
    view.unmount();
    expect(cancelIdle).toHaveBeenCalledOnce();
    expect(detach).toHaveBeenCalledTimes(2);
    expect(socket.leave).toHaveBeenLastCalledWith('admin.servers.two');
    socket.listen.mock.calls[1][1]({ time: 200 });
    await vi.advanceTimersByTimeAsync(60000);
    expect(fetchStats).toHaveBeenCalledTimes(2);
    expect(reload).toHaveBeenCalledOnce();
});

it('can pause a stream and preserves samples pushed before history arrives', async () => {
    vi.useFakeTimers();
    socket.private.mockReturnValue(socket);
    const fetchStats = vi
        .fn()
        .mockResolvedValue(
            Response.json({ stats: null, history: [{ time: 1 }] }),
        );
    vi.stubGlobal('fetch', fetchStats);
    const uuid = ref<string | null>(null);
    const view = mount({
        setup() {
            const { history } = useServerStats(uuid);
            return () => history.value.map((point) => point.time).join(',');
        },
    });
    expect(fetchStats).not.toHaveBeenCalled();
    uuid.value = 'one';
    socket.listen.mock.calls[0][1]({ time: 2 });
    await flushPromises();
    expect(view.text()).toBe('1,2');
    uuid.value = null;
    await nextTick();
    expect(view.text()).toBe('');
    await vi.advanceTimersByTimeAsync(60000);
    expect(fetchStats).toHaveBeenCalledOnce();
    expect(detach).toHaveBeenCalledOnce();
    view.unmount();
});
