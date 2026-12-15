import { effectScope, nextTick, ref } from 'vue';
import { expect, it } from 'vite-plus/test';
import { useDataTable } from '@proxmotion/theme-sdk';

it('distinguishes a missing result from an empty read-only table', () => {
    const data = ref<number[] | null>();
    const table = useDataTable({ rows: () => data.value, keyOf: (n) => n });
    expect(table.selection).toBeUndefined();
    expect(table.empty.value).toBe(false);
    data.value = null;
    expect(table.empty.value).toBe(false);
    data.value = [];
    expect(table.empty.value).toBe(true);
    data.value = [0];
    expect(table.keyOf(table.rows.value[0])).toBe(0);
    expect(table.empty.value).toBe(false);
});

it('limits selection to eligible page keys and forgets invalidated choices', async () => {
    const scope = effectScope();
    const page = ref(1);
    const rows = ref([{ id: 0, ok: false }]);
    const { selection: s } = scope.run(() =>
        useDataTable({
            rows: () => rows.value,
            keyOf: (r) => r.id,
            selectable: (r) => r.ok,
            scope: () => page.value,
        }),
    )!;
    expect(s.canSelectAll.value).toBe(false);
    s.toggleAll(true);
    expect(s.state.value).toBe('none');
    rows.value.push({ id: 1, ok: true }, { id: 2, ok: true });
    s.toggle(0, true);
    s.toggle(42, true);
    s.toggle(1, true);
    s.toggle(1, true);
    expect(s.selected.value).toEqual([1]);
    expect(s.state.value).toBe('some');
    s.toggleAll(true);
    expect(s.state.value).toBe('all');
    rows.value = [
        { id: 1, ok: false },
        { id: 3, ok: true },
    ];
    await nextTick();
    rows.value.push({ id: 2, ok: true });
    rows.value[0].ok = true;
    expect(s.selected.value).toEqual([]);
    s.toggleAll(true);
    s.toggle(2, false);
    expect(s.selected.value).toEqual([1, 3]);
    page.value++;
    expect(s.state.value).toBe('none');
    scope.stop();
});
