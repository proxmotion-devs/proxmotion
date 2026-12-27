import { mount, enableAutoUnmount } from '@vue/test-utils';
import Vm from '../../themes/compass/pages/admin/servers/Show.vue';
import type { ServerDetailsProps } from '@proxmotion/theme-sdk';
import Container from '../../themes/compass/pages/admin/servers/ShowContainer.vue';
import { router } from '@inertiajs/vue3';
import { afterEach, it, expect, vi } from 'vite-plus/test';
import { reactive, ref, nextTick } from 'vue';
import {
    useServerConfirmation,
    useContainerReinstall,
    useServerReinstall,
    useServerAccess,
    useServerPasswordReset,
    useServerUnsuspend,
    type ContainerDetailsProps,
    type ServerConfirmationProps,
} from '@proxmotion/theme-sdk';

const { submit } = vi.hoisted(() => ({ submit: vi.fn() }));
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    usePage: () => ({ url: '/admin/servers/a', props: { locale: 'en' } }),
    setLayoutProps: vi.fn(),
    usePoll: () => ({ start: vi.fn(), stop: vi.fn() }),
    useHttp: () => ({ submit }),
}));
enableAutoUnmount(afterEach);
afterEach(() => {
    vi.restoreAllMocks();
    submit.mockReset();
});
function setup<T>(create: () => T) {
    let actions!: T;
    const view = mount({
        setup() {
            actions = create();
            return () => null;
        },
    });
    return { actions, view };
}
it.each(['terminate', 'rebuild', 'trial-reset'] as const)(
    'binds %s to the chosen server and hostname',
    async (operation) => {
        const request = vi
            .spyOn(router, operation === 'terminate' ? 'delete' : 'post')
            .mockImplementation(() => {});
        const target = reactive<ServerConfirmationProps>({
            operation,
            server: 'a',
            hostname: 'vm.example',
            description: 'Confirm',
        });
        const { actions: c } = setup(() => useServerConfirmation(target));
        c.openDialog();
        c.form.confirm_hostname = 'wrong';
        c.confirm();
        c.form.confirm_hostname = 'vm.example';
        target.server = 'b';
        await nextTick();
        c.confirm();
        expect(request).not.toHaveBeenCalled();
        expect(c.open.value).toBe(false);
        c.openDialog();
        c.form.confirm_hostname = 'VM.EXAMPLE';
        c.confirm();
        expect(request).toHaveBeenCalledOnce();
        expect(request.mock.calls[0][0]).toContain('/servers/b');
    },
);
it('offers deletion from the panel alone only for a server out of reach', () => {
    const request = vi.spyOn(router, 'delete').mockImplementation(() => {});
    const target = reactive<ServerConfirmationProps>({
        operation: 'terminate',
        server: 'a',
        hostname: 'vm.example',
        description: 'Confirm',
        nodeLost: true,
    });
    const { actions: c } = setup(() => useServerConfirmation(target));
    expect(c.canWriteOff.value).toBe(true);
    c.openDialog();
    c.form.confirm_hostname = 'vm.example';
    c.form.node_gone = true;
    target.nodeLost = false;
    c.confirm();
    expect(request).toHaveBeenCalledOnce();
    expect(c.form.node_gone).toBe(false);
});
it('invalidates a pending secret on hide, tab change and unmount and gates recovery', async () => {
    const props = container();
    const tab = ref('overview');
    const { actions: c, view } = setup(() => useServerAccess(props, tab));
    expect(c.consoleUrl.value).toBeNull();
    props.live = { vm: 'present', power: 'running', node: 'pve1' };
    expect(c.consoleUrl.value).toContain('/servers/a/');
    expect(c.recoveryUrl.value).toContain('/servers/a/');
    props.server.busy = true;
    expect(c.recoveryUrl.value).toBeNull();
    props.server.busy = false;
    submit.mockResolvedValue({ password: 'example' });
    const read = c.revealPassword();
    void c.revealPassword();
    c.hidePassword();
    await read;
    expect(submit).toHaveBeenCalledOnce();
    expect(c.revealedPassword.value).toBeNull();
    await c.revealPassword();
    expect(c.revealedPassword.value).toBe('example');
    tab.value = 'tasks';
    expect(c.revealedPassword.value).toBeNull();
    tab.value = 'overview';
    const last = c.revealPassword();
    view.unmount();
    await last;
    expect(c.revealedPassword.value).toBeNull();
});
it('checks archive availability and clears KVM inputs on dismissal', async () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const { actions: ct } = setup(() =>
        useContainerReinstall({
            server: 'a',
            hostname: 'ct',
            templates: [],
            disabled: false,
        }),
    );
    ct.openDialog();
    ct.form.lxc_template = 'gone';
    ct.form.confirm_hostname = 'ct';
    ct.submit();
    expect(post).not.toHaveBeenCalled();
    ct.form.lxc_template = '';
    ct.submit();
    expect(post).toHaveBeenCalledOnce();
    const { actions: vm } = setup(() =>
        useServerReinstall({
            server: 'a',
            hostname: 'vm',
            options: {
                apps: [],
                osTemplates: [{ value: 'os', label: 'Linux' }],
            },
        }),
    );
    vm.open.value = true;
    await nextTick();
    vm.form.app_inputs = { token: 'temporary' };
    vm.form.confirm_hostname = 'no';
    vm.submit();
    expect(post).toHaveBeenCalledOnce();
    vm.open.value = false;
    await nextTick();
    expect(vm.form.app_inputs).toEqual({});
});
it('blocks stale and duplicate lifecycle submissions', () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const props = reactive({ server: 'a', disabled: false });
    const { actions: reset } = setup(() => useServerPasswordReset(props));
    const { actions: resume } = setup(() => useServerUnsuspend(props));
    reset.open.value = true;
    reset.confirm();
    reset.confirm();
    expect(visit).toHaveBeenCalledOnce();
    resume.open.value = true;
    props.server = 'b';
    resume.submit();
    expect(post).not.toHaveBeenCalled();
});

