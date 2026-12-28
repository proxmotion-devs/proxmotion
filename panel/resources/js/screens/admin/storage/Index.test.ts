import { expect, it, vi } from 'vite-plus/test';
import { useStorageCenter, type Props, type StorageRow } from './Index';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));

const row = (values: Partial<StorageRow>) =>
    ({ used_bytes: 25, total_bytes: 100, ...values }) as StorageRow;

const props = (values: Partial<Props>) =>
    ({
        totals: { used_bytes: 50, total_bytes: 100 },
        storages: [],
        troubles: [],
        sections: [],
        history: [],
        ...values,
    }) as unknown as Props;

it('says how full each storage is and when it will be', () => {
    const { rows, totalPercent } = useStorageCenter(
        props({
            storages: [
                row({ forecast: 'growing', full_in_days: 40 }),
                row({ forecast: 'growing', full_in_days: null }),
                row({ forecast: null, total_bytes: 0 }),
            ],
        }),
    );

    expect(totalPercent.value).toBe(50);
    expect(rows.value.map((one) => [one.percent, one.outlook])).toEqual([
        [25, 'Full in about 40 days'],
        [25, 'Full in more than 2 years'],
        [null, null],
    ]);
});

it('draws the days at their distance, and nothing for a single day', () => {
    const day = (date: string, used: number) => ({
        day: date,
        used_bytes: used,
        total_bytes: 100,
    });
    const { chart } = useStorageCenter(
        props({
            history: [
                day('2026-12-01', 0),
                day('2026-12-02', 50),
                day('2026-12-05', 100),
            ],
        }),
    );

    expect(chart.value?.used).toBe('M0.0 120.0L150.0 60.0L600.0 0.0');
    expect(
        useStorageCenter(props({ history: [day('2026-12-01', 1)] })).chart
            .value,
    ).toBeNull();
});

it('names the parts and filters by cluster', () => {
    const center = useStorageCenter(
        props({
            sections: [{ key: 'san', count: 1, attention: 1, href: '/san' }],
        }),
    );

    expect(center.sections.value[0].label).toBe('SAN storage');
    center.showCluster('abc');
    expect(visit.mock.calls.at(-1)?.[0].url).toBe('/admin/storage?cluster=abc');
    center.showCluster('');
    expect(visit.mock.calls.at(-1)?.[0].url).toBe('/admin/storage');
});
