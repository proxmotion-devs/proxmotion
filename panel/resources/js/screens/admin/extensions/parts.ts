import type { StorageHealth } from '@/types/admin';
import type { DeviceComponent, DeviceMetric } from './devices';

/** A part with the figures it reported itself. */
export type DevicePart = DeviceComponent & { metrics: DeviceMetric[] };

export type DevicePartGroup = {
    kind: string;
    /** English key, for several parts of the kind. */
    label: string;
    /** The worst of its parts; unknown only when none reported one. */
    health: StorageHealth;
    parts: DevicePart[];
    /** Parts with a warning or a critical state. */
    troubled: number;
    /** Parts the device gives no health for. */
    unknown: number;
    /** Lowest and highest figure per unit, where a range says something. */
    ranges: { unit: string; low: number; high: number }[];
};

export type DeviceParts = {
    /** What is wrong, the critical parts first. */
    troubled: DevicePart[];
    groups: DevicePartGroup[];
    /** The figures of the device as a whole. */
    figures: DeviceMetric[];
};

/** In the order they are shown; kinds of a newer extension come last. */
const groupLabels: Record<string, string> = {
    system: 'System',
    cpu: 'Processors',
    memory: 'Memory',
    disk: 'Disks',
    volume: 'Volumes',
    raid: 'Storage controllers and pools',
    psu: 'Power supplies',
    temperature: 'Temperatures',
    fan: 'Fans',
    network: 'Network',
    battery: 'Batteries',
    other: 'Other',
};
const severity: Record<StorageHealth, number> = {
    critical: 3,
    warning: 2,
    ok: 1,
    unknown: 0,
};
const rangeUnits = ['celsius', 'rpm', 'watt'];
const isTroubled = (part: DeviceComponent) => severity[part.health] > 1;

/** The parts of a device by kind, what is wrong first, and the figures of the device as a whole. */
export function groupParts(
    components: readonly DeviceComponent[],
    metrics: readonly DeviceMetric[],
): DeviceParts {
    const known = new Set(components.map((part) => part.id));
    const parts = components.map((part) => ({
        ...part,
        metrics: metrics.filter((metric) => metric.component === part.id),
    }));
    const byKind = new Map<string, DevicePart[]>();
    for (const part of parts) {
        const kind = groupLabels[part.kind] ? part.kind : 'other';
        byKind.set(kind, [...(byKind.get(kind) ?? []), part]);
    }

    return {
        troubled: parts
            .filter(isTroubled)
            .sort((a, b) => severity[b.health] - severity[a.health]),
        groups: Object.keys(groupLabels).flatMap((kind) => {
            const members = byKind.get(kind);
            if (!members) return [];
            const figures = members.flatMap((part) => part.metrics);

            return [
                {
                    kind,
                    label: groupLabels[kind],
                    health: members.reduce<StorageHealth>(
                        (worst, part) =>
                            severity[part.health] > severity[worst]
                                ? part.health
                                : worst,
                        'unknown',
                    ),
                    parts: members,
                    troubled: members.filter(isTroubled).length,
                    unknown: members.filter((part) => part.health === 'unknown')
                        .length,
                    ranges: rangeUnits.flatMap((unit) => {
                        const values = figures
                            .filter((metric) => metric.unit === unit)
                            .map((metric) => metric.value);

                        return values.length
                            ? [
                                  {
                                      unit,
                                      low: Math.min(...values),
                                      high: Math.max(...values),
                                  },
                              ]
                            : [];
                    }),
                },
            ];
        }),
        // A figure of a part that was left out must not disappear with it.
        figures: metrics.filter(
            (metric) =>
                metric.component === null || !known.has(metric.component),
        ),
    };
}
