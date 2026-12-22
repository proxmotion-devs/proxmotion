import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { clockOffset, serverNow } from '@/lib/serverClock';

describe('serverClock', () => {
    it('tells how far the computer is off', () => {
        // The computer is 41 seconds ahead: the page was written at 1,000,000 but arrived "at" 1,041,200.
        expect(clockOffset(1_000_000, 1_041_000, 200)).toBe(-41_200);
        expect(clockOffset(1_000_000, 940_000, 200)).toBe(59_800);
    });

    it('takes a small difference for the way of the answer', () => {
        expect(clockOffset(1_000_000, 1_001_000, 200)).toBe(0);
    });

    it('does not trust a page without a time or from the cache', () => {
        expect(clockOffset(Number.NaN, 1_041_000, 200)).toBe(0);
        expect(clockOffset(1_000_000, 1_041_000, 0)).toBe(0);
    });

    it('falls back to the computer when the page says nothing', () => {
        vi.useFakeTimers();
        vi.setSystemTime(5_000);
        expect(serverNow()).toBe(5_000);
        vi.useRealTimers();
    });

    describe('on a loaded page', () => {
        // The page was written at 1,000,000 and arrived when the computer said 700,000: five minutes behind.
        async function load(navigation: Record<string, unknown> = {}) {
            const clock = { wall: 700_000, steady: 100 };
            document.head.innerHTML =
                '<meta name="server-time" content="1000000">';
            vi.stubGlobal('performance', {
                timeOrigin: 699_900,
                now: () => clock.steady,
                getEntriesByType: () => [
                    {
                        responseStart: 100,
                        transferSize: 5000,
                        type: 'navigate',
                        ...navigation,
                    },
                ],
            });
            vi.spyOn(Date, 'now').mockImplementation(() => clock.wall);
            vi.resetModules();
            const { serverNow: now } = await import('@/lib/serverClock');

            return { clock, now };
        }

        afterEach(() => {
            vi.unstubAllGlobals();
            vi.restoreAllMocks();
            document.head.innerHTML = '';
        });

        it('adds what the computer is behind', async () => {
            const { clock, now } = await load();
            expect(now()).toBe(1_000_000);
            clock.wall += 60_000;
            clock.steady += 60_000;
            expect(now()).toBe(1_060_000);
        });

        it('stops once the clock of the computer was set right', async () => {
            const { clock, now } = await load();
            now();
            clock.wall += 60_000 + 300_000;
            clock.steady += 60_000;
            expect(now()).toBe(1_060_000);
            clock.wall += 1000;
            clock.steady += 1000;
            expect(now()).toBe(1_061_000);
        });

        it('ignores the time of a page from the cache', async () => {
            expect((await load({ transferSize: 0 })).now()).toBe(700_000);
            expect((await load({ type: 'back_forward' })).now()).toBe(700_000);
        });
    });
});
