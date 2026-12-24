import { router } from '@inertiajs/vue3';
import { mount, enableAutoUnmount, flushPromises } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { ref, effectScope, reactive, nextTick, type App } from 'vue';
import { installI18n } from '@/lib/i18n';
import Create from '@/pages/admin/servers/Create.vue';
import Adopt from '@/pages/admin/servers/Adopt.vue';
import {
    useServerIpv4,
    useServerAdoption,
    useServerCreate,
    type ServerAdoptionProps,
    type ServerCreateProps,
} from '@proxmotion/theme-sdk';
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href.url??href"><slot/></a>',
    },

    setLayoutProps: vi.fn(),
    usePage: () => ({ props: { locale: 'en', errors: {} } }),
}));
const global = { plugins: [(app: App) => installI18n(app, 'en')] };
enableAutoUnmount(afterEach);
afterEach(() => vi.restoreAllMocks());

const adoption: ServerAdoptionProps = {
    clusters: [{ value: 'c', label: 'East', resource_pool: 'pool' }],
    cluster: 'c',
    candidates: [
        {
            name: 'vm1',
            node: 'node',
            vmid: 100,
            type: 'qemu',
            pool: null,
            status: 'running',
            cpus: 2,
            memory_bytes: 1024,
            disk_bytes: 1024,
        },
    ],
    error: null,
    packages: [],
    billingSystems: [],
    addresses: [],
};
const create: ServerCreateProps = {
    locations: [
        { value: 'region', label: 'East', code: 'e', hostname_template: null },
    ],
    billingSystems: [],
    nodes: [],
    packages: [],
    placementGroups: [],
    ipv4Pools: [],
    apps: [],
    osTemplates: [{ value: 'linux', label: 'Linux', active: true }],
};
it('renders the creation steps and unmanaged VMs in the selected theme', async () => {
    const view = mount(Create, { props: create, global });
    expect(view.text()).toContain('Create an LXC container');
    expect(
        view.get('button[type="submit"], form button:not([type])').text(),
    ).toBe('Next');
    await view.get('form').trigger('submit');
    expect(view.text()).toContain('Memory (MiB)');
    const vm = mount(Adopt, { props: adoption, global });
    expect(vm.text()).toContain('vm1');
    await vm
        .findAll('button')
        .find((button) => button.text() === 'Adopt')!
        .trigger('click');
    expect(document.body.textContent + vm.text()).toContain('Billing system');
});
it('invalidates adoption when a VM becomes locked or a cluster changes', async () => {
    const scope = effectScope();
    const data = reactive(structuredClone(adoption));
    const api = scope.run(() => useServerAdoption(data))!;
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    api.openAdopt(data.candidates[0]);
    expect(api.dialogOpen.value).toBe(true);
    expect(api.form).not.toHaveProperty('submit');
    data.candidates = [{ ...data.candidates[0], lock: 'backup' }];
    await nextTick();
    expect(api.dialogOpen.value).toBe(false);
    api.submit();
    expect(post).not.toHaveBeenCalled();
    data.candidates = [{ ...data.candidates[0], lock: null }];
    api.openAdopt(data.candidates[0]);
    data.cluster = null;
    api.submit();
    expect(post).not.toHaveBeenCalled();
    scope.stop();
});
it('clears credentials on guest changes and blocks incomplete submissions', async () => {
    const scope = effectScope();
    const api = scope.run(() => useServerCreate(create))!;
    expect(api.form).not.toHaveProperty('post');
    api.form.root_password = 'temporary';
    api.form.app_inputs = { token: 'temporary' };
    api.lxc.value = true;
    await nextTick();
    expect(api.form.root_password).toBe('');
    expect(api.form.app_inputs).toEqual({});
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    api.step.value = api.last;
    api.submit();
    expect(post).not.toHaveBeenCalled();
    expect(api.step.value).toBe(1);
    scope.stop();
});

