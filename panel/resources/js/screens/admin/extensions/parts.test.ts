import { describe, expect, it } from 'vite-plus/test';
import type { DeviceComponent, DeviceMetric } from './devices';
import { groupParts } from './parts';

const part = (
    kind: string,
    id: string,
    health: DeviceComponent['health'] = 'ok',
): DeviceComponent => ({
    kind,
    id,
    label: id,
    native: null,
    health,
    problem: null,
    details: [],
});
const metric = (
    key: string,
    value: number,
    unit: string,
    component: string | null,
): DeviceMetric => ({ key, label: key, value, unit, component });

describe('groupParts', () => {
    it('collects the parts of a kind with their range and worst health', () => {
        const { groups } = groupParts(
            [
                part('fan', 'fan-1'),
                part('memory', 'dimm-1'),
                part('fan', 'fan-2', 'warning'),
                part('raid', 'ahci', 'unknown'),
            ],
            [
                metric('fan-1.rpm', 5400, 'rpm', 'fan-1'),
                metric('fan-2.rpm', 4920, 'rpm', 'fan-2'),
            ],
        );

        expect(groups.map((group) => group.kind)).toEqual([
            'memory',
            'raid',
            'fan',
        ]);
        expect(groups[1]).toMatchObject({ health: 'unknown', unknown: 1 });
        expect(groups[2]).toMatchObject({
            health: 'warning',
            troubled: 1,
            unknown: 0,
            ranges: [{ unit: 'rpm', low: 4920, high: 5400 }],
        });
        expect(groups[2].parts[0].metrics).toHaveLength(1);
    });

    it('lists what is wrong with the critical parts first', () => {
        const { troubled } = groupParts(
            [
                part('disk', 'a', 'warning'),
                part('disk', 'b'),
                part('psu', 'c', 'critical'),
                part('raid', 'd', 'unknown'),
            ],
            [],
        );

        expect(troubled.map((item) => item.id)).toEqual(['c', 'a']);
    });

    it('keeps the figures of the device and of parts that were left out', () => {
        const { figures } = groupParts(
            [part('fan', 'fan-1')],
            [
                metric('power.input_watts', 281, 'watt', null),
                metric('fan-1.rpm', 5400, 'rpm', 'fan-1'),
                metric('gone.celsius', 30, 'celsius', 'gone'),
            ],
        );

        expect(figures.map((item) => item.key)).toEqual([
            'power.input_watts',
            'gone.celsius',
        ]);
    });

    it('puts a kind it does not know under other', () => {
        const { groups } = groupParts([part('gpu', 'gpu-1')], []);

        expect(groups).toMatchObject([{ kind: 'other', label: 'Other' }]);
    });
});
