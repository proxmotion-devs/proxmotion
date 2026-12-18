import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import Show from '@/pages/console/Show.vue';
import type { Branding } from '@/types/ui';

const { branding } = vi.hoisted(() => ({
    branding: { value: {} as Record<string, unknown> },
}));

vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { template: '<div />' },
    Link: { template: '<a><slot /></a>' },
    router: { reload: vi.fn() },
    usePage: () => ({ props: { branding: branding.value } }),
}));

const mountConsole = (
    overrides: Partial<Branding>,
    backUrl: string | null = null,
    hostname: string | null = 'vps1.example.com',
) => {
    branding.value = {
        name: 'Example Cloud',
        color: null,
        color_foreground: null,
        logo_url: null,
        logo_dark_url: null,
        favicon_url: null,
        support_email: null,
        support_url: null,
        ...overrides,
    };

    // No console: the page shows the error and never loads noVNC.
    return mount(Show, {
        props: {
            server: { uuid: 'abc', hostname },
            console: null,
            error: 'This console link has already been used or has expired.',
            idleMinutes: 15,
            backUrl,
        },
        global: {
            mocks: {
                $t: (key: string, replace: Record<string, string> = {}) =>
                    key.replace(':email', replace.email ?? ''),
            },
        },
    });
};

describe('Console page branding', () => {
    it('shows no hostname to a visitor without a console grant', () => {
        expect(mountConsole({}).text()).toContain('vps1.example.com');

        const wrapper = mountConsole({}, null, null);
        expect(wrapper.text()).not.toContain('vps1.example.com');
        expect(wrapper.find('.font-mono').exists()).toBe(false);
    });

    it('shows the name and the support page to customers in a new tab', () => {
        const wrapper = mountConsole({
            support_email: 'help@example.com',
            support_url: 'https://help.example.com',
        });

        expect(wrapper.find('[data-test="console-brand"]').text()).toContain(
            'Example Cloud',
        );

        const button = wrapper.find('[data-test="console-support"]');
        expect(button.attributes('href')).toBe('https://help.example.com');
        expect(button.attributes('target')).toBe('_blank');
        expect(
            wrapper
                .find('[data-test="console-error-support"]')
                .attributes('href'),
        ).toBe('https://help.example.com');
    });

    it('opens the mail client for a support email', () => {
        const wrapper = mountConsole({ support_email: 'help@example.com' });

        const link = wrapper.find('[data-test="console-error-support"]');
        expect(link.attributes('href')).toBe('mailto:help@example.com');
        expect(link.attributes('target')).toBeUndefined();
        expect(link.text()).toBe('Need help? Write to help@example.com.');
    });

    it('offers no customer support to administrators', () => {
        const wrapper = mountConsole(
            { support_url: 'https://help.example.com' },
            '/admin/servers/abc',
        );

        expect(wrapper.find('[data-test="console-support"]').exists()).toBe(
            false,
        );
        expect(
            wrapper.find('[data-test="console-error-support"]').exists(),
        ).toBe(false);
    });
});

const novnc = vi.hoisted(() => ({
    urls: [] as string[],
    connections: [] as EventTarget[],
    unicodeClipboard: false,
    clipboardPasteFrom: vi.fn(),
    sendKey: vi.fn(),
}));

vi.mock('@novnc/novnc', () => ({
    default: class extends EventTarget {
        scaleViewport = false;
        background = '';
        disconnect = vi.fn();
        focus = vi.fn();
        sendKey = novnc.sendKey;
        clipboardPasteFrom = novnc.clipboardPasteFrom;
        _clipboardServerCapabilitiesFormats = novnc.unicodeClipboard
            ? { 1: true }
            : {};
        _clipboardServerCapabilitiesActions = novnc.unicodeClipboard
            ? { [1 << 27]: true }
            : {};

        constructor(_screen: HTMLElement, url: string) {
            super();
            novnc.urls.push(url);
            novnc.connections.push(this);
        }
    },
}));