it('drops selected addresses when the network changes', async () => {
    const scope = effectScope();
    const pool = ref('pool');
    const addresses = ref(['192.0.2.1']);
    const data = reactive({
        location: 'region',
        networkModel: 'bridged' as 'bridged' | 'routed',
        count: 1,
        errors: {},
        pools: [
            {
                value: 'pool',
                location: 'region',
                network_model: 'bridged' as const,
                label: 'Public',
                free: 1,
                addresses: ['192.0.2.1'],
            },
        ],
    });
    const fields = scope.run(() => useServerIpv4(data, pool, addresses))!;
    expect(fields.full.value).toBe(true);
    data.networkModel = 'routed';
    await nextTick();
    expect(pool.value).toBe('');
    expect(addresses.value).toEqual([]);
    scope.stop();
});
it('submits custom resources with the selected node and optional limits', () => {
    const scope = effectScope();
    const api = scope.run(() => useServerCreate(create))!;
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    api.form.placement = 'node';
    api.form.node = 'n1';
    api.form.hostname = 'guest.example';
    for (let n = 0; n < api.last; n++) api.submit();
    expect(api.step.value).toBe(api.last);
    expect(post).not.toHaveBeenCalled();
    api.submit();
    expect(post.mock.calls[0][1]).toMatchObject({
        node: 'n1',
        placement: 'node',
        cpu_cores: 1,
        traffic_gb: null,
        package: null,
        hostname: 'guest.example',
    });
    scope.stop();
});

it('ignores an older LXC node response and submits only container settings', async () => {
    const scope = effectScope();
    const api = scope.run(() => useServerCreate(create))!;
    let resolveFirst!: (response: Response) => void;
    const first = new Promise<Response>((resolve) => {
        resolveFirst = resolve;
    });
    const read = vi
        .spyOn(globalThis, 'fetch')
        .mockReturnValueOnce(first)
        .mockResolvedValueOnce(
            Response.json([{ label: 'Debian', value: 'ct' }]),
        );
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    api.lxc.value = true;
    await nextTick();
    api.form.node = 'old';
    await nextTick();
    api.form.node = 'new';
    await flushPromises();
    expect(read.mock.calls[0][1]?.signal?.aborted).toBe(true);
    resolveFirst(Response.json([{ label: 'Previous', value: 'old' }]));
    await flushPromises();
    expect(api.lxcTemplates.value).toEqual([{ label: 'Debian', value: 'ct' }]);
    api.form.lxc_template = 'ct';
    api.form.hostname = 'ct.example';
    for (let step = 0; step <= api.last; step++) api.submit();
    expect(post.mock.calls[0][1]).toMatchObject({
        node: 'new',
        lxc_template: 'ct',
        os_template: null,
        ipv4_count: 1,
        ipv6_count: 0,
        backup_slots: 0,
        snapshot_slots: 0,
    });
    scope.stop();
});
it('adopts with the addresses in the chosen order and forgets the password', async () => {
    const scope = effectScope();
    const data = reactive({
        ...structuredClone(adoption),
        addresses: [
            { value: 1, label: '192.0.2.1', network_model: 'bridged' as const },
            { value: 2, label: '192.0.2.2', network_model: 'bridged' as const },
            {
                value: 3,
                label: '198.51.100.3',
                network_model: 'routed' as const,
            },
        ],
    });
    const api = scope.run(() => useServerAdoption(data))!;
    api.openAdopt(data.candidates[0]);
    expect(api.filteredAddresses.value.map((a) => a.value)).toEqual([1, 2]);
    api.toggleAddress(1, true);
    api.toggleAddress(2, true);
    api.makePrimary(2);
    expect(
        api.selectedAddresses.value.map((a) => [a.value, a.primary]),
    ).toEqual([
        [2, true],
        [1, false],
    ]);
    api.form.root_password = 'secret';
    api.form.network_model = 'routed';
    await nextTick();
    expect(api.form.addresses).toEqual([]);
    api.dialogOpen.value = false;
    expect(api.form.root_password).toBe('');
    scope.stop();
});
it('submits only a confirmed VM of the resource pool', () => {
    const scope = effectScope();
    const data = reactive(structuredClone(adoption));
    const api = scope.run(() => useServerAdoption(data))!;
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    // A VM the page does not list (outside the pool) is never adopted.
    api.openAdopt({ ...data.candidates[0], vmid: 101, pool: null });
    api.submit();
    expect(post).not.toHaveBeenCalled();
    api.openAdopt(data.candidates[0]);
    api.form.external_id = 'service';
    api.submit();
    expect(post.mock.calls[0][1]).toMatchObject({
        cluster: 'c',
        vmid: 100,
        external_id: 'service',
    });
    scope.stop();
});
