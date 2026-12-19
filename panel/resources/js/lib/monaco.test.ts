import { expect, it } from 'vite-plus/test';

it('registers the languages used by recipe and guest-script editors', async () => {
    const { monaco } = await import('./monaco');
    const languages = monaco.languages.getLanguages().map(({ id }) => id);

    expect(languages).toEqual(
        expect.arrayContaining(['ini', 'json', 'powershell', 'shell', 'yaml']),
    );
    expect(languages).not.toContain('typescript');
});
