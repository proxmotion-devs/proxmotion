import type { Page } from '@inertiajs/core';
import { afterEach, describe, expect, it } from 'vite-plus/test';
import { visitOptions } from '@/lib/visitDefaults';

const page = (url: string, errors: Record<string, string> = {}): Page =>
    ({
        component: 'admin/apps/Edit',
        url,
        props: { errors },
    }) as unknown as Page;

const preserved = (preserveState: unknown, answer: Page): boolean => {
    const options = visitOptions('/admin/apps/one/copy', {
        preserveState,
    } as never);

    return (options.preserveState as (page: Page) => boolean)(answer);
};

describe('visitOptions', () => {
    afterEach(() => window.history.replaceState(null, '', '/'));

    it('keeps state while the answer stays on the page the visit started from', () => {
        window.history.replaceState(
            null,
            '',
            '/admin/apps/one/edit?tab=scripts',
        );

        expect(preserved(true, page('/admin/apps/one/edit'))).toBe(true);
        expect(
            preserved(
                true,
                page('http://localhost/admin/apps/one/edit?tab=details'),
            ),
        ).toBe(true);
        expect(
            preserved(
                'errors',
                page('/admin/apps/one/edit', { name: 'Taken.' }),
            ),
        ).toBe(true);
        expect(preserved(() => true, page('/admin/apps/one/edit'))).toBe(true);
    });

    it('never carries one resource’s state into another shown by the same page', () => {
        window.history.replaceState(null, '', '/admin/apps/one/edit');

        expect(preserved(true, page('/admin/apps/copy-of-one/edit'))).toBe(
            false,
        );
        expect(
            preserved(
                'errors',
                page('/admin/apps/copy-of-one/edit', { name: 'Taken.' }),
            ),
        ).toBe(false);
    });

    it('keeps what the visit asked for otherwise', () => {
        window.history.replaceState(null, '', '/admin/apps/one/edit');

        expect(preserved(false, page('/admin/apps/one/edit'))).toBe(false);
        expect(preserved(undefined, page('/admin/apps/one/edit'))).toBe(false);
        expect(preserved('errors', page('/admin/apps/one/edit'))).toBe(false);
    });
});
