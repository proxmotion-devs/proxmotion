import { mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { reactive } from 'vue';
import { useContainerDetails, type Props } from './ShowContainer';

const { submit } = vi.hoisted(() => ({ submit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({
    router: { reload: vi.fn(), visit: vi.fn(), on: vi.fn(() => vi.fn()) },
    setLayoutProps: vi.fn(),
    usePage: () => ({ url: '/admin/servers/demo', props: { locale: 'en' } }),
    useHttp: () => ({ submit }),
    usePoll: vi.fn(() => ({ start: vi.fn(), stop: vi.fn() })),
}));
afterEach(() => vi.clearAllMocks());

const server = (uuid: string) => ({
    uuid,
    hostname: `${uuid}.example.com`,
    busy: false,
});

function mountScreen(props: { server: unknown; tasks: unknown[] }) {
    let screen!: ReturnType<typeof useContainerDetails>;
    const view = mount({
        setup() {
            screen = useContainerDetails(props as unknown as Props);
            return () => null;
        },
    });
    return { view, screen: () => screen };
}

it('discards a late password once the page shows another container', async () => {
    const props = reactive({ server: server('one'), tasks: [] as unknown[] });
    const { view, screen } = mountScreen(props);
    submit.mockResolvedValueOnce({ password: 'previous' });
    const pending = screen().revealPassword();
    props.server = server('two');
    await pending;
    expect(screen().revealedPassword.value).toBeNull();
    view.unmount();
});

it('hides a shown password on a target change, a reinstall and unmount', async () => {
    const props = reactive({ server: server('one'), tasks: [] as unknown[] });
    const { view, screen } = mountScreen(props);
    submit.mockResolvedValue({ password: 'secret' });

    await screen().revealPassword();
    expect(screen().revealedPassword.value).toBe('secret');
    props.server = server('two');
    expect(screen().revealedPassword.value).toBeNull();

    await screen().revealPassword();
    props.tasks = [{ uuid: 't', type: 'reinstall', status: 'queued' }];
    expect(screen().revealedPassword.value).toBeNull();

    await screen().revealPassword();
    const revealed = screen().revealedPassword;
    view.unmount();
    expect(revealed.value).toBeNull();
});
