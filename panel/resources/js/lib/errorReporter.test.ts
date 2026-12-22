import { expect, it, vi } from 'vite-plus/test';
import {
    handleVueError,
    initializeErrorReporter,
    ownAsset,
} from '@/lib/errorReporter';

const page = vi.hoisted(() => ({
    props: { auth: { user: { id: 1 } as unknown } },
}));
vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

const here = window.location.origin;

it('names only the panel’s own files, without their address', () => {
    expect(ownAsset(`${here}/build/assets/app-1.js?token=x`)).toBe('app-1.js');
    expect(ownAsset('https://cdn.example.com/x.js')).toBeNull();
    expect(ownAsset(undefined)).toBeNull();
});

it('reports each error of the panel once, while signed in', () => {
    const post = vi.fn();
    initializeErrorReporter(post);
    const fail = (message: string, filename: string) =>
        window.dispatchEvent(
            Object.assign(new Event('error'), {
                message,
                filename,
                lineno: 3,
                colno: 7,
            }),
        );

    fail('TypeError: a', `${here}/build/assets/app-1.js`);
    fail('TypeError: a', `${here}/build/assets/app-1.js`);
    fail('TypeError: b', 'chrome-extension://abc/x.js');
    fail('ResizeObserver loop limit', `${here}/build/assets/app-1.js`);
    expect(post.mock.calls).toEqual([
        [
            {
                message: 'TypeError: a',
                asset: 'app-1.js',
                line: 3,
                column: 7,
            },
        ],
    ]);

    const reason = new Error('late');
    reason.stack = `Error: late\n    at f (${here}/build/assets/page-2.js:9:1)`;
    window.dispatchEvent(
        Object.assign(new Event('unhandledrejection'), { reason }),
    );
    expect(post).toHaveBeenLastCalledWith({
        message: 'Error: late',
        asset: 'page-2.js',
        line: 9,
        column: 1,
    });

    // Vue catches errors of components before the window sees them.
    const log = vi.spyOn(console, 'error').mockImplementation(() => undefined);
    const caught = new TypeError('in a click handler');
    caught.stack = `TypeError\n    at f (${here}/build/assets/page-3.js:2:5)`;
    handleVueError(caught);
    expect(log).toHaveBeenCalledWith(caught);
    expect(post).toHaveBeenLastCalledWith({
        message: 'TypeError: in a click handler',
        asset: 'page-3.js',
        line: 2,
        column: 5,
    });

    page.props.auth.user = null;
    fail('TypeError: c', `${here}/build/assets/app-1.js`);
    expect(post).toHaveBeenCalledTimes(3);
});
