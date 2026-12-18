import { mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { nextTick, reactive } from 'vue';
import {
    useDashboard,
    useServerDetails,
    type DashboardProps,
    type ServerDetailsProps,
} from '@proxmotion/theme-sdk';
import { ref } from 'vue';
import { useServerAccess } from '@proxmotion/theme-sdk';
import { useServerActions } from '@/screens/admin/servers/Show';

const { reload, layout, poll, submit, visit } = vi.hoisted(() => ({
    reload: vi.fn(),
    layout: vi.fn(),
    poll: vi.fn(() => ({ start: vi.fn(), stop: vi.fn() })),
    submit: vi.fn(),
    visit: vi.fn(),
}));
vi.mock('@inertiajs/vue3', () => ({
    router: { reload, visit, on: vi.fn(() => vi.fn()) },
    setLayoutProps: layout,
    usePage: () => ({ url: '/admin/servers/demo', props: { locale: 'en' } }),
    useHttp: () => ({ submit }),
    usePoll: poll,
}));
afterEach(() => {
    vi.useRealTimers();
    vi.clearAllMocks();
    sessionStorage.clear();
});

it('updates the dashboard scope, links and refresh interval after partial visits', async () => {
    vi.useFakeTimers();
    const props = reactive({
        scope: 'a',
        live: { nodes: [{ uuid: 'a' }] },
        scopedServers: { active: 1 },
        refreshSeconds: 10,
    });
    const view = mount({
        setup() {
            const { scopedNode, serverStats, show } = useDashboard(
                props as unknown as DashboardProps,
            );
            return { scopedNode, serverStats, show };
        },
        template:
            '<button @click="show(null, \'hour\')" :data-link="serverStats[0].href.url">{{scopedNode.uuid}} {{serverStats[0].value}}</button>',
    });
    expect(view.text()).toBe('a 1');
    expect(view.attributes('data-link')).toBe('/admin/servers?status=active');
    Object.assign(props, {
        scope: 'b',
        live: { nodes: [{ uuid: 'b' }] },
        scopedServers: { active: 7 },
        refreshSeconds: 20,
    });
    await nextTick();
    expect(view.text()).toBe('b 7');
    await view.trigger('click');
    expect(visit.mock.calls[0][0].url).toBe('/admin');
    vi.advanceTimersByTime(10000);
    expect(reload).not.toHaveBeenCalled();
    vi.advanceTimersByTime(10000);
    expect(reload).toHaveBeenCalledOnce();
    view.unmount();
});

function server(uuid: string, network_model = 'nat') {
    return {
        uuid,
        hostname: uuid,
        status: 'active',
        network_model,
        has_password: true,
    };
}

it('switches breadcrumbs, tabs and network labels without completing another server’s task', async () => {
    const props = reactive({
        server: server('one'),
        apps: [],
        firewall: { rules: [] },
        sshKeys: { keys: [] },
        snapshots: { items: [] },
        backups: { items: [] },
        tasks: [{ type: 'change_ssh_keys', status: 'running' }],
    });
    sessionStorage.setItem('server-tab:one', 'tasks');
    sessionStorage.setItem('server-tab:two', 'usage');
    const view = mount({
        setup() {
            const details = useServerDetails(
                props as unknown as ServerDetailsProps,
            );
            expect(details).not.toHaveProperty('revealPassword');
            const { title, tab, modelLabel } = details;
            return () => [title.value, tab.value, modelLabel.value].join('/');
        },
    });
    expect(view.text()).toBe('one/tasks/NAT');
    props.server = server('two', 'bridged');
    props.tasks = [];
    await nextTick();
    expect(view.text()).toBe('two/usage/Bridged public IP');
    expect(layout.mock.lastCall?.[0].breadcrumbs[1].href.url).toBe(
        '/admin/servers/two',
    );
    expect(sessionStorage.getItem('server-tab:one')).toBe('tasks');
    expect(poll).toHaveBeenCalledOnce();
    expect(reload).not.toHaveBeenCalled();
    view.unmount();
});

it('discards a late password and clears dialogs on a target change', async () => {
    const props = reactive({ server: server('one'), tasks: [] });
    let actions!: ReturnType<typeof useServerActions> &
        ReturnType<typeof useServerAccess>;
    const view = mount({
        setup() {
            const target = props as unknown as ServerDetailsProps;
            actions = {
                ...useServerActions(target),
                ...useServerAccess(target, ref('overview')),
            };
            return () => null;
        },
    });
    actions.suspending.value = true;
    submit.mockResolvedValueOnce({ password: 'previous' });
    const pending = actions.revealPassword();
    props.server = server('two');
    await pending;
    expect(submit).toHaveBeenCalledOnce();
    expect(actions.revealedPassword.value).toBeNull();
    expect(actions.suspending.value).toBe(false);
    view.unmount();
});
