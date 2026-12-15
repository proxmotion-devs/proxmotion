import { router } from '@inertiajs/vue3';
import {
    ref,
    watch,
    onMounted,
    onBeforeUnmount,
    computed,
    useId,
    readonly,
} from 'vue';
import { index } from '@/routes/admin/servers';
import { search } from '@/routes/admin';
import { searchGroups } from '@/lib/globalSearch';
import type { SearchOption } from '@/lib/globalSearch';

export type SearchResultGroup = ReturnType<typeof searchGroups>[number];

export function useServerQuickFind() {
    const query = ref('');
    const groups = ref<ReturnType<typeof searchGroups>>([]);
    const matches = computed(() =>
        groups.value.flatMap((group) => group.items),
    );
    const incomplete = ref(false);
    const active = ref(-1);
    const state = ref<'closed' | 'loading' | 'ready' | 'error'>('closed');
    const open = computed(() => state.value !== 'closed');
    const listId = useId();
    const phoneOpen = ref(false);
    let timer: ReturnType<typeof setTimeout> | undefined;
    let pending: AbortController | undefined;

    function dismiss() {
        clearTimeout(timer);
        pending?.abort();
        pending = undefined;
        state.value = 'closed';
        groups.value = [];
        incomplete.value = false;
        active.value = -1;
    }

    function suggest() {
        dismiss();
        const term = query.value.trim();
        if (Array.from(term).length < 2) return;
        state.value = 'loading';
        const request = new AbortController();
        pending = request;
        timer = setTimeout(async () => {
            try {
                const response = await fetch(
                    search({ query: { search: term } }).url,
                    {
                        headers: { Accept: 'application/json' },
                        signal: request.signal,
                        cache: 'no-store',
                    },
                );
                if (!response.ok) throw new Error('Search failed');
                const result = await response.json();
                if (!Array.isArray(result.groups))
                    throw new Error('Invalid search response');
                // An earlier response can still finish parsing after a new edit.
                if (pending !== request) return;
                groups.value = searchGroups(result.groups);
                incomplete.value = result.incomplete === true;
                state.value = 'ready';
            } catch {
                if (pending === request) state.value = 'error';
            }
        }, 250);
    }
    watch(query, suggest, { flush: 'sync' });
    watch(phoneOpen, () => dismiss(), { flush: 'sync' });
    function close() {
        phoneOpen.value = false;
        dismiss();
    }
    function find(match?: SearchOption) {
        const term = query.value.trim();
        close();
        router.visit(
            match ? match.href : index(term ? { query: { search: term } } : {}),
        );
    }
    function openGroup(group: SearchResultGroup) {
        const destination = groups.value.find(
            (candidate) => candidate === group,
        )?.more;
        if (!destination) return;
        close();
        router.visit(destination);
    }
    function submit() {
        find(matches.value[active.value]);
    }
    function keys(event: KeyboardEvent) {
        if (event.isComposing) return;
        if (event.key === 'Escape' && open.value) {
            event.preventDefault();
            event.stopPropagation();
            dismiss();
            return;
        }
        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
        event.preventDefault();
        if (!open.value) {
            suggest();
            return;
        }
        const count = matches.value.length;
        if (!count) return;
        active.value =
            event.key === 'ArrowDown'
                ? (active.value + 1) % count
                : active.value <= 0
                  ? count - 1
                  : active.value - 1;
    }
    const attributes = computed(() => ({
        role: 'combobox',
        'aria-autocomplete': 'list' as const,
        'aria-expanded': open.value,
        'aria-controls': open.value ? listId : undefined,
        'aria-activedescendant':
            active.value < 0 ? undefined : listId + '-' + active.value,
    }));
    let unsubscribe: (() => void) | undefined;
    onMounted(() => {
        unsubscribe = router.on('navigate', close);
    });
    onBeforeUnmount(() => {
        unsubscribe?.();
        dismiss();
    });
    return {
        query,
        matches,
        groups: computed(() => groups.value),
        incomplete: readonly(incomplete),
        state: readonly(state),
        active: readonly(active),
        openGroup,
        submit,
        listId,
        open,
        phoneOpen,
        attributes,
        keys,
        find,
        dismiss,
        suggest,
    };
}
