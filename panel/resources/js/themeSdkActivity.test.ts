import { mount, enableAutoUnmount } from '@vue/test-utils';
import { ref, reactive, nextTick, h } from 'vue';
import { it, expect, vi, afterEach } from 'vite-plus/test';
import {
    useContainerDetails,
    useServerDetails,
    useServerTaskHistory,
    useServerFailure,
    type ContainerDetailsProps,
    type ServerDetailsProps,
    type TaskProgress,
} from '@proxmotion/theme-sdk';
import { useServerAccess } from '@proxmotion/theme-sdk';

const { poll, start, stop, layout, visit, submit } = vi.hoisted(() => ({
    poll: vi.fn(),
    start: vi.fn(),
    stop: vi.fn(),
    layout: vi.fn(),
    visit: vi.fn(),
    submit: vi.fn(),
}));
const page = reactive({ url: '/admin/servers/a', props: { locale: 'en' } });
vi.mock('@inertiajs/vue3', () => ({
    router: { visit },
    usePoll: poll,
    setLayoutProps: layout,
    usePage: () => page,
    useHttp: () => ({ submit }),
}));
enableAutoUnmount(afterEach);
afterEach(() => {
    vi.clearAllMocks();
    sessionStorage.clear();
    page.url = '/admin/servers/a';
});
const task = (): TaskProgress => ({
    uuid: 'first',
    status: 'queued',
    type: 'create',
    steps: [],
    planned_steps: ['create_container'],
    created_at: null,
});
const container = () =>
    reactive<ContainerDetailsProps>({
        server: {
            uuid: 'a',
            hostname: 'guest',
            vmid: 101,
            busy: false,
            status: 'active',
            can_retry: false,
            can_terminate: true,
            has_password: true,
            archive: null,
            billing_system: null,
            cluster: 'east',
            node: 'one',
            location: 'east',
            storage: null,
            cpu_cores: 1,
            memory_mib: 512,
            disk_mib: 2048,
            addresses: [],
        },
        tasks: [task()],
        containerTemplates: [],
    });
it('keeps LXC reads scoped to one server and one task poll', async () => {
    poll.mockReturnValue({ start, stop });
    const props = container();
    sessionStorage.setItem('server-tab:a', 'apps');
    let details!: ReturnType<typeof useContainerDetails>;
    const view = mount({
        setup() {
            details = useContainerDetails(props);
            const history = useServerTaskHistory(props);
            const failure = useServerFailure(props);
            return () =>
                h(
                    'section',
                    details.tab.value === 'tasks'
                        ? (failure.failed.value?.error ??
                              history.TASK_STATUS_LABELS[props.tasks[0].status])
                        : details.title.value,
                );
        },
    });
    expect(details).not.toHaveProperty('passwordRequest');
    expect(details.tab.value).toBe('overview');
    expect(details.vmState.value).toBeNull();
    expect(details.blocked.value).toBe(true);
    expect(details.busyReason.value).toBe('task');
    expect(poll).toHaveBeenCalledOnce();
    expect(start).toHaveBeenCalledOnce();
    const read = poll.mock.calls[0][1]();
    const cancel = vi.fn();
    read.onCancelToken({ cancel });
    page.url = '/admin/servers/a?tab=tasks';
    await nextTick();
    expect(details.tab.value).toBe('tasks');
    props.tasks[0].status = 'running';
    await nextTick();
    expect(start).toHaveBeenCalledOnce();
    props.tasks[0].status = 'failed';
    props.tasks[0].error = 'Template missing';
    props.live = { power: null, vm: 'elsewhere', node: 'other' };
    await nextTick();
    expect(view.text()).toBe('Template missing');
    expect(details.notice.value?.params.node).toBe('other');
    expect(details.busy.value).toBe(false);
    expect(cancel).toHaveBeenCalledOnce();
    props.server = { ...props.server, uuid: 'b', hostname: 'new', busy: true };
    page.url = '/admin/servers/b';
    await nextTick();
    expect(details.busyReason.value).toBe('server');
    expect(view.text()).toBe('new');
    expect(layout.mock.lastCall?.[0].breadcrumbs[1].href.url).toBe(
        '/admin/servers/b',
    );
    expect(sessionStorage.getItem('server-tab:a')).toBe('tasks');
    expect(start).toHaveBeenCalledTimes(2);
    expect(stop).toHaveBeenCalledTimes(2);
    view.unmount();
    expect(stop).toHaveBeenCalledTimes(3);
});
it('drops unavailable VM tabs and distinguishes app work from queued tasks', async () => {
    poll.mockReturnValue({ start, stop });
    const props = reactive({
        server: {
            uuid: 'a',
            hostname: 'vm',
            busy: false,
            status: 'active',
            network_model: 'nat',
        },
        apps: [{ status: 'installing', runs: [] }],
        tasks: [],
        firewall: { rules: [] },
        sshKeys: { keys: [] },
        snapshots: { items: [] },
        backups: { items: [] },
    });
    page.url = '/admin/servers/a?tab=usage';
    let details!: ReturnType<typeof useServerDetails>;
    mount({
        setup() {
            details = useServerDetails(props as unknown as ServerDetailsProps);
            return () => null;
        },
    });
    expect(details.tab.value).toBe('usage');
    expect(details.canEditRdns({})).toBe(false);
    expect(details.canEditRdns({ rdns_available: true })).toBe(true);
    props.server.network_model = 'bridged';
    expect(details.canEditRdns({ rdns_available: false })).toBe(false);
    expect(details.busyReason.value).toBe('app');
    details.checkAgain();
    expect(visit).not.toHaveBeenCalled();
    props.apps = [];
    details.checkAgain();
    details.checkAgain();
    expect(visit).toHaveBeenCalledOnce();
    expect(visit.mock.calls[0][0]).toEqual({
        method: 'post',
        url: '/admin/servers/a/verify',
    });
    visit.mock.calls[0][1].onFinish();
    expect(details.verifying.value).toBe(false);
    props.server.status = 'provisioning';
    props.apps = [];
    await nextTick();
    expect(details.tab.value).toBe('overview');
    expect(details.busyReason.value).toBeNull();
});
it('invalidates stale choices and submits a permitted task action once', async () => {
    const props = container();
    const item = props.tasks[0];
    item.can_fail = true;
    let history!: ReturnType<typeof useServerTaskHistory>;
    mount({
        setup() {
            history = useServerTaskHistory(props);
            return () => null;
        },
    });
    history.failing.value = item;
    item.can_fail = false;
    await nextTick();
    expect(history.failing.value).toBeNull();
    history.markFailed();
    expect(visit).not.toHaveBeenCalled();
    item.can_cancel = true;
    history.cancelling.value = item;
    history.stopScript();
    history.stopScript();
    expect(visit).toHaveBeenCalledOnce();
    expect(visit.mock.calls[0][0].url).toContain('/first/cancel');
    visit.mock.calls[0][1].onFinish();
    expect(history.processing.value).toBe(false);
    expect(history.cancelling.value).toBeNull();
});
it('discards credentials returned for the previous container', async () => {
    const props = container();
    let actions!: ReturnType<typeof useServerAccess>;
    mount({
        setup() {
            actions = useServerAccess(props, ref('overview'));
            return () => null;
        },
    });
    submit.mockResolvedValueOnce({ password: 'temporary' });
    const pending = actions.revealPassword();
    props.server.uuid = 'b';
    await pending;
    expect(actions.revealedPassword.value).toBeNull();
});
