import { mount, enableAutoUnmount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { nextTick } from 'vue';
import Kvm from '../../themes/compass/pages/console/Show.vue';
import Lxc from '../../themes/compass/pages/console/Terminal.vue';
import { router } from '@inertiajs/vue3';

const mocks = vi.hoisted(() => ({
    rfb: vi.fn(),
    xterm: vi.fn(),
    dispose: vi.fn(),
    write: vi.fn(),
    fit: vi.fn(),
    disconnected: vi.fn(),
    credentials: vi.fn(),
}));
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: { template: '<a><slot/></a>' },
    usePage: () => ({
        props: {
            branding: { name: 'Example', support_email: 'help@example.test' },
        },
    }),
}));
class Client extends EventTarget {
    disconnect = mocks.disconnected;
    sendCredentials = mocks.credentials;
    focus = vi.fn();
    constructor() {
        super();
        mocks.rfb(this);
    }
}
vi.mock('@novnc/novnc', () => ({ default: Client }));
vi.mock('@xterm/xterm', () => ({
    Terminal: class {
        constructor() {
            mocks.xterm();
        }
        open() {}
        loadAddon() {}
        onData() {}
        onResize() {}
        focus() {}
        dispose = mocks.dispose;
        write = mocks.write;
    },
}));
vi.mock('@xterm/addon-fit', () => ({
    FitAddon: class {
        fit = mocks.fit;
    },
}));
class Socket {
    static OPEN = 1;
    static instances: Socket[] = [];
    readyState = 1;
    send = vi.fn();
    close = vi.fn();
    onclose?: (event: { code: number }) => void;
    onopen?: () => void;
    onmessage?: (event: { data: string }) => void;
    constructor() {
        Socket.instances.push(this);
    }
}
enableAutoUnmount(afterEach);
afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.clearAllMocks();
    vi.unstubAllGlobals();
    Socket.instances = [];
});
const global = { mocks: { $t: (key: string) => key } };
const server = { uuid: 'a', hostname: 'host' };
const common = { server, error: null, idleMinutes: 1 };
function grant(id = 'first', ms = 120000) {
    return {
        url: 'wss://example.test/' + id,
        password: 'temporary',
        expires_at: new Date(Date.now() + ms).toISOString(),
    };
}
it('rejects null and expired grants and keeps customer support separate from staff navigation', async () => {
    vi.stubGlobal('WebSocket', Socket);
    const view = mount(Kvm, {
        props: {
            ...common,
            server: { uuid: 'a', hostname: null },
            backUrl: null,
            console: null,
        },
        global,
    });
    expect(view.text()).not.toContain('Back');
    expect(view.get('a').attributes('href')).toBe('mailto:help@example.test');
    const terminal = mount(Lxc, {
        props: { ...common, console: null, backUrl: '/back' },
        global,
    });
    await view.setProps({ console: grant('expired', -1) });
    await terminal.setProps({ console: grant('expired', -1) });
    await vi.dynamicImportSettled();
    expect(view.text()).toContain('Not connected');
    expect(terminal.text()).toContain('Not connected');
    expect(mocks.rfb).not.toHaveBeenCalled();
    expect(mocks.xterm).not.toHaveBeenCalled();
    expect(Socket.instances).toHaveLength(0);
});
it('drops stale KVM callbacks, credentials and paste drafts on a target change', async () => {
    const view = mount(Kvm, {
        props: { ...common, console: grant(), backUrl: null },
        global,
    });
    await vi.dynamicImportSettled();
    const old: Client = mocks.rfb.mock.calls[0][0];
    old.dispatchEvent(new Event('connect'));
    await nextTick();
    await view
        .findAll('button')
        .find((b) => b.text() === 'Paste text')!
        .trigger('click');
    await view.get('textarea').setValue('private');
    await view.setProps({ server: { uuid: 'b', hostname: null } });
    expect(mocks.disconnected).toHaveBeenCalledOnce();
    expect(mocks.rfb).toHaveBeenCalledOnce();
    await view.setProps({ console: grant('second') });
    await vi.dynamicImportSettled();
    old.dispatchEvent(new Event('connect'));
    old.dispatchEvent(new Event('credentialsrequired'));
    await nextTick();
    expect(mocks.credentials).not.toHaveBeenCalled();
    expect(view.text()).toContain('Connecting');
    expect(view.find('textarea').exists()).toBe(false);
    view.unmount();
    expect(mocks.disconnected).toHaveBeenCalledTimes(2);
});
it('disposes a recovery terminal, ignores old output and never replays a ticket', async () => {
    vi.stubGlobal('WebSocket', Socket);
    const view = mount(Lxc, {
        props: {
            ...common,
            backUrl: '/back',
            console: grant(),
            recovery: true,
        },
        global,
    });
    await vi.dynamicImportSettled();
    const first = Socket.instances[0];
    first.onopen?.();
    await nextTick();
    expect(view.text()).toContain('Run passwd');
    await view.setProps({ recovery: false });
    first.onmessage?.({ data: 'old' });
    expect(first.close).toHaveBeenCalledOnce();
    expect(mocks.dispose).toHaveBeenCalledOnce();
    expect(mocks.write).not.toHaveBeenCalled();
    await view.setProps({ console: grant('new') });
    await vi.dynamicImportSettled();
    expect(Socket.instances).toHaveLength(2);
    view.unmount();
    expect(Socket.instances[1].close).toHaveBeenCalledOnce();
    expect(mocks.dispose).toHaveBeenCalledTimes(2);
});
it('closes a live session at its deadline and coalesces reconnect requests', async () => {
    vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] });
    const view = mount(Kvm, {
        props: { ...common, console: grant('short', 500), backUrl: null },
        global,
    });
    await vi.dynamicImportSettled();
    mocks.rfb.mock.calls[0][0].dispatchEvent(new Event('connect'));
    vi.advanceTimersByTime(500);
    await nextTick();
    expect(mocks.disconnected).toHaveBeenCalledOnce();
    expect(view.text()).toContain('Disconnected');
    const reload = vi.spyOn(router, 'reload').mockImplementation(() => {});
    const reconnect = view
        .findAll('button')
        .find((b) => b.text() === 'Reconnect')!;
    await reconnect.trigger('click');
    await reconnect.trigger('click');
    expect(reload).toHaveBeenCalledOnce();
    expect(reload.mock.calls[0][0]?.only).toEqual(['console', 'error']);
});
it('ends an idle terminal even when the proxy is receiving keepalives', async () => {
    vi.stubGlobal('WebSocket', Socket);
    vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'] });
    const view = mount(Lxc, {
        props: { ...common, backUrl: '/back', console: grant() },
        global,
    });
    await vi.dynamicImportSettled();
    const client = Socket.instances[0];
    client.onopen?.();
    vi.advanceTimersByTime(60000);
    await nextTick();
    expect(client.send).toHaveBeenCalledWith('2');
    expect(client.close).toHaveBeenCalledOnce();
    expect(view.text()).toContain('Disconnected after inactivity');
});

it('cancels a terminal that leaves while its renderer is loading', async () => {
    vi.stubGlobal('WebSocket', Socket);
    const wrapper = mount(Lxc, {
        props: { ...common, console: grant(), backUrl: '/back' },
        global,
    });
    wrapper.unmount();
    await vi.dynamicImportSettled();
    expect(Socket.instances).toHaveLength(0);
    expect(mocks.xterm).not.toHaveBeenCalled();
});
it('disposes a terminal even when the websocket handshake fails', async () => {
    vi.stubGlobal('WebSocket', Socket);
    const wrapper = mount(Lxc, {
        props: { ...common, console: grant(), backUrl: '/back' },
        global,
    });
    await vi.dynamicImportSettled();
    Socket.instances[0].onclose?.({ code: 4003 });
    await nextTick();
    expect(wrapper.get('[role="alert"]').text()).toContain(
        'The LXC terminal connection failed.',
    );
    expect(mocks.dispose).toHaveBeenCalledOnce();
    wrapper.unmount();
    expect(mocks.dispose).toHaveBeenCalledOnce();
});
