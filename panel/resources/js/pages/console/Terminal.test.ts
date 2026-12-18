import { mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { nextTick } from 'vue';
import Terminal from '@/pages/console/Terminal.vue';

const display = vi.hoisted(() => ({
    cols: 80,
    rows: 24,
    loadAddon: vi.fn(),
    open: vi.fn(),
    onData: vi.fn(),
    onResize: vi.fn(),
    focus: vi.fn(),
    write: vi.fn(),
    dispose: vi.fn(),
}));

vi.mock('@xterm/xterm', () => ({
    Terminal: function () {
        return display;
    },
}));
vi.mock('@xterm/addon-fit', () => ({
    FitAddon: class {
        fit() {}
    },
}));
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { template: '<div />' },
    Link: { template: '<a><slot /></a>' },
    router: { reload: vi.fn() },
    usePage: () => ({ props: { branding: { name: 'Proxmotion' } } }),
}));

class FakeSocket {
    static OPEN = 1;
    static current: FakeSocket;
    readyState = 0;
    send = vi.fn();
    close = vi.fn();
    onopen?: () => void;
    onmessage?: (event: { data: ArrayBuffer }) => void;
    onclose?: (event: { code: number }) => void;

    constructor() {
        FakeSocket.current = this;
    }
}

afterEach(() => {
    vi.unstubAllGlobals();
    vi.clearAllMocks();
});

it('writes terminal output, counts UTF-8 input bytes and reports a rejected connection', async () => {
    vi.stubGlobal('WebSocket', FakeSocket);
    const wrapper = mount(Terminal, {
        props: {
            server: { uuid: 'container', hostname: 'ct.example.com' },
            console: {
                url: 'ws://localhost/console-ws?ticket=panel-ticket',
                expires_at: new Date(Date.now() + 60000).toISOString(),
            },
            error: null,
            idleMinutes: 15,
            backUrl: '/admin/servers/container',
        },
        global: { mocks: { $t: (key: string) => key } },
    });
    await vi.dynamicImportSettled();
    const socket = FakeSocket.current;
    socket.readyState = FakeSocket.OPEN;
    socket.onopen?.();
    expect(socket.send).toHaveBeenCalledWith('1:80:24:');
    const [sendInput] = display.onData.mock.calls[0];
    sendInput('éş日🙂\r');
    expect(socket.send).toHaveBeenLastCalledWith('0:12:éş日🙂\r');

    const banner = new TextEncoder().encode('container login: ');
    socket.onmessage?.({ data: banner.buffer });
    expect(display.write).toHaveBeenCalledWith(banner);
    socket.onclose?.({ code: 4003 });
    await nextTick();
    expect(wrapper.get('[role="alert"]').text()).toContain(
        'The LXC terminal connection failed.',
    );
    wrapper.unmount();
    expect(display.dispose).toHaveBeenCalled();
});

it('ignores a refused full screen request', async () => {
    vi.stubGlobal('WebSocket', FakeSocket);
    // Handled here first, so only the page's own handler is counted below.
    const refused = Promise.reject(new TypeError('Permissions check failed'));
    refused.catch(() => {});
    const caught = vi.spyOn(refused, 'catch');
    const request = vi.fn(() => refused);
    Object.defineProperty(HTMLElement.prototype, 'requestFullscreen', {
        value: request,
        configurable: true,
    });
    const wrapper = mount(Terminal, {
        props: {
            server: { uuid: 'container', hostname: 'ct.example.com' },
            console: {
                url: 'ws://localhost/console-ws?ticket=panel-ticket',
                expires_at: new Date(Date.now() + 60000).toISOString(),
            },
            error: null,
            idleMinutes: 15,
            backUrl: '/admin/servers/container',
        },
        global: { mocks: { $t: (key: string) => key } },
    });

    await wrapper
        .findAll('button')
        .find((button) => button.text() === 'Full screen')
        ?.trigger('click');
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(request).toHaveBeenCalled();

    expect(caught).toHaveBeenCalled();
    wrapper.unmount();
});
