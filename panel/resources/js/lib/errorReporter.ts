import { xsrfToken } from '@/lib/echo';
import { usePage } from '@inertiajs/vue3';
import { browser } from '@/routes/admin/errors';

/** At most this many reports per page load, however much fails. */
const MAX_REPORTS = 10;

/** Noise that says nothing about the panel. */
const IGNORED = [/ResizeObserver loop/i, /^Script error\.?$/i, /AbortError/i];

export type BrowserErrorReport = {
    message: string;
    asset: string | null;
    line: number | null;
    column: number | null;
};

/**
 * Where in the panel's own scripts an error happened: the file name only,
 * null for scripts of others (extensions). Addresses may hold what the
 * administrator was looking at, so none is sent.
 */
export function ownAsset(source: string | undefined): string | null {
    if (!source) return null;

    try {
        const url = new URL(source, window.location.href);

        return url.origin === window.location.origin
            ? (url.pathname
                  .split('/')
                  .pop()
                  ?.replace(/[^\w.-]/g, '')
                  .slice(0, 120) ??
                  null) ||
                  null
            : null;
    } catch {
        return null;
    }
}

/** The first script of a stack, as "file, line, column". */
function origin(stack: string | undefined) {
    const match = stack?.match(/(https?:\/\/[^\s)]+?):(\d+):(\d+)/);

    return {
        asset: ownAsset(match?.[1]),
        line: match ? Number(match[2]) : null,
        column: match ? Number(match[3]) : null,
    };
}

function send(report: BrowserErrorReport): void {
    void fetch(browser().url, {
        method: 'POST',
        credentials: 'same-origin',
        keepalive: true,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: JSON.stringify(report),
        // A report that cannot be sent is lost; reporting that would loop.
    }).catch(() => undefined);
}

/** Set by initializeErrorReporter(): what an error handler of Vue passes on. */
let reportCaught: (error: unknown) => void = () => undefined;

/**
 * Errors of rendering, setup, hooks and event handlers: Vue catches them, so
 * they never reach the window. For app.config.errorHandler.
 */
export function handleVueError(error: unknown): void {
    console.error(error);
    reportCaught(error);
}

/**
 * Reports what fails in an administrator's browser to the error center
 * (docs/adr/0073 §4): each message once per page load, only from the
 * panel's own scripts and only while signed in.
 */
export function initializeErrorReporter(
    post: (report: BrowserErrorReport) => void = send,
): void {
    const seen = new Set<string>();

    const report = (
        message: string,
        at: Omit<BrowserErrorReport, 'message'>,
    ) => {
        const text = message.trim().slice(0, 1000);
        const key = `${text}|${at.asset}|${at.line}`;

        if (
            text === '' ||
            at.asset === null ||
            seen.has(key) ||
            seen.size >= MAX_REPORTS ||
            IGNORED.some((pattern) => pattern.test(text)) ||
            !usePage().props?.auth?.user
        ) {
            return;
        }

        seen.add(key);
        post({ message: text, ...at });
    };

    window.addEventListener('error', (event: ErrorEvent) => {
        report(event.message ?? '', {
            asset: ownAsset(event.filename),
            line: event.lineno || null,
            column: event.colno || null,
        });
    });
    // Requests that fail are the server's to record.
    reportCaught = (error) => {
        if (error instanceof Error) {
            report(`${error.name}: ${error.message}`, origin(error.stack));
        }
    };

    window.addEventListener(
        'unhandledrejection',
        (event: PromiseRejectionEvent) => reportCaught(event.reason),
    );
}
