import { h, type VNodeChild } from 'vue';

const elements = new Set([
    'p',
    'h1',
    'h2',
    'h3',
    'h4',
    'h5',
    'h6',
    'ul',
    'ol',
    'li',
    'strong',
    'em',
    'del',
    'code',
    'pre',
    'blockquote',
    'br',
    'hr',
    'table',
    'thead',
    'tbody',
    'tr',
    'th',
    'td',
    'a',
]);

/** Resolve against the release's repository and tag, never the panel URL. */
export function releaseNotesLink(
    href: string,
    releaseUrl: string,
): string | null {
    if (!href.trim()) return null;
    try {
        const release = new URL(releaseUrl);
        const match = release.pathname.match(
            /^\/([^/]+\/[^/]+)\/releases\/tag\/([^/]+)$/,
        );
        if (release.origin !== 'https://github.com' || !match) return null;
        const base = `https://github.com/${match[1]}/blob/${match[2]}/docs/releases/`;
        const url = new URL(href, base);
        return ['https:', 'http:'].includes(url.protocol) ? url.href : null;
    } catch {
        return null;
    }
}

/** No HTML sink: only known tags and explicitly constructed props reach Vue. */
export function releaseNotesNodes(
    html: string,
    releaseUrl: string,
): VNodeChild[] {
    if (typeof DOMParser === 'undefined') return [];
    const document = new DOMParser().parseFromString(html, 'text/html');
    function render(node: Node): VNodeChild {
        if (node.nodeType === 3) return node.textContent ?? '';
        if (node.nodeType !== 1) return null;
        const element = node as Element;
        const tag = element.tagName.toLowerCase();
        if (!elements.has(tag)) return null;
        const children = Array.from(element.childNodes, render);
        if (tag === 'a') {
            const href = releaseNotesLink(
                element.getAttribute('href') ?? '',
                releaseUrl,
            );
            return href
                ? h(
                      'a',
                      { href, target: '_blank', rel: 'noopener noreferrer' },
                      children,
                  )
                : children;
        }
        // Keep release headings below the page and card titles.
        return h(/^h[1-6]$/.test(tag) ? 'h3' : tag, {}, children);
    }
    return Array.from(document.body.childNodes, render);
}
