import { describe, expect, it, vi } from 'vite-plus/test';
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
});
