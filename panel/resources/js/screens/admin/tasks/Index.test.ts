import { router } from '@inertiajs/vue3';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { useTasks, type Props } from './Index';

const { start, stop } = vi.hoisted(() => ({ start: vi.fn(), stop: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({
    router: { visit: vi.fn() },
    usePoll: () => ({ start, stop }),
}));

const use = (
    status: string,
    filters: Partial<Props['filters']> = {},
): ReturnType<typeof useTasks> =>
    useTasks({
        tasks: { data: [{ status }] } as unknown as Props['tasks'],
        filters: {
            state: 'all',
            type: null,
            actor: null,
            days: null,
            cluster: null,
            server: null,
            search: null,
            ...filters,
        },
        server: null,
        clusters: [],
        types: ['create'],
        periods: [7],
    });

beforeEach(() => vi.clearAllMocks());

it('sends only the filters that are set', () => {
    const tasks = use('succeeded');
    tasks.form.search = ' vps ';
    tasks.form.days = '7';
    tasks.apply();

    expect(router.visit).toHaveBeenCalledWith(
        expect.objectContaining({ url: '/admin/tasks?days=7&search=vps' }),
        expect.anything(),
    );
});

it('clears every filter at once', () => {
    const tasks = use('failed', { state: 'failed', server: 'x' });
    expect(tasks.filtered.value).toBe(true);
    tasks.clear();

    expect(router.visit).toHaveBeenCalledWith(
        expect.objectContaining({ url: '/admin/tasks' }),
        expect.anything(),
    );
});

it('polls only while a task runs', () => {
    use('succeeded');
    expect(start).not.toHaveBeenCalled();
    use('running');
    expect(start).toHaveBeenCalledOnce();
});
