import { router } from '@inertiajs/vue3';
import { mount, enableAutoUnmount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { reactive, h, nextTick } from 'vue';
import {
    useServerResources,
    useServerAddresses,
    useServerRdns,
    useServerHostname,
    useServerSshKeys,
    useServerFirewall,
    useReapplyAddresses,
    useRemoveAddress,
    useServerAntiSpoofing,
    type ResourceValues,
} from '@proxmotion/theme-sdk';

enableAutoUnmount(afterEach);
afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});
function setup<T>(create: () => T) {
    let state!: T;
    mount({
        setup() {
            state = create();
            return () => h('div');
        },
    });
    return state;
}
const values: ResourceValues = {
    cpu_cores: 1,
    memory_mib: 1024,
    disk_gib: 20,
    ipv4_count: 1,
    ipv6_count: 0,
    port_speed_mbps: null,
    traffic_gb: null,
    cpu_limit: null,
    cpu_units: null,
    disk_mb_s: null,
    disk_iops: null,
    snapshot_slots: 0,
    backup_slots: 0,
};
it('copies a package, keeps overrides and blocks stale edits', () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const props = reactive({
        server: 'a',
        disabled: false,
        options: {
            current: { ...values, package: '' },
            packages: [
                {
                    ...values,
                    value: 'small',
                    label: 'Small',
                    disk_gib: 10,
                    cpu_cores: 2,
                },
            ],
        },
    });
    const c = setup(() => useServerResources(props));
    c.openDialog();
    c.choosePackage('small');
    c.form.traffic_gb = 5;
    expect(c.smallerDisk.value).toBe(true);
    props.disabled = true;
    c.submit();
    expect(post).not.toHaveBeenCalled();
    props.disabled = false;
    c.submit();
    expect(post.mock.calls[0][1]).toMatchObject({
        package: 'small',
        cpu_cores: 2,
        traffic_gb: 5,
        cpu_limit: null,
    });
    props.server = 'b';
    c.submit();
    expect(post).toHaveBeenCalledOnce();
});
it('keeps IPv6 selection and the IPv4 primary separate', () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const c = setup(() =>
        useServerAddresses({
            server: 'a',
            addresses: [
                {
                    address: '192.0.2.1',
                    primary: true,
                    version: 4,
                    ptr: null,
                    ptr_pending: false,
                    pool: { uuid: 'v4', name: 'public' },
                },
            ],
            pools: [
                {
                    value: 'v6',
                    version: 6,
                    label: 'IPv6',
                    free: null,
                    addresses: [],
                },
            ],
        }),
    );
    c.openDialog();
    c.addRow();
    c.primary.value[6] = 'row:' + c.rows.value[0].id;
    c.submit();
    expect(post.mock.calls[0][1]).toMatchObject({
        add: [{ ip_version: 6, primary: true }],
        primary_ipv4: null,
    });
});
it('scopes hostname, PTR, removal and network confirmations to their target', () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const target = reactive({
        server: 'a',
        address: '192.0.2.1',
        ptr: 'old.example.org',
        disabled: false,
    });
    const c = setup(() => useServerRdns(target));
    c.openDialog();
    expect(c.form.hostname).toBe(target.ptr);
    c.form.hostname = '';
    c.submit();
    expect(post.mock.calls[0][1]).toMatchObject({
        address: target.address,
        hostname: '',
    });
    const remove = setup(() => useRemoveAddress(target));
    target.address = '192.0.2.2';
    remove.confirm();
    c.submit();
    expect(post).toHaveBeenCalledOnce();
    const host = setup(() =>
        useServerHostname({ server: 'a', hostname: 'one', platform: 'linux' }),
    );
    host.openDialog();
    host.form.hostname = 'two';
    host.submit();
    expect(post.mock.calls[1][1]).toMatchObject({
        hostname: 'two',
        reboot: false,
    });
    const apply = setup(() => useReapplyAddresses(target));
    apply.confirm();
    apply.confirm();
    expect(visit).toHaveBeenCalledOnce();
    const finish = vi.fn();
    setup(() => useServerAntiSpoofing({ server: 'a', addresses: [] })).submit(
        finish,
    );
    expect(finish).toHaveBeenCalledOnce();
    expect(visit).toHaveBeenCalledOnce();
});
it('guards both firewall operations and applies the selected mode', async () => {
    const put = vi.spyOn(router, 'put').mockImplementation(() => {});
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const props = reactive({
        server: 'a',
        disabled: true,
        firewall: {
            default_policy: 'accept' as const,
            rules: [],
            app_rules: [],
            rulesets: [{ value: 'set', label: 'Default' }],
        },
    });
    const c = setup(() => useServerFirewall(props));
    c.form.default_policy = 'drop';
    c.rulesetForm.mode = 'append';
    await nextTick();
    c.save();
    c.applyRuleset();
    expect(put).not.toHaveBeenCalled();
    expect(post).not.toHaveBeenCalled();
    props.disabled = false;
    c.save();
    c.applyRuleset();
    expect(put.mock.calls[0][1]).toMatchObject({ default_policy: 'drop' });
    expect(post.mock.calls[0][1]).toMatchObject({
        ruleset: 'set',
        mode: 'append',
    });
});
it('discards a delayed SSH scan after switching guests', async () => {
    const target = reactive({ server: 'a', sshKeys: { keys: [], max: 5 } });
    const c = setup(() => useServerSshKeys(target));
    let resolve!: (value: Response) => void;
    vi.stubGlobal(
        'fetch',
        () =>
            new Promise<Response>((done) => {
                resolve = done;
            }),
    );
    const read = c.readFromServer();
    target.server = 'b';
    resolve(Response.json({ keys: [], missing: ['old'], unsupported: 0 }));
    await read;
    expect(c.reading.value).toBe(false);
    expect(c.found.value).toBeNull();
});
