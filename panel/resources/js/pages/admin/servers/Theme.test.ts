import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vite-plus/test';
import { nextTick, reactive } from 'vue';
import { useShow } from '@/screens/admin/servers/Show';
import type { Props } from '@/screens/admin/servers/Show';

const poll = vi.hoisted(() => ({ start: vi.fn(), stop: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({
    router: { reload: vi.fn() },
    setLayoutProps: vi.fn(),
    usePage: () => ({ url: '/servers/demo', props: { locale: 'en' } }),
    useHttp: () => ({}),
    usePoll: () => poll,
}));

it('tracks tasks without depending on the server detail markup', async () => {
    const data = reactive({
        server: { uuid: 'demo', status: 'provisioning', hostname: 'demo' },
        tasks: [{ status: 'queued', type: 'create' }],
        apps: [],
    });
    const view = mount({
        setup() {
            const { busy } = useShow(data as unknown as Props);
            return () => String(busy.value);
        },
    });
    expect(view.text()).toBe('true');
    expect(poll.start).toHaveBeenCalledOnce();
    data.tasks[0].status = 'running';
    await nextTick();
    expect(poll.stop).not.toHaveBeenCalled();
    data.tasks[0].status = 'succeeded';
    await nextTick();
    expect(view.text()).toBe('false');
    expect(poll.stop).toHaveBeenCalledOnce();
    view.unmount();
});
