import type { Page, VisitOptions } from '@inertiajs/core';

type PreserveOption = VisitOptions['preserveState'];

const pathOf = (url: string, base: string): string =>
    new URL(url, base).pathname;

/**
 * Resolves a visit's preserveState the way Inertia does: a boolean, "errors"
 * (only when the answer has validation errors) or a function of the page.
 */
const resolve = (option: PreserveOption, page: Page): boolean => {
    if (typeof option === 'function') {
        return option(page);
    }

    if (option === 'errors') {
        return Object.keys(page.props.errors ?? {}).length > 0;
    }

    return option === true;
};

/**
 * Default options for every Inertia visit. Inertia keeps a page's component
 * state on POST, PUT, PATCH and DELETE visits. When one of them is redirected
 * to another resource shown by the same page (copying an app opens the copy's
 * editor), the new page would keep the old one's editor, forms, dialogs and
 * selections. State is kept only while the answer stays on the path the visit
 * started from: validation errors, polling and reloads of the same page.
 */
export const visitOptions = (
    _href: string,
    options: VisitOptions,
): VisitOptions => {
    const preserve = options.preserveState;
    const from = window.location.pathname;

    return {
        preserveState: (page: Page) =>
            resolve(preserve, page) &&
            pathOf(page.url, window.location.origin) === from,
    };
};
