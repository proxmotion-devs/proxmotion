import { computed, shallowRef, watch } from 'vue';
import type { ThemeSelection, ThemeTable } from '@/types/theme';

export type TableSource<Row, Key extends string | number> = {
    rows: () => readonly Row[] | null | undefined;
    keyOf: (row: Row) => Key;
    selectable?: (row: Row) => boolean;
    /** Identity of the confirmed page and filters, independent of row refreshes. */
    scope?: () => string | number;
};

export function useDataTable<Row, Key extends string | number>(
    source: TableSource<Row, Key> & { selectable: (row: Row) => boolean },
): ThemeTable<Row, Key> & { selection: ThemeSelection<Key> };
export function useDataTable<Row, Key extends string | number>(
    source: TableSource<Row, Key>,
): ThemeTable<Row, Key>;
export function useDataTable<Row, Key extends string | number>(
    source: TableSource<Row, Key>,
): ThemeTable<Row, Key> {
    const data = computed(source.rows);
    const rows = computed(() => data.value ?? []);
    const empty = computed(() => data.value?.length === 0);
    const { keyOf, selectable, scope } = source;
    const table = { rows, empty, keyOf };
    if (!selectable) return table;

    const eligible = computed(
        () => new Set(rows.value.filter(selectable).map(keyOf)),
    );
    const keys = shallowRef<readonly Key[]>([]);
    const selected = computed(() =>
        Object.freeze(keys.value.filter((key) => eligible.value.has(key))),
    );
    const state = computed(() => {
        if (!selected.value.length) return 'none';
        return selected.value.length === eligible.value.size ? 'all' : 'some';
    });
    function toggleAll(checked: boolean) {
        keys.value = checked ? [...eligible.value] : [];
    }
    function toggle(key: Key, checked: boolean) {
        if (!eligible.value.has(key)) return;
        const next = new Set(selected.value);
        if (checked) next.add(key);
        else next.delete(key);
        keys.value = [...next];
    }
    // Never reselect a removed row if the same key returns later.
    watch(eligible, () => {
        keys.value = selected.value;
    });
    if (scope) watch(scope, () => toggleAll(false), { flush: 'sync' });
    return {
        ...table,
        selection: {
            selected,
            state,
            toggle,
            toggleAll,
            canSelectAll: computed(() => eligible.value.size > 0),
            canSelect: (key) => eligible.value.has(key),
        },
    };
}
