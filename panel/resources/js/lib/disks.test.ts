import { describe, expect, it } from 'vite-plus/test';
import { diskCounters, lifeLabel, smartLabel } from './disks';
import type { NodeDisk } from '@/types/admin';

const disk = (values: Partial<NodeDisk>): NodeDisk =>
    ({
        smart: 'PASSED',
        smart_state: 'read',
        type: 'ssd',
        ...values,
    }) as NodeDisk;

describe('disks', () => {
    it('tells a disk without SMART data from a failed reading', () => {
        expect(smartLabel(disk({}))).toBe('Passed');
        expect(smartLabel(disk({ smart: 'FAILED' }))).toBe('Failing');
        expect(smartLabel(disk({ smart_state: 'unsupported' }))).toBe(
            'Gives no SMART data',
        );
        expect(smartLabel(disk({ smart_state: 'failed' }))).toBe(
            'SMART could not be read',
        );
        expect(smartLabel(disk({ smart_state: null, smart: null }))).toBe('—');
    });

    it('says why no life is shown', () => {
        expect(lifeLabel(disk({ type: 'hdd' }))).toBe('Only SSDs report this');
        expect(lifeLabel(disk({}))).toBe('Not reported');
        expect(lifeLabel(disk({ type: null }))).toBe('—');
    });

    it('lists only the counters the disk reports', () => {
        const list = diskCounters(
            disk({
                smart_details: {
                    pending_sectors: 2,
                    reallocated_sectors: 0,
                    written_bytes: 10,
                },
            }),
            (bytes) => `${bytes} B`,
            String,
        );

        expect(list).toEqual([
            { key: 'Pending sectors: :value', value: '2', trouble: true },
            { key: 'Replaced sectors: :value', value: '0', trouble: false },
            { key: 'Written: :value', value: '10 B', trouble: false },
        ]);
        expect(diskCounters(disk({}), String, String)).toEqual([]);
    });
});
