import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import GuestScriptRuns from '@/components/admin/GuestScriptRuns.vue';
import type { GuestScriptRun } from '@/types/admin';

vi.mock('@inertiajs/vue3', () => ({
    Link: { template: '<a><slot /></a>' },
    usePage: () => ({ props: { locale: 'en' } }),
}));

const passThrough = { template: '<div><slot /></div>' };

const run = (uuid: string): GuestScriptRun => ({
    uuid,
    server: `${uuid}.example.com`,
    server_uuid: `server-${uuid}`,
    script_name: null,
    source: 'default',
    trace: false,
    kind: 'operation',
    status: 'succeeded',
    exit_code: 0,
    message: null,
    started_at: '2026-12-01T10:00:00Z',
    finished_at: '2026-12-01T10:00:05Z',
});

const answer = (uuid: string) =>
    new Response(
        JSON.stringify({
            ...run(uuid),
            script: 'echo',
            inputs: {},
            stdout: `printed by ${uuid}`,
            stderr: null,
            output_truncated: false,
            output_kept: true,
        }),
    );

afterEach(() => vi.unstubAllGlobals());

it('never shows an older answer once another run was opened', async () => {
    let answerFirst: (response: Response) => void = () => {};
    vi.stubGlobal(
        'fetch',
        vi
            .fn()
            .mockReturnValueOnce(
                new Promise<Response>((resolve) => (answerFirst = resolve)),
            )
            .mockResolvedValueOnce(answer('second')),
    );
    const wrapper = mount(GuestScriptRuns, {
        props: { runs: [run('first'), run('second')] },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                Dialog: passThrough,
                DialogContent: passThrough,
                DialogHeader: passThrough,
                DialogTitle: passThrough,
                DialogDescription: passThrough,
            },
        },
    });
    const buttons = wrapper
        .findAll('button')
        .filter((button) => button.text() === 'Details');

    await buttons[0].trigger('click');
    await buttons[1].trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-test="guest-script-stdout"]').text()).toBe(
        'printed by second',
    );

    answerFirst(answer('first'));
    await flushPromises();
    expect(wrapper.get('[data-test="guest-script-stdout"]').text()).toBe(
        'printed by second',
    );
});
