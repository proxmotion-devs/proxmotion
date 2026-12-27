import ClusterPage from '@/pages/admin/clusters/Show.vue';
import NodePage from '@/pages/admin/nodes/Show.vue';
import type { NodeDetailsProps } from '@proxmotion/theme-sdk';
import { router } from '@inertiajs/vue3';
import { mount, enableAutoUnmount } from '@vue/test-utils';
import { it, expect, afterEach, vi } from 'vite-plus/test';
import { reactive, ref, nextTick, type App } from 'vue';
import { installI18n } from '@/lib/i18n';
import {
    useClusterEditor,
    useIncomingMoves,
    useClusterDetails,
    useNodeEvacuation,
    usePlacementGroups,
    useDriftActions,
    infrastructureRemoval,
    screenLinks,
    type Cluster,
    type InfrastructureNode,
    type ClusterDetailsProps,
    type Drift,
    type PlacementGroupsProps,
    type NodeEvacuationProps,
} from '@proxmotion/theme-sdk';
import ClusterList from '@/pages/admin/clusters/Index.vue';
import Drifts from '@/pages/admin/drifts/Index.vue';
import Groups from '@/pages/admin/placement-groups/Index.vue';

vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href.url??href"><slot/></a>',
    },
    setLayoutProps: vi.fn(),
    usePage: () => ({ props: { locale: 'en' } }),
    usePoll: () => ({ start: vi.fn(), stop: vi.fn() }),
}));
const global = { plugins: [(app: App) => installI18n(app, 'en')] };
enableAutoUnmount(afterEach);
afterEach(() => vi.restoreAllMocks());
const location = { uuid: 'west', name: 'West' };
const cluster = {
    uuid: 'c1',
    name: 'Example',
    location,
    hosts: ['a', 'b'],
    token_id: 'admin',
    incoming_token_id: 'move',
    is_active: true,
    verify_tls: true,
    port: 8006,
} as Cluster;

