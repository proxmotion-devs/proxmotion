import { router } from '@inertiajs/vue3';
import { mount, enableAutoUnmount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { reactive, ref, toRef, type App } from 'vue';
import { installI18n } from '@/lib/i18n';
import Pools from '@/pages/admin/ip-pools/Index.vue';
import Details from '@/pages/admin/ip-pools/Show.vue';
import Providers from '@/pages/admin/dns-providers/Index.vue';
import Firewall from '@/pages/admin/firewall-rulesets/Index.vue';
import {
    useIpPoolDetails,
    useIpPoolEditor,
    useDnsProviders,
    useFirewallRulesets,
    useFirewallRuleEditor,
    networkLinks,
    networkRemoval,
    type IpPoolDetailsProps,
    type IpPool,
    type PoolAddress,
    type DnsProvider,
    type FirewallRuleset,
} from '@proxmotion/theme-sdk';
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href.url??href"><slot/></a>',
    },
    setLayoutProps: vi.fn(),
    usePage: () => ({ props: { locale: 'en' } }),
}));
const global = { plugins: [(app: App) => installI18n(app, 'en')] };
enableAutoUnmount(afterEach);
afterEach(() => vi.restoreAllMocks());
const location = { uuid: 'l1', name: 'Region' };
const pool: IpPool = {
    location,
    uuid: 'p1',
    name: 'Test pool',
    version: 4,
    network: '192.0.2.0/24',
    network_model: 'bridged',
    bridge: 'vmbr0',
    gateway: null,
    vlan_tag: null,
    nameservers: [],
    dns_provider: null,
    reverse_zone: null,
    rdns_require_forward: false,
    isolate_guests: false,
    is_active: true,
    addresses_count: 2,
    reserved_count: 0,
    assigned_count: 1,
};
const address: PoolAddress = {
    id: 1,
    address: '192.0.2.1',
    server: null,
    notes: null,
    mac_address: null,
    is_reserved: false,
    ptr: null,
    ptr_pending: false,
};
const assigned: PoolAddress = {
    ...address,
    id: 2,
    address: '192.0.2.2',
    server: { uuid: 'vm', hostname: 'guest', mac_address: null },
};
function details() {
    return reactive<IpPoolDetailsProps>({
        pool: { ...pool },
        counts: { total: 2, assigned: 1, reserved: 0 },
        addresses: {
            data: [address, assigned],
            total: 2,
            current_page: 1,
            last_page: 1,
            links: [],
        } as IpPoolDetailsProps['addresses'],
        protected: {},
        search: '',
        dnsProviders: [],
        rdns: { record_only: true, pending: 1, provider: null },
    });
}
const dns: DnsProvider = {
    name: 'DNS A',
    uuid: 'd',
    driver: 'powerdns',
    api_url: 'https://dns.example.org',
    server_id: 'localhost',
    has_api_key: true,
    ip_pools_count: 1,
};
const ruleset: FirewallRuleset = {
    uuid: 'r',
    name: 'Web',
    description: null,
    is_active: true,
    opens_remote_access: true,
    packages_count: 0,
    default_policy: 'drop',
    rules: [
        {
            action: 'accept',
            protocol: 'tcp',
            port: '22',
            source: null,
            comment: 'SSH',
        },
    ],
};
it('renders all network pages through the selected theme and searches from the first page', async () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const list = mount(Pools, {
        props: { pools: [pool], locations: [location], dnsProviders: [] },
        global,
    });
    expect(
        list.get('a[href="' + networkLinks.ipPool(pool.uuid).url + '"]').text(),
    ).toContain(pool.name);
    const v = mount(Details, { props: details(), global });
    expect(v.get('a[href="/admin/servers/vm"]').text()).toContain('guest');
    await v.get('input[type="search"]').setValue('test');
    await v.get('form').trigger('submit');
    expect(visit.mock.calls[0][0]).toMatchObject({
        url: '/admin/ip-pools/p1?search=test',
    });
    expect(
        mount(Providers, { props: { providers: [dns] }, global }).text(),
    ).toContain(dns.name);
    expect(
        mount(Firewall, { props: { rulesets: [ruleset] }, global }).text(),
    ).toContain('22/tcp');
});
it('normalizes nameservers and disallows whole-network generation after changing to IPv6', () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const open = ref(true);
    const editor = useIpPoolEditor(
        { pool: null, locations: [location], dnsProviders: [] },
        open,
    );
    editor.form.add_mode = 'network';
    editor.form.version = 6;
    expect(editor.form.add_mode).toBe('list');
    expect(editor.addModeOptions.value.map((o) => o.value)).toEqual([
        'list',
        'none',
    ]);
    editor.form.nameservers = '2001:db8::1, 2001:db8::2';
    editor.form.addresses = '2001:db8::3';
    editor.submit();
    expect(post.mock.calls[0][1]).toMatchObject({
        location: 'l1',
        version: 6,
        addresses: '2001:db8::3',
        vlan_tag: null,
        nameservers: ['2001:db8::1', '2001:db8::2'],
    });
    expect(editor.form).not.toHaveProperty('submit');
});
it('keeps the saved CIDR, location and version but allows the network model to change', () => {
    const put = vi.spyOn(router, 'put').mockImplementation(() => {});
    const editor = useIpPoolEditor(
        { pool, locations: [location], dnsProviders: [] },
        ref(true),
    );
    Object.assign(editor.form, {
        location: 'other',
        version: 6,
        network: 'other',
        network_model: 'routed',
    });
    editor.submit();
    expect(put.mock.calls[0][1]).toMatchObject({
        location: 'l1',
        version: 4,
        network: pool.network,
        network_model: 'routed',
    });
});
it('keeps selection on the current page and refuses stale or assigned deletes', () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const props = details();
    const state = useIpPoolDetails(props);
    expect(state.free.value).toBe(1);
    state.toggleOne(1, true);
    state.toggleOne(1, true);
    state.toggleOne(8, true);
    expect(state.selected.value).toEqual([1]);
    state.runBulk('reserve');
    expect(visit.mock.calls[0][1]?.data).toEqual({
        action: 'reserve',
        ids: [1],
    });
    props.addresses.data = [assigned];
    expect(state.selected.value).toEqual([]);
    state.runBulk('delete');
    const done = vi.fn();
    state.removeAddress(address, done);
    state.removeAddress(assigned, done);
    expect(done).toHaveBeenCalledTimes(2);
    expect(visit).toHaveBeenCalledOnce();
});
it('submits address lists to distinct actions, keeps validation feedback and sends only editable address fields', () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const patch = vi.spyOn(router, 'patch').mockImplementation(() => {});
    const state = useIpPoolDetails(details());
    state.openAdd();
    state.addForm.addresses = 'bad';
    state.submitAdd();
    post.mock.calls[0][2]?.onError?.({ addresses: 'Invalid' });
    expect(state.addForm.errors.addresses).toBe('Invalid');
    expect(state.addOpen.value).toBe(true);
    state.openKeep();
    state.keepForm.addresses = address.address;
    state.submitKeep();
    expect(post.mock.calls.map((c) => c[0])).toEqual([
        '/admin/ip-pools/p1/addresses',
        '/admin/ip-pools/p1/addresses/keep-only',
    ]);
    state.editAddress(address);
    state.addressForm.is_reserved = true;
    state.submitAddress();
    expect(patch.mock.calls[0][1]).toEqual({
        is_reserved: true,
        notes: '',
        mac_address: '',
    });
});
it('restricts CSV and manual acknowledgement to record-only pools with pending records for acknowledgement', () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const props = details();
    const state = useIpPoolDetails(props);
    expect(state.exportHref.value).toContain('/admin/ip-pools/p1/');
    state.markApplied();
    props.rdns.pending = 0;
    state.markApplied();
    props.rdns.record_only = false;
    props.rdns.pending = 1;
    state.markApplied();
    expect(state.exportHref.value).toBeNull();
    expect(visit).toHaveBeenCalledOnce();
});
it('never restores a provider secret and drops credentials on a driver switch', () => {
    const put = vi.spyOn(router, 'put').mockImplementation(() => {});
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const state = useDnsProviders();
    state.openForm(dns);
    expect(state.form.api_key).toBe('');
    state.form.api_key = 'unsaved';
    state.dialogOpen.value = false;
    expect(state.form.api_key).toBe('');
    state.openForm(dns);
    state.form.api_key = 'draft';
    state.form.driver = 'none';
    expect(state.form.api_key).toBe('');
    state.submit();
    expect(put.mock.calls[0][1]).toEqual({ name: dns.name, driver: 'none' });
    state.runTest({ ...dns, driver: 'none' });
    expect(visit).not.toHaveBeenCalled();
    state.runTest(dns);
    expect(visit).toHaveBeenCalledOnce();
});
it('submits only Cloudflare credentials and clears the token on driver change', () => {
    const put = vi.spyOn(router, 'put').mockImplementation(() => {});
    const state = useDnsProviders();
    state.openForm({
        ...dns,
        driver: 'cloudflare',
        has_api_token: true,
        default_ttl: 300,
    });
    expect(state.form.api_token).toBe('');
    state.form.api_token = 'scoped-token';
    state.form.default_ttl = 600;
    state.submit();
    expect(put.mock.calls[0][1]).toEqual({
        name: dns.name,
        driver: 'cloudflare',
        api_token: 'scoped-token',
        default_ttl: 600,
    });
    state.form.driver = 'powerdns';
    expect(state.form.api_token).toBe('');
});
it('preserves rule order, row validation, protocol constraints and the original draft', () => {
    const put = vi.spyOn(router, 'put').mockImplementation(() => {});
    const state = useFirewallRulesets();
    state.openForm(ruleset);
    const editor = useFirewallRuleEditor(toRef(state.form, 'rules'), {
        max: 2,
        get errors() {
            return state.form.errors;
        },
    });
    editor.add();
    editor.add();
    expect(state.form.rules).toHaveLength(2);
    editor.update(1, { protocol: 'icmp', port: '80' });
    editor.move(1, -1);
    expect(state.form.rules[0].port).toBeNull();
    editor.remove(1);
    expect(state.opensRemoteAccess.value).toBe(false);
    state.submit();
    expect(put.mock.calls[0][1]).toMatchObject({
        rules: [{ protocol: 'icmp', port: null }],
    });
    put.mock.calls[0][2]?.onError?.({ 'rules.0.source': 'Bad source' });
    expect(editor.rowErrors(0)).toEqual(['Bad source']);
    expect(ruleset.rules[0].port).toBe('22');
});
it('dispatches bounded deletion requests for server-side dependency checks', () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    for (const action of [
        networkRemoval.pool,
        networkRemoval.provider,
        networkRemoval.ruleset,
    ])
        action('abc', vi.fn());
    expect(visit.mock.calls.map((c) => c[0])).toEqual(
        ['ip-pools', 'dns-providers', 'firewall-rulesets'].map((key) => ({
            url: '/admin/' + key + '/abc',
            method: 'delete',
        })),
    );
});
