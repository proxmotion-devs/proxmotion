import { router } from '@inertiajs/vue3';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { useNotices, type Notice, type Props } from './Index';

vi.mock('@inertiajs/vue3', () => ({ router: { visit: vi.fn() } }));

const notice = (values: Partial<Notice> = {}): Notice => ({
    uuid: 'a',
    severity: 'critical',
    category: 'infrastructure',
    event: 'Cluster unreachable',
    subject: 'Cluster A is unreachable',
    lines: [],
    path: '/admin/clusters',
    occurrences: 1,
    lasts: true,
    first_at: null,
    last_at: null,
    acknowledged_at: null,
    acknowledged_by: null,
    resolved_at: null,
    deliveries: [],
    ...values,
});
const use = (data: Notice[], values: Partial<Props> = {}) =>
    useNotices({
        notices: { data } as unknown as Props['notices'],
        filters: { state: 'open', severity: null, category: null },
        severities: ['critical', 'warning', 'info'],
        categories: ['infrastructure'],
        canAcknowledge: true,
        ...values,
    });

beforeEach(() => vi.mocked(router.visit).mockReset());

it('acknowledges only what is open', () => {
    use([
        notice(),
        notice({ uuid: 'b', acknowledged_at: '2026-01-01T00:00:00Z' }),
        notice({ uuid: 'c', resolved_at: '2026-01-01T00:00:00Z' }),
        notice({ uuid: 'd' }),
    ]).acknowledgeAll();

    expect(router.visit).toHaveBeenCalledWith(
        expect.objectContaining({
            url: '/admin/notifications/acknowledge',
            method: 'post',
        }),
        expect.objectContaining({ data: { notices: ['a', 'd'] } }),
    );
});

it('sends nothing without the permission or for what ended', () => {
    use([notice()], { canAcknowledge: false }).acknowledgeAll();
    const ended = notice({ resolved_at: '2026-01-01T00:00:00Z' });
    use([ended]).acknowledge(ended);

    expect(router.visit).not.toHaveBeenCalled();
});

it('leaves empty filters out of the address', () => {
    use([]).show('all');

    expect(vi.mocked(router.visit).mock.calls[0]?.[0]).toMatchObject({
        url: '/admin/notifications?state=all',
    });
});