it('renders the selected cluster list and follows the public detail destination', () => {
    const v = mount(ClusterList, {
        props: {
            locations: [location],
            clusters: [{ ...cluster, last_synced_at: null }],
        },
        global,
    });
    expect(
        v.find('a[href="' + screenLinks.showCluster('c1').url + '"]').exists(),
    ).toBe(true);
});
it('sends normalized hosts, isolates both credentials and exposes no request client', () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const visible = ref(false);
    const editor = useClusterEditor(
        { cluster: null, locations: [location] },
        visible,
    );
    visible.value = true;
    expect(editor.form.location).toBe('west');
    expect(editor.form).not.toHaveProperty('submit');
    editor.form.hosts = 'one,  two\nthree';
    editor.form.token_secret = 'draft';
    editor.submit();
    expect(post.mock.calls[0][1]).toMatchObject({
        location: 'west',
        hosts: ['one', 'two', 'three'],
        token_secret: 'draft',
    });
    visible.value = false;
    expect(editor.form.token_secret).toBe('');
    const incoming = useIncomingMoves({ cluster, permissionCheck: null });
    incoming.openDialog();
    expect(incoming.form.incoming_token_secret).toBe('');
    incoming.form.incoming_token_secret = 'other';
    incoming.open.value = false;
    expect(incoming.form.incoming_token_secret).toBe('');
});
it('refuses removal of online nodes and dispatches only named deletes', () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const done = vi.fn();
    infrastructureRemoval.node(
        { status: 'online', uuid: 'n1' } as InfrastructureNode,
        done,
    );
    expect(done).toHaveBeenCalledOnce();
    expect(visit).not.toHaveBeenCalled();
    infrastructureRemoval.node(
        { status: 'unknown', uuid: 'n1' } as InfrastructureNode,
        done,
    );
    infrastructureRemoval.node(
        { status: 'offline', uuid: 'n2' } as InfrastructureNode,
        done,
    );
    infrastructureRemoval.location('west', done);
    infrastructureRemoval.cluster('c1', done);
    infrastructureRemoval.group('g1', done);
    expect(visit.mock.calls.map(([action]) => action)).toEqual(
        [
            'nodes/n1',
            'nodes/n2',
            'locations/west',
            'clusters/c1',
            'placement-groups/g1',
        ].map((path) => ({ method: 'delete', url: '/admin/' + path })),
    );
});
it('mounts the selected detail views with empty live data and disposes updates', () => {
    const common = {
        live: { nodes: [], collected_at: null, errors: [] },
        history: [],
        range: 'hour',
        refreshSeconds: 60,
        thresholds: {},
        storageThresholds: { warning: 80, critical: 95 },
    };
    const group = mount(ClusterPage, {
        props: {
            ...common,
            cluster: { ...cluster, ceph_checks: [], last_synced_at: null },
            ha: null,
            haSyncError: null,
            diskTemperature: { warning: 40, critical: 60 },
            locations: [location],
            nodes: [],
            templates: [],
            templateCopies: [],
            permissionCheck: null,
            incomingPermissionCheck: null,
        } as unknown as ClusterDetailsProps,
        global,
    });
    expect(group.text()).toContain(cluster.name);
    group.unmount();
    const detail = mount(NodePage, {
        props: {
            ...common,
            node: {
                uuid: 'n1',
                name: 'Source',
                status: 'online',
                cluster,
                location,
                is_maintenance: false,
            },
            servers: { active: 0, total: 0, error: 0 },
            recentTasks: [],
            disks: [],
            storages: [],
            evacuation: { servers: [], targets: [] },
        } as unknown as NodeDetailsProps,
        global,
    });
    expect(detail.get('a[href="/admin/clusters/c1"]').text()).toContain(
        cluster.name,
    );
    // Nothing to move off an empty node.
    expect(detail.text()).not.toContain('Move all servers off this node');
    detail.unmount();
});
it('restricts template copies to compatible targets and rejects unavailable storage', async () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const props = {
        cluster,
        refreshSeconds: 0,
        templateCopies: [],
        nodes: [
            { uuid: 'n1', status: 'online', storages: [] },
            {
                uuid: 'n2',
                status: 'online',
                storages: [
                    {
                        name: 'fast',
                        supports_vm_disks: true,
                        is_available: false,
                    },
                    { name: 'other' },
                ],
            },
        ],
    } as unknown as ClusterDetailsProps;
    let details!: ReturnType<typeof useClusterDetails>;
    mount({
        setup() {
            details = useClusterDetails(props);
            return () => null;
        },
    });
    details.openCopy({
        id: 1,
        vmid: 100,
        node: 'source',
        node_uuid: 'n1',
        name: 'test',
        copy_storages: ['n2/fast'],
    });
    expect(details.copyNodeOptions.value.map((n) => n.value)).toEqual(['n2']);
    details.copyForm.node = 'n2';
    await nextTick();
    expect(details.copyForm.storage).toBe('fast');
    expect(details.canCopy.value).toBe(true);
    details.copyForm.storage = 'other';
    expect(details.canCopy.value).toBe(false);
    details.toggleStorage(props.nodes[1].storages[0], true);
    expect(visit).not.toHaveBeenCalled();
    details.checkPermissions();
    expect(visit.mock.calls[0][0]).toMatchObject({
        url: '/admin/clusters/c1/permissions',
    });
});
it('requires routing confirmation and an online destination and preserves per-server refusals', () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const vm = {
        uuid: 'vm',
        hostname: 'one',
        vmid: 1,
        status: 'active',
        power: null,
        routed: true,
        refusal: null,
    };
    const props = reactive<NodeEvacuationProps>({
        node: { name: 'Source', uuid: 'a', is_maintenance: false },
        servers: [vm, { ...vm, uuid: 'blocked', refusal: 'Busy' }],
        targets: [
            {
                value: 'b',
                label: 'B',
                maintenance: false,
                online: true,
                storages: [],
            },
        ],
    });
    const move = useNodeEvacuation(props);
    move.start();
    move.toggle('blocked', true);
    expect(move.form.servers).toEqual(['vm']);
    move.submit();
    expect(post).not.toHaveBeenCalled();
    move.form.routed_confirmed = true;
    move.form.target_node = null;
    expect(move.form.routed_confirmed).toBe(false);
    move.form.target_node = 'b';
    move.form.routed_confirmed = true;
    props.targets[0].online = false;
    expect(move.canSubmit.value).toBe(false);
    props.targets[0].online = true;
    move.submit();
    expect(post).toHaveBeenCalledWith(
        '/admin/nodes/a/evacuate',
        expect.objectContaining({
            target_node: 'b',
            servers: ['vm'],
            maintenance: true,
            routed_confirmed: true,
        }),
        expect.any(Object),
    );
    const result = { uuid: 'vm', hostname: 'one', move: null, reason: 'Busy' };
    post.mock.calls[0][2]?.onSuccess?.({
        flash: { evacuation: [result] },
    } as never);
    expect(move.results.value).toEqual([result]);
});
it('drops stale group members and their storages when the location changes', async () => {
    const props: PlacementGroupsProps = {
        groups: [],
        locations: [{ value: 'west', label: 'West' }],
        nodes: [
            {
                id: 1,
                name: 'one',
                cluster: 'dc',
                location: 'west',
                maintenance: false,
                storages: [
                    {
                        id: 5,
                        name: 'fast',
                        type: 'dir',
                        use_for_servers: true,
                        free_mib: 32,
                    },
                ],
            },
        ],
    };
    const v = mount(Groups, { props, global });
    expect(v.find('button').exists()).toBe(true);
    const g = usePlacementGroups(props);
    g.openForm(null);
    g.form.node_ids = [1];
    g.form.storage_ids = [5];
    await nextTick();
    expect(g.chosenNodes.value).toHaveLength(1);
    g.form.location = 'east';
    await nextTick();
    expect(g.form.node_ids).toEqual([]);
    expect(g.form.storage_ids).toEqual([]);
});
it('limits drift actions to current rows and handles ignored rows separately', () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const row = {
        uuid: 'd1',
        type: 'missing_vm',
        vmid: 400,
        cluster,
        first_seen_at: '2026-01-01',
        server: null,
    } as unknown as Drift;
    const props = reactive({ drifts: [row], ignored: false });
    const actions = useDriftActions(props);
    expect(actions.choices(row)).toEqual(['error', 'dismiss']);
    actions.resolve(row, 'accept');
    expect(visit).not.toHaveBeenCalled();
    props.ignored = true;
    expect(actions.choices(row)).toEqual(['restore']);
    actions.resolve(row, 'restore');
    expect(visit).toHaveBeenCalledOnce();
    props.drifts = [];
    actions.resolve(row, 'restore');
    expect(visit).toHaveBeenCalledOnce();
    const v = mount(Drifts, {
        props: {
            drifts: {
                data: [row],
                total: 1,
                current_page: 1,
                last_page: 1,
                links: [],
            } as never,
            ignored: [],
        },
        global,
    });
    expect(v.text()).toContain('Mark server as failed');
});
