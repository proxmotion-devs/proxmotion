import { router } from '@inertiajs/vue3';
import { enableAutoUnmount, mount } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { effectScope, nextTick, reactive } from 'vue';
import type { App } from 'vue';
import { installI18n } from '@/lib/i18n';
import Create from '@/pages/admin/bulk-operations/Create.vue';
import List from '@/pages/admin/bulk-operations/Index.vue';
import Progress from '@/pages/admin/bulk-operations/Show.vue';
import {
    useBulkOperationPlan,
    useBulkOperationProgress,
    type BulkOperationListProps,
    type BulkOperationPlanProps,
    type BulkOperationProgressProps,
} from '@proxmotion/theme-sdk';

const { start, stop } = vi.hoisted(() => ({ start: vi.fn(), stop: vi.fn() }));
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href.url??href"><slot/></a>',
    },
    usePoll: () => ({ start, stop }),
    setLayoutProps: vi.fn(),
    usePage: () => ({ props: { locale: 'en', errors: {} } }),
}));
const global = {
    plugins: [{ install: (app: App) => installI18n(app, 'en') }],
};
enableAutoUnmount(afterEach);
beforeEach(() => vi.restoreAllMocks());

const server = {
    uuid: 'a',
    hostname: 'a.example.com',
    vmid: 101,
    power: 'running',
    cpu_cores: 2,
    memory_mib: 2048,
    disk_mib: 20480,
    node: 'pve1',
    storage: 'local-lvm',
    refusal: null,
    target: 'pve2',
    target_storage: 'local-lvm',
    copies_disk: true,
    keeps_vmid: true,
};
const plan: BulkOperationPlanProps = {
    requestUuid: 'request-1',
    spec: {
        kind: 'move',
        action: null,
        target: null,
        storage: null,
        node: 'node-1',
        source_storage: null,
        routed_confirmed: false,
    },
    source: { node: 'pve1', storage: null, is_maintenance: false, total: 3 },
    actions: [],
    plan: [
        server,
        { ...server, uuid: 'b', hostname: 'b.example.com', copies_disk: false },
        {
            ...server,
            uuid: 'c',
            hostname: 'c.example.com',
            refusal: 'It has snapshots.',
            target: null,
            target_storage: null,
        },
    ],
    targets: [
        {
            value: 'node-2',
            label: 'pve2',
            cluster: 'Main',
            online: true,
            maintenance: false,
        },
    ],
    storages: [],
    maxConcurrency: 10,
    maxServers: 100,
};
const progress: BulkOperationProgressProps = {
    operation: {
        uuid: 'operation-1',
        kind: 'move',
        action: null,
        status: 'running',
        settled: false,
        source_node: 'pve1',
        source_storage: null,
        user: 'Ada',
        created_at: null,
        finished_at: null,
        concurrency: 2,
        can_manage: true,
    },
    items: (['succeeded', 'running', 'pending', 'failed'] as const).map(
        (status, index) => ({
            position: index + 1,
            hostname: `${status}.example.com`,
            server: `server-${index}`,
            vmid: 100 + index,
            status,
            target: 'pve2',
            storage: null,
            step: null,
            error: status === 'failed' ? 'No room.' : null,
            waiting: false,
            started_at: null,
            finished_at: null,
            can_retry: status === 'failed',
        }),
    ),
    remaining: {
        total: 1,
        servers: [
            {
                uuid: 'x',
                hostname: 'left.example.com',
                vmid: 9,
                included: false,
            },
        ],
    },
};

it('shows the plan, why a server is left out and what a node receives', () => {
    const text = mount(Create, { props: plan, global }).text();
    expect(text).toContain('It has snapshots.');
    expect(text).toContain('2 of 3 servers chosen');
    expect(text).toContain('2 servers, 4 GiB memory, 20 GiB of disks to copy');
});

it('starts only once the phrase is typed, with the servers still ticked', () => {
    const scope = effectScope();
    const api = scope.run(() => useBulkOperationPlan(plan))!;
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    api.submit();
    expect(post).not.toHaveBeenCalled();

    api.toggle('b', false);
    api.form.confirmation = 'I CONFIRM';
    api.submit();
    expect(post).toHaveBeenCalledOnce();
    expect(post.mock.calls[0][1]).toMatchObject({
        kind: 'move',
        node: 'node-1',
        servers: ['a'],
        maintenance: true,
        request_uuid: 'request-1',
    });
    scope.stop();
});

it('plans again for another node and keeps what was unticked', async () => {
    const scope = effectScope();
    const props = reactive(structuredClone(plan));
    const api = scope.run(() => useBulkOperationPlan(props))!;
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    api.toggle('b', false);
    api.form.confirmation = 'I CONFIRM';
    api.target.value = 'node-2';
    expect((visit.mock.calls[0][0] as { url: string }).url).toContain(
        'target=node-2',
    );
    props.plan = props.plan.map((item) => ({ ...item, refusal: null }));
    await nextTick();
    expect(api.form.servers).toEqual(['a', 'c']);
    // Another plan needs another confirmation.
    expect(api.form.confirmation).toBe('');
    scope.stop();
});

it('needs no phrase to start servers', () => {
    const scope = effectScope();
    const api = scope.run(() =>
        useBulkOperationPlan({
            ...plan,
            source: null,
            spec: { ...plan.spec, kind: 'power', action: 'start', node: null },
        }),
    )!;
    expect(api.needsPhrase.value).toBe(false);
    expect(api.canSubmit.value).toBe(true);
    scope.stop();
});

it('shows progress, what is left and steers it', () => {
    const text = mount(Progress, { props: progress, global }).text();
    expect(text).toContain('No room.');
    expect(text).toContain('left.example.com');
    expect(text).toContain('not part of this operation');

    const scope = effectScope();
    const props = reactive(structuredClone(progress));
    const api = scope.run(() => useBulkOperationProgress(props))!;
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    expect(start).toHaveBeenCalled();
    expect(api.canPause.value).toBe(true);
    api.pause();
    api.cancel();
    // One request at a time.
    expect(post).toHaveBeenCalledOnce();
    scope.stop();
});

it('stops polling once nothing runs and offers nothing without the permission', async () => {
    const scope = effectScope();
    const props = reactive(structuredClone(progress));
    const api = scope.run(() => useBulkOperationProgress(props))!;
    stop.mockClear();
    props.operation.settled = true;
    props.operation.can_manage = false;
    await nextTick();
    expect(stop).toHaveBeenCalled();
    expect(api.canPause.value).toBe(false);
    expect(api.canRetryAll.value).toBe(false);
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    api.retryItem(4);
    expect(post).not.toHaveBeenCalled();
    scope.stop();
});

it('lists operations with their outcome', () => {
    const operations = {
        data: [{ ...progress.operation, total: 4, succeeded: 1, failed: 1 }],
        current_page: 1,
        last_page: 1,
        links: [],
    } as unknown as BulkOperationListProps['operations'];
    expect(mount(List, { props: { operations }, global }).text()).toContain(
        '1 of 4 done · 1 failed',
    );
});
