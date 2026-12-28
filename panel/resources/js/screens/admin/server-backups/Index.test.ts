import { expect, it, vi } from 'vite-plus/test';
import { useBackupOverview, type Props } from './Index';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));

const use = () =>
    useBackupOverview({
        backups: {
            data: [
                {
                    verified: false,
                    encrypted: true,
                    protected: true,
                    missing_since: '2026-12-01T00:00:00Z',
                },
                { verified: true, encrypted: false, protected: false },
                { verified: null, encrypted: false, protected: false },
            ],
        },
        storages: [
            { name: 'pbs', used_bytes: 1, total_bytes: 4 },
            { name: 'pbs', used_bytes: null, total_bytes: null },
        ],
        filters: { state: 'all' },
    } as unknown as Props);

it('marks what the storage says of a backup, worst first', () => {
    const { rows, storages, storageNames } = use();
    expect(rows.value.map((row) => row.marks.map((m) => m.label))).toEqual([
        ['Missing', 'Verification failed', 'Encrypted', 'Protected'],
        ['Verified'],
        [],
    ]);
    expect(storages.value.map((storage) => storage.percent)).toEqual([
        25,
        null,
    ]);
    expect(storageNames.value).toEqual(['pbs']);
});

it('filters by state, storage, cluster and text', () => {
    const { form, show } = use();
    form.search = ' web ';
    form.storage = 'pbs';
    show('failed');
    expect(visit.mock.calls.at(-1)?.[0].url).toBe(
        '/admin/server-backups?state=failed&storage=pbs&search=web',
    );
    form.search = '';
    form.storage = '';
    show('all');
    expect(visit.mock.calls.at(-1)?.[0].url).toBe('/admin/server-backups');
});
