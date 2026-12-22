import { getActiveLanguage } from 'laravel-vue-i18n';

const BINARY_UNITS = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
const DECIMAL_UNITS = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];

/** The language the page is shown in, which decides decimal marks and the place of %. */
function locale(): string {
    try {
        return getActiveLanguage() || 'en';
    } catch {
        return 'en';
    }
}

/** Read the locale on every call so destructured methods stay reactive. */
export function createNumberFormatters(locale: () => string) {
    /**
     * A number in the page's language, at most one decimal: "1.5" in English,
     * "1,5" in Turkish. Groups thousands ("12,400") unless `grouping` is false.
     */
    function formatNumber(value: number, grouping = true): string {
        return new Intl.NumberFormat(locale(), {
            maximumFractionDigits: 1,
            useGrouping: grouping,
        }).format(value);
    }

    /** A percentage from 0–100 in the page's language: "45%" in English, "%45" in Turkish. */
    function formatPercent(value: number): string {
        return new Intl.NumberFormat(locale(), {
            style: 'percent',
            maximumFractionDigits: 1,
        }).format(value / 100);
    }

    function scale(value: number, base: number, units: string[]): string {
        let unit = 0;

        while (Math.abs(value) >= base && unit < units.length - 1) {
            value /= base;
            unit++;
        }

        // Below the base, so no thousands separator ("1023 KiB").
        return `${formatNumber(value, false)} ${units[unit]}`;
    }

    /** Storage and memory sizes (binary units). */
    function formatBytes(bytes: number | null | undefined): string {
        return bytes === null || bytes === undefined
            ? '—'
            : scale(bytes, 1024, BINARY_UNITS);
    }

    /** Memory or disk sizes stored in MiB. */
    function formatMib(mib: number): string {
        return formatBytes(mib * 1024 ** 2);
    }

    /** Traffic volumes (decimal units, as billed by providers). */
    function formatTraffic(bytes: number | null | undefined): string {
        return bytes === null || bytes === undefined
            ? '∞'
            : scale(bytes, 1000, DECIMAL_UNITS);
    }

    /** Disk throughput from bytes per second (decimal units), e.g. "1.2 MB/s". */
    function formatByteRate(bytesPerSecond: number | null | undefined): string {
        return bytesPerSecond === null || bytesPerSecond === undefined
            ? '—'
            : `${scale(bytesPerSecond, 1000, DECIMAL_UNITS)}/s`;
    }

    /** Network throughput from bytes per second, in bits like port speeds, e.g. "12.4 Mbps". */
    function formatBitRate(bytesPerSecond: number | null | undefined): string {
        return bytesPerSecond === null || bytesPerSecond === undefined
            ? '—'
            : scale(bytesPerSecond * 8, 1000, [
                  'bps',
                  'Kbps',
                  'Mbps',
                  'Gbps',
                  'Tbps',
              ]);
    }

    /** A traffic quota or usage limit value in its unit (docs/adr/0039), e.g. "95%" or "12 GB". */
    function formatUsageValue(
        unit: 'bytes' | 'percent' | 'MB/s' | 'Mbps',
        value: number,
    ): string {
        switch (unit) {
            case 'bytes':
                return formatTraffic(value);
            case 'percent':
                return formatPercent(value);
            default:
                return `${formatNumber(value)} ${unit}`;
        }
    }

    return {
        formatNumber,
        formatPercent,
        formatBytes,
        formatMib,
        formatTraffic,
        formatByteRate,
        formatBitRate,
        formatUsageValue,
    };
}

// Keep the original standalone helpers for existing callers.
export const {
    formatNumber,
    formatPercent,
    formatBytes,
    formatMib,
    formatTraffic,
    formatByteRate,
    formatBitRate,
    formatUsageValue,
} = createNumberFormatters(locale);

/** Share of `used` in `total` as a whole percentage, or null when unknown. */
export function percentage(
    used: number | null | undefined,
    total: number | null | undefined,
): number | null {
    if (!used || !total) {
        return used === 0 && total ? 0 : null;
    }

    return Math.round((used / total) * 100);
}

const zones = new Map<string, boolean>();

/** The time zone when this browser knows it: an unknown one would throw where a date is written. */
export function knownTimeZone(
    zone: string | null | undefined,
): string | undefined {
    if (!zone) {
        return undefined;
    }

    if (!zones.has(zone)) {
        try {
            new Intl.DateTimeFormat('en', { timeZone: zone });
            zones.set(zone, true);
        } catch {
            zones.set(zone, false);
        }
    }

    return zones.get(zone) ? zone : undefined;
}

/** A time zone with its present distance from UTC, e.g. "Europe/Istanbul (GMT+3)". */
export function timeZoneLabel(zone: string): string {
    if (!knownTimeZone(zone)) {
        return zone;
    }

    const offset = new Intl.DateTimeFormat('en', {
        timeZone: zone,
        timeZoneName: 'shortOffset',
    })
        .formatToParts(new Date())
        .find((part) => part.type === 'timeZoneName')?.value;

    return offset ? `${zone} (${offset})` : zone;
}

/**
 * Localised date and time, e.g. "15 Oct 2026, 21:03", in the browser's time
 * zone unless `timeZone` is given. Components use `useDateTime()` instead.
 */
export function formatDateTime(
    iso: string | null | undefined,
    locale: string,
    timeZone?: string,
): string {
    if (!iso) {
        return '—';
    }

    return new Intl.DateTimeFormat(locale, {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone,
    }).format(new Date(iso));
}