function container() {
    const props = reactive<ContainerDetailsProps>({
        server: {
            uuid: 'a',
            hostname: 'ct',
            vmid: 101,
            busy: false,
            status: 'active',
            can_retry: false,
            can_terminate: true,
            has_password: true,
            archive: 'alpine',
            billing_system: null,
            cluster: 'east',
            node: 'pve1',
            location: 'east',
            storage: null,
            cpu_cores: 1,
            memory_mib: 512,
            disk_mib: 2048,
            addresses: [],
        },
        tasks: [],
        containerTemplates: [],
    });
    return props;
}
it('renders an independent LXC view and gates console links', async () => {
    const props = container();
    const view = mount(Container, { props });
    expect(view.findAll('a[target="_blank"]')).toHaveLength(0);
    await view.setProps({
        live: { vm: 'present', power: 'running', node: 'pve1' },
    });
    expect(view.findAll('a[target="_blank"]')).toHaveLength(2);
    await view.setProps({ server: { ...props.server, busy: true } });
    expect(view.findAll('a[target="_blank"]')).toHaveLength(0);
});

it('drives the independent VM view through retry, typed rebuild and navigation', async () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const props = {
        server: {
            uuid: 'kvm',
            hostname: 'vm.example',
            status: 'error',
            busy: false,
            can_retry: true,
            can_rebuild: true,
            network_model: 'bridged',
            addresses: [],
            cluster: { uuid: 'c', name: 'East' },
            billing_system: null,
        },
        tasks: [],
        apps: [],
        scripts: [],
        scriptRuns: [],
        drifts: [],
        sshKeys: { keys: [] },
        firewall: { rules: [] },
        snapshots: { items: [] },
        backups: { items: [] },
        reinstallOptions: { osTemplates: [], apps: [] },
        moveOptions: { moves: [] },
        diskMove: { targets: [] },
        reinstallLimit: {},
        resourceOptions: { current: { package: '' }, packages: [] },
        addressPools: [],
        appOptions: [],
        unavailableApps: [],
        entitlements: [],
        entitlementOptions: [],
    } as unknown as ServerDetailsProps;
    const view = mount(Vm, { props });
    const click = async (label: string) => {
        const button = view.findAll('button').find((b) => b.text() === label);
        expect(button, label).toBeDefined();
        await button!.trigger('click');
    };
    await click('Retry');
    expect(visit.mock.calls[0][0]).toMatchObject({
        url: '/admin/servers/kvm/retry',
        method: 'post',
    });
    await click('Rebuild from scratch');
    const field = view.get('input[autocomplete="off"]');
    await field.setValue('wrong');
    expect(
        view
            .findAll('button')
            .find((b) => b.text() === 'Confirm')!
            .attributes('disabled'),
    ).toBeDefined();
    await click('Cancel');
    await click('Apps');
    await click('Tasks');
    expect(view.get('nav button[aria-pressed="true"]').text()).toBe('Tasks');
    expect(visit).toHaveBeenCalledOnce();
});
