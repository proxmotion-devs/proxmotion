import { mount } from '@vue/test-utils';
import { h } from 'vue';
import { expect, it } from 'vite-plus/test';
import { releaseNotesLink, releaseNotesNodes } from './releaseNotes';

const release =
    'https://github.com/proxmotion-devs/proxmotion/releases/tag/v1.0.7';
const render = (html: string) =>
    mount({ render: () => h('div', releaseNotesNodes(html, release)) });

it('renders formatted notes with card-sized headings, lists and code', () => {
    const view = render(
        '<h1>Proxmotion 1.0.7</h1><h2>Fixes</h2><ul><li><strong>Fixed</strong> <em>updates</em></li></ul><ol><li>Upgrade</li></ol><pre><code>&lt;script&gt;example&lt;/script&gt;</code></pre>',
    );
    expect(view.findAll('h3').map((heading) => heading.text())).toEqual([
        'Proxmotion 1.0.7',
        'Fixes',
    ]);
    expect(view.get('ul li strong').text()).toBe('Fixed');
    expect(view.get('em').text()).toBe('updates');
    expect(view.get('ol li').text()).toBe('Upgrade');
    expect(view.get('pre code').text()).toBe('<script>example</script>');
    expect(view.find('script').exists()).toBe(false);
});

it('resolves relative links on GitHub and isolates every new tab', () => {
    const view = render(
        '<p><a href="1.0.6-beta.7.md">Previous</a> <a href="../guides/x.md">Guide</a> <a href="https://example.com/notes">External</a></p>',
    );
    expect(view.findAll('a').map((link) => link.attributes('href'))).toEqual([
        'https://github.com/proxmotion-devs/proxmotion/blob/v1.0.7/docs/releases/1.0.6-beta.7.md',
        'https://github.com/proxmotion-devs/proxmotion/blob/v1.0.7/docs/guides/x.md',
        'https://example.com/notes',
    ]);
    for (const link of view.findAll('a')) {
        expect(link.attributes('target')).toBe('_blank');
        expect(link.attributes('rel')).toBe('noopener noreferrer');
    }
});

it('drops executable elements and attributes even in unexpected server HTML', () => {
    const view = render(
        '<script>alert(1)</script><style>body{display:none}</style><iframe src="https://example.com"></iframe><svg onload="alert(1)"><a href="javascript:alert(1)">SVG</a></svg><img src="x" onerror="alert(1)"><p onclick="alert(1)" style="color:red" id="app"><strong>Safe</strong><a href="https://example.com" onclick="alert(1)" target="_self">Link</a></p>',
    );
    expect(
        view.findAll(
            'script, style, iframe, svg, img, [onclick], [onload], [onerror], [style], [id]',
        ),
    ).toHaveLength(0);
    expect(view.get('strong').text()).toBe('Safe');
    expect(view.get('a').attributes()).toEqual({
        href: 'https://example.com/',
        target: '_blank',
        rel: 'noopener noreferrer',
    });
});

it.each([
    'javascript:alert(1)',
    'java\nscript:alert(1)',
    'data:text/html,test',
    'vbscript:alert(1)',
    'file:///tmp/test',
    '',
])('refuses unsafe link %s', (href) => {
    expect(releaseNotesLink(href, release)).toBeNull();
});

it('decodes link entities before checking the protocol and rejects bad release bases', () => {
    expect(
        render('<a href="jav&#x61;script:alert(1)">Unsafe</a>')
            .find('a')
            .exists(),
    ).toBe(false);
    expect(
        releaseNotesLink('notes.md', 'https://example.com/releases/tag/v1.0.7'),
    ).toBeNull();
    expect(releaseNotesLink('notes.md', 'not a URL')).toBeNull();
});
