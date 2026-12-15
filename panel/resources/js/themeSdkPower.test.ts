import { mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { reactive } from 'vue';
import {
    useServerPower,
    type PowerTarget,
    type ServerPower,
} from '@proxmotion/theme-sdk';

const visit = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));

function header(power: PowerTarget['power'] = 'running') {
    const target = reactive<PowerTarget>({
        server: { uuid: 'one', hostname: 'web.example', status: 'active' },
        power,
        busy: false,
        vm: 'present',
    });
    visit.mockImplementation((_, options) => options.onStart());
    let controller!: ServerPower;
    const view = mount({
        setup() {
            controller = useServerPower(() => target);
            return controller;
        },
        template: `<section>
            <button v-for="item in available" :key="item.value" :data-action="item.value" @click="choose(item.value)">{{item.label}}</button>
            <div v-if="pending" role="dialog">
                {{ pending.hostname }} {{ pending.description }}
                <button data-confirm @click="confirm">Confirm</button>
                <button data-cancel @click="cancel">Cancel</button>
            </div>
            <p v-if="error" role="alert">{{error}}</p>
        </section>`,
    });
    return { target, controller, view };
}
afterEach(() => vi.clearAllMocks());

it.each(['shutdown', 'reboot', 'stop'] as const)(
    'binds %s to the named server until explicit confirmation',
    async (action) => {
        const { view, controller } = header();
        const button = view.get('[data-action="' + action + '"]');
        await button.trigger('click');
        expect(view.get('[role=dialog]').text()).toContain('web.example');
        expect(controller.pending.value?.uuid).toBe('one');
        expect(controller.pending.value?.description).toBeTruthy();
        await view.get('[data-cancel]').trigger('click');
        controller.confirm();
        expect(visit).not.toHaveBeenCalled();
        await button.trigger('click');
        await view.get('[data-confirm]').trigger('click');
        controller.confirm();
        controller.cancel();
        controller.choose(action);
        expect(visit).toHaveBeenCalledOnce();
        expect(visit.mock.calls[0][0]).toEqual({
            url: '/admin/servers/one/power/' + action,
            method: 'post',
        });
        expect(controller.submitting.value).toBe(action);
        visit.mock.calls[0][1].onFinish();
        expect(controller.processing.value).toBe(false);
        view.unmount();
    },
);

it('invalidates choices when identity or eligibility changes even before rendering', () => {
    const { target, controller, view } = header();
    const { choose, confirm, pending } = controller;
    choose('stop');
    target.server = { ...target.server, uuid: 'two' };
    confirm();
    expect(pending.value).toBeNull();
    choose('shutdown');
    target.power = 'stopped';
    confirm();
    expect(pending.value).toBeNull();
    target.power = 'running';
    choose('reboot');
    target.busy = true;
    target.busy = false;
    confirm();
    target.vm = 'missing';
    choose('stop');
    confirm();
    target.vm = 'present';
    target.server.status = 'suspended';
    choose('reboot');
    confirm();
    expect(visit).not.toHaveBeenCalled();
    view.unmount();
});

it('keeps all choices for an unknown state and ignores stale responses', () => {
    const { target, controller, view } = header(null);
    for (const state of [undefined, null, 'paused']) {
        target.power = state;
        expect(controller.available.value.map((item) => item.value)).toEqual([
            'start',
            'shutdown',
            'reboot',
            'stop',
        ]);
    }
    controller.choose('start');
    controller.choose('start');
    expect(visit).toHaveBeenCalledOnce();
    const previous = visit.mock.calls[0][1];
    target.server.uuid = 'two';
    controller.choose('start');
    previous.onNetworkError();
    previous.onFinish();
    expect(controller.processing.value).toBe(true);
    expect(controller.error.value).toBeNull();
    view.unmount();
});

it('reports denials, allows retry and respects task progress until completion', async () => {
    const { controller, target, view } = header('stopped');
    controller.choose('stop');
    controller.confirm();
    expect(visit).not.toHaveBeenCalled();
    await view.get('[data-action=start]').trigger('click');
    const request = visit.mock.calls[0][1];
    request.onFlash({ toast: { type: 'error', message: 'Denied' } });
    request.onFinish();
    await view.vm.$nextTick();
    expect(view.get('[role=alert]').text()).toBe('Denied');
    controller.choose('start');
    expect(controller.error.value).toBeNull();
    const retry = visit.mock.calls[1][1];
    target.busy = true;
    retry.onFinish();
    controller.choose('start');
    expect(visit).toHaveBeenCalledTimes(2);
    target.power = 'running';
    target.busy = false;
    expect(controller.available.value.map((item) => item.value)).toEqual([
        'shutdown',
        'reboot',
        'stop',
    ]);
    view.unmount();
});
