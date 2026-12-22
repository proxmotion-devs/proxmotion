import { router } from '@inertiajs/vue3';
import { mount, enableAutoUnmount, flushPromises } from '@vue/test-utils';
import { it, expect, afterEach, vi } from 'vite-plus/test';
import { reactive, ref, nextTick } from 'vue';
import {
    useServerBackups,
    useServerSnapshots,
    useServerApps,
    useServerUsage,
    useAppLog,
    useUsageHistory,
    useServerEntitlements,
    type ServerBackupsProps,
    type AppInstallation,
} from '@proxmotion/theme-sdk';

vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ props: { locale: 'en' } }),
}));
enableAutoUnmount(afterEach);
afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});
function setup<T>(create: () => T) {
    let state!: T;
    const wrapper = mount({
        setup() {
            state = create();
            return () => null;
        },
    });
    return { state, wrapper };
}
const backups = () =>
    reactive<ServerBackupsProps>({
        server: 'a',
        hostname: 'vm.example',
        backups: {
            slots: 1,
            replaces: null,
            unavailable: null,
            storage: 'store',
            items: [
                {
                    id: 'copy',
                    kind: 'manual',
                    label: null,
                    size_bytes: 100,
                    os_template: null,
                    created_at: null,
                    storage: 'store',
                    restorable: true,
                    unrestorable_reason: null,
                },
            ],
            schedule: {
                own: null,
                package: 'none',
                effective: 'none',
                timezone: 'UTC',
                next_at: null,
                blocked: null,
            },
        },
    });
it('rechecks the backup, quota, target and hostname at submission', () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const props = backups();
    const { state: c } = setup(() => useServerBackups(props));
    c.take();
    const item = props.backups.items[0];
    c.startRestore(item);
    c.restoreForm.confirm_hostname = 'wrong';
    c.restore();
    c.restoreForm.confirm_hostname = props.hostname;
    props.terminated = true;
    c.restore();
    props.terminated = false;
    props.backups.items = [{ ...item, restorable: false }];
    c.restore();
    props.backups.items = [item];
    props.busy = true;
    c.restore();
    props.busy = false;
    props.server = 'b';
    c.restore();
    expect(post).not.toHaveBeenCalled();
    props.server = 'a';
    c.restore();
    expect(post).toHaveBeenCalledOnce();
    expect(post.mock.calls[0][0]).toContain('/a/backups/copy/restore');
});
it('keeps retained backups deletable and rejects a stale snapshot rollback', () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const props = backups();
    props.terminated = true;
    const { state: b } = setup(() => useServerBackups(props));
    const finish = vi.fn();
    b.remove('removed', finish);
    expect(finish).toHaveBeenCalledOnce();
    b.remove('copy', finish);
    expect(visit).toHaveBeenCalledOnce();
    const snapshot = { id: 's', label: null, created_at: null };
    const data = reactive({
        server: 'a',
        hostname: 'vm',
        snapshots: { items: [snapshot], slots: 2, unavailable: null },
    });
    const { state: s } = setup(() => useServerSnapshots(data));
    s.startRollback(snapshot);
    s.rollback();
    s.rollbackForm.confirm_hostname = 'vm';
    data.snapshots.items = [];
    s.rollback();
    expect(post).not.toHaveBeenCalled();
});
it('rejects obsolete upgrades and grants only an eligible app', () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const item: AppInstallation = {
        uuid: 'i',
        app: 'Example',
        version: '1',
        status: 'installed',
        is_trial: false,
        progress: 100,
        step: null,
        error: null,
        created_at: null,
        finished_at: null,
        can_uninstall: true,
        actions: [],
        upgrade: { version: '2', inputs: [] },
        runs: [],
        logs: [],
        has_outputs: false,
    };
    const props = reactive({
        server: 'a',
        apps: [item],
        options: [{ slug: 'example', name: 'Example', inputs: [] }],
    });
    const { state: c } = setup(() => useServerApps(props));
    c.openUpgrade(item);
    props.apps = [{ ...item, upgrade: null }];
    c.submitUpgrade();
    c.openDialog();
    props.options = [];
    c.submit();
    const { state: rights } = setup(() =>
        useServerEntitlements({
            server: 'a',
            options: [{ value: 'example', label: 'Example' }],
            entitlements: [],
        }),
    );
    rights.form.app = 'missing';
    rights.grant();
    expect(post).not.toHaveBeenCalled();
    rights.openDialog();
    rights.grant();
    expect(post.mock.calls[0][1]).toMatchObject({ app: 'example' });
});
it('caps quota display and submits the inverse exemption', () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const { state: c } = setup(() =>
        useServerUsage({
            server: 'a',
            exempt: false,
            usage: {
                violations: [],
                traffic: {
                    period_start: '',
                    period_end: '',
                    in_bytes: 1,
                    out_bytes: 2,
                    counted_bytes: 3,
                    quota_bytes: 2,
                },
            },
        }),
    );
    expect(c.percent.value).toBe(100);
    c.toggleExempt();
    expect(visit.mock.calls[0][1]?.data).toEqual({ usage_exempt: true });
});
it('drops a delayed log body after changing attempts and clears on close', async () => {
    let release!: (chunk: unknown) => void;
    const first = new Promise((resolve) => {
        release = resolve;
    });
    const fetch = vi
        .fn()
        .mockResolvedValueOnce({ ok: true, json: () => first })
        .mockResolvedValueOnce(
            Response.json({
                text: 'new',
                cursor: 3,
                live: false,
                reset: true,
                step: null,
                progress: 100,
            }),
        );
    vi.stubGlobal('fetch', fetch);
    const open = ref(true);
    const { state: c } = setup(() =>
        useAppLog(
            {
                heading: 'Log',
                logs: [
                    { label: 'First', value: 'one' },
                    { label: 'Second', value: 'two' },
                ],
            },
            open,
        ),
    );
    await flushPromises();
    c.selected.value = 'two';
    await flushPromises();
    release({ text: 'old', reset: true });
    await flushPromises();
    expect(c.text.value).toBe('new');
    open.value = false;
    await nextTick();
    expect(c.text.value).toBe('');
});
it('cancels usage history on target change and unmount', async () => {
    const fetch = vi.fn(() => new Promise(() => {}));
    vi.stubGlobal('fetch', fetch);
    const props = reactive({ serverUuid: 'a' });
    const { wrapper } = setup(() => useUsageHistory(props));
    props.serverUuid = 'b';
    await nextTick();
    const signals = vi
        .mocked(window.fetch)
        .mock.calls.map((call) => call[1]?.signal);
    expect(signals[0]?.aborted).toBe(true);
    expect(signals[1]?.aborted).toBe(false);
    wrapper.unmount();
    expect(signals[1]?.aborted).toBe(true);
});
