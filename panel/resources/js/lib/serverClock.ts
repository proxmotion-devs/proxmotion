/**
 * The panel's time in the browser (docs/adr/0077). The root view says when the
 * server wrote the page; compared with when its first byte arrived, that tells how
 * far this computer's clock is off, so "3 minutes ago" is right on it too.
 */

/** Below this the clocks agree: the answer took a moment to arrive. */
const TOLERANCE_MS = 2000;

let offset: number | null = null;

export function clockOffset(
    writtenAt: number,
    timeOrigin: number,
    responseStart: number,
): number {
    // 0: the page came from the browser's cache, with an old time in it.
    if (!(writtenAt > 0) || !(responseStart > 0)) {
        return 0;
    }

    const difference = writtenAt - (timeOrigin + responseStart);

    return Math.abs(difference) < TOLERANCE_MS ? 0 : Math.round(difference);
}

function measure(): number {
    if (
        typeof document === 'undefined' ||
        typeof performance === 'undefined' ||
        typeof performance.getEntriesByType !== 'function'
    ) {
        return 0;
    }

    const written = document.querySelector<HTMLMetaElement>(
        'meta[name="server-time"]',
    )?.content;
    const [navigation] = performance.getEntriesByType(
        'navigation',
    ) as PerformanceNavigationTiming[];

    return written && navigation
        ? clockOffset(
              Number(written),
              performance.timeOrigin,
              navigation.responseStart,
          )
        : 0;
}

/** Milliseconds since 1970 by the panel's clock: use it instead of Date.now() next to times of the server. */
export function serverNow(): number {
    offset ??= measure();

    return Date.now() + offset;
}
