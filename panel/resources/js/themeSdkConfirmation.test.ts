import { router } from '@inertiajs/vue3';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { effectScope, reactive, ref } from 'vue';
import {
    useBulkTermination,
    useServerList,
    type ServerListProps,
    type ServerListItem,
    type ThemeConfirmation,
} from '@proxmotion/theme-sdk';

const phrase = ref('I CONFIRM');
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => (key === 'I CONFIRM' ? phrase.value : key),
}));
afterEach(() => {
    vi.restoreAllMocks();
    phrase.value = 'I CONFIRM';
});

function setup() {
    const post = vi
        .spyOn(router, 'post')
        .mockImplementation((_url, _payload, options) =>
            options?.onStart?.(null as never),
        );
    const data = ['a', 'b'].map(
        (uuid) =>
            ({
                uuid,
                hostname: uuid + '.example',
                can_terminate: true,
            }) as ServerListItem,
    );
    const props = reactive<ServerListProps>({
        servers: { data, current_page: 1, last_page: 2, total: 3, links: [] },
        search: '',
        status: null,
        showTerminated: false,
    });
    const scope = effectScope();
    const list = scope.run(() => useServerList(props))!;
    const bulk = scope.run(() => useBulkTermination(list))!;
    const selection = list.table.selection;
    selection.toggle('a', true);
    bulk.choose();
    const confirmation: ThemeConfirmation<'bulk-terminate'> = bulk;
    expect(confirmation.pending.value?.targets).toEqual([
        { id: 'a', name: 'a.example' },
    ]);
    return { scope, post, props, bulk, selection };
}

it.each(['hostname', 'membership', 'eligibility', 'phrase', 'page', 'filter'])(
    'invalidates the exact bulk choice on %s changes',
    (kind) => {
        const { scope, post, props, bulk, selection } = setup();
        bulk.input.value = phrase.value;
        expect(bulk.canConfirm.value).toBe(true);
        if (kind === 'hostname') props.servers.data[0].hostname = 'renamed';
        if (kind === 'membership') selection.toggle('b', true);
        if (kind === 'eligibility') props.servers.data[0].can_terminate = false;
        if (kind === 'phrase') phrase.value = 'ONAYLIYORUM';
        if (kind === 'page') props.servers.current_page++;
        if (kind === 'filter') props.search = 'changed';
        bulk.confirm();
        expect(post).not.toHaveBeenCalled();
        expect(bulk.pending.value).toBeNull();
        expect(bulk.input.value).toBe('');
        scope.stop();
    },
);

it('separates queued tasks from denials and never expands or submits the choice twice', () => {
    const { scope, post, bulk, selection, props } = setup();
    bulk.cancel();
    selection.toggleAll(true);
    bulk.choose();
    props.servers.data = [...props.servers.data].reverse();
    bulk.input.value = 'i confirm';
    bulk.confirm();
    expect(post).not.toHaveBeenCalled();
    bulk.input.value = ' I CONFIRM ';
    bulk.confirm();
    bulk.confirm();
    expect(post).toHaveBeenCalledOnce();
    expect(post.mock.calls[0][1]).toEqual({
        servers: ['a', 'b'],
        confirmation: ' I CONFIRM ',
    });
    expect(bulk.processing.value).toBe(true);
    const request = post.mock.calls[0][2]!;
    bulk.cancel();
    request.onSuccess?.({
        flash: {
            bulkTermination: [
                {
                    uuid: 'a',
                    hostname: 'a.example',
                    task: 'task-1',
                    reason: null,
                },
                {
                    uuid: 'b',
                    hostname: 'b.example',
                    task: null,
                    reason: 'Busy',
                },
            ],
        },
    } as never);
    request.onFinish?.(null as never);
    expect(bulk.results.value[0]).toMatchObject({
        task: 'task-1',
        taskHref: '/admin/servers/a?tab=tasks',
    });
    expect(bulk.results.value[1]).toMatchObject({
        taskHref: null,
        reason: 'Busy',
    });
    expect(selection.selected.value).toEqual([]);
    expect(bulk.processing.value).toBe(false);
    scope.stop();
});

it('keeps validation feedback local and ignores a late response on another page', () => {
    const { scope, post, bulk, props } = setup();
    bulk.input.value = phrase.value;
    bulk.confirm();
    const request = post.mock.calls[0][2]!;
    request.onError?.({ confirmation: 'Rejected' });
    request.onFinish?.(null as never);
    expect(bulk.error.value).toBe('Rejected');
    expect(bulk.open.value).toBe(true);
    bulk.confirm();
    props.servers.current_page++;
    post.mock.calls[1][2]?.onSuccess?.({
        flash: { bulkTermination: [{ uuid: 'a', task: 'late' }] },
    } as never);
    expect(bulk.results.value).toEqual([]);
    expect(bulk.error.value).toBeNull();
    scope.stop();
});
