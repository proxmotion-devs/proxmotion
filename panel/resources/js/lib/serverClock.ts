/**
 * The panel's time in the browser (docs/adr/0077). The root view says when the
 * server wrote the page; compared with when its first byte arrived, that tells how
 * far this computer's clock is off, so "3 minutes ago" is right on it too.
 */

/** Below this the clocks agree: the answer took a moment to arrive. */
const TOLERANCE_MS = 2000;

let offset: number | null = null;

/** How far the computer's clock and the browser's steady one had moved apart at the last look. */
let drift = 0;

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

    // A page from the browser's cache holds the time it was first written at.
    const cached =
        navigation?.transferSize === 0 || navigation?.type === 'back_forward';

    return written && navigation && !cached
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

    if (offset !== 0) {
        const moved = Date.now() - performance.timeOrigin - performance.now();

        // Somebody set the computer's clock since: the offset would now make it wrong.
        if (Math.abs(moved - drift) > TOLERANCE_MS) {
            offset = 0;
        }

        drift = moved;
    }

    return Date.now() + offset;
}