const mountWithConsole = (keyboard: 'us' | 'tr-q' = 'us') => {
    branding.value = { name: 'Example Cloud' };

    return mount(Show, {
        props: {
            server: { uuid: 'abc', hostname: 'vps1.example.com' },
            console: {
                url: 'wss://panel.example.com/console-ws?ticket=a',
                password: 'p1',
                expires_at: new Date(Date.now() + 60000).toISOString(),
            },
            error: null,
            idleMinutes: 15,
            keyboard,
            backUrl: null,
        },
        global: {
            mocks: { $t: (key: string) => key },
            directives: { focus: {} },
        },
    });
};

describe('Console connection', () => {
    afterEach(() => {
        novnc.urls = [];
        novnc.connections = [];
        novnc.unicodeClipboard = false;
        novnc.sendKey.mockClear();
        novnc.clipboardPasteFrom.mockClear();
        vi.restoreAllMocks();
    });

    it('opens only the newest session when the console changes while noVNC loads', async () => {
        const wrapper = mountWithConsole();
        // A reconnect gives the page a new console before the first one is open.
        await wrapper.setProps({
            console: {
                url: 'wss://panel.example.com/console-ws?ticket=b',
                password: 'p2',
                expires_at: new Date(Date.now() + 60000).toISOString(),
            },
        });
        await flushPromises();
        await vi.dynamicImportSettled();

        expect(novnc.urls).toEqual([
            'wss://panel.example.com/console-ws?ticket=b',
        ]);
        wrapper.unmount();
    });

    it('opens nothing once the page is gone', async () => {
        mountWithConsole().unmount();
        await flushPromises();
        await vi.dynamicImportSettled();

        expect(novnc.urls).toEqual([]);
    });

    it('types pasted text using the configured guest keyboard', async () => {
        const wrapper = mountWithConsole('tr-q');
        await vi.dynamicImportSettled();
        novnc.connections[0]?.dispatchEvent(new Event('connect'));
        await flushPromises();
        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Paste text')
            ?.trigger('click');
        expect(wrapper.get('select').element.value).toBe('tr-q');
        await wrapper.get('textarea').setValue('ş');
        await wrapper.get('form').trigger('submit');
        expect(novnc.sendKey).toHaveBeenCalledWith(0x0100015f, 'Semicolon');
        wrapper.unmount();
    });

    it('preserves Unicode when the guest advertises extended clipboard support', async () => {
        novnc.unicodeClipboard = true;
        const wrapper = mountWithConsole();
        await vi.dynamicImportSettled();
        novnc.connections[0]?.dispatchEvent(new Event('connect'));
        await flushPromises();
        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Paste text')
            ?.trigger('click');
        const text = 'Türkçe 日本語 العربية 😊';
        await wrapper.get('textarea').setValue(text);
        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Send to guest clipboard')
            ?.trigger('click');
        expect(novnc.clipboardPasteFrom).toHaveBeenCalledWith(text);
        expect(novnc.sendKey).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    it('reports an unsupported clipboard without silently degrading Unicode', async () => {
        const wrapper = mountWithConsole();
        await vi.dynamicImportSettled();
        novnc.connections[0]?.dispatchEvent(new Event('connect'));
        await flushPromises();
        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Paste text')
            ?.trigger('click');
        await wrapper.get('textarea').setValue('こんにちは');
        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Send to guest clipboard')
            ?.trigger('click');
        expect(wrapper.get('[role=status]').text()).toContain(
            'does not support the Unicode VNC clipboard',
        );
        expect(wrapper.get('textarea').element.value).toBe('こんにちは');
        expect(novnc.clipboardPasteFrom).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    it('ignores a refused full screen request', async () => {
        // Handled here first, so only the page's own handler is counted below.
        const refused = Promise.reject(
            new TypeError('Permissions check failed'),
        );
        refused.catch(() => {});
        const caught = vi.spyOn(refused, 'catch');
        const request = vi.fn(() => refused);
        Object.defineProperty(HTMLElement.prototype, 'requestFullscreen', {
            value: request,
            configurable: true,
        });
        const wrapper = mountWithConsole();
        const button = wrapper
            .findAll('button')
            .find((button) => button.text() === 'Full screen');

        await button?.trigger('click');
        await flushPromises();

        expect(request).toHaveBeenCalled();

        expect(caught).toHaveBeenCalled();
        wrapper.unmount();
    });
});
