import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { themeApi, themeChain, themePlugin, themeSettings } from './theme';

const root = mkdtempSync(join(tmpdir(), 'themes-'));
function register(
    id: string,
    parent?: string,
    api = '^1.0',
    settings?: unknown[],
) {
    const path = join(root, id);
    mkdirSync(path, { recursive: true });
    writeFileSync(
        join(path, 'theme.json'),
        JSON.stringify({
            id,
            name: id,
            version: '1.0.0',
            api,
            extends: parent,
            settings,
        }),
    );
}
afterEach(() => rmSync(root, { recursive: true, force: true }));

it('resolves every parent before falling back to default', () => {
    register('default');
    register('first');
    register('second', 'first');
    expect(themeChain('second', root)).toEqual(['second', 'first', 'default']);
});

it('builds legacy sources and SDK overrides against the same minor version', () => {
    expect(themeApi).toBe('1.3');
    register('default', undefined, '^1.2');
    register('legacy');
    register('sdk', 'legacy', '^1.1');
    expect(themeChain('sdk', root)).toEqual(['sdk', 'legacy', 'default']);
    register('current', 'sdk', '^1.2');
    expect(themeChain('current', root)).toEqual([
        'current',
        'sdk',
        'legacy',
        'default',
    ]);
    register('legacy', undefined, '^1.4');
    expect(() => themeChain('sdk', root)).toThrow(/incompatible/);
});

it('refuses cycles, missing parents, invalid IDs and unsupported API ranges', () => {
    register('default');
    register('a', 'b');
    register('b', 'a');
    register('orphan', 'absent');
    register('future', undefined, '^1.4');
    register('other', undefined, '^2.0');
    for (const id of ['a', 'orphan', '../default', 'future', 'other']) {
        expect(() => themeChain(id, root)).toThrow();
    }
});

it('merges the settings of a theme over those of its parents', () => {
    const radius = {
        key: 'radius',
        type: 'range',
        label: 'Rounded corners',
        default: 0.5,
        min: 0,
        max: 1,
        cssVar: '--radius',
    };
    const flag = { key: 'flag', type: 'boolean', label: 'Flag', default: true };
    register('default', undefined, '^1.3', [radius, flag]);
    register('child', undefined, '^1.3', [
        { key: 'radius', default: 0.75 },
        { key: 'flag', removed: true },
    ]);
    register('plain');
    expect(themeSettings(['plain', 'default'], root)).toEqual([radius, flag]);
    expect(themeSettings(['child', 'default'], root)).toEqual([
        { ...radius, default: 0.75 },
    ]);

    for (const change of [
        { key: 'radius', default: 7 },
        { key: 'radius', cssVar: 'radius;}' },
        { key: 'radius', type: 'text', default: 'x' },
        { key: 'other', type: 'button', label: 'x', default: 1 },
        { key: 'Bad Key', type: 'boolean', label: 'x', default: true },
    ]) {
        register('child', undefined, '^1.3', [change]);
        expect(() => themeSettings(['child', 'default'], root)).toThrow(
            /Invalid setting/,
        );
    }
});

it('adds the theme sources to the stylesheet also when a <link> asks for it', () => {
    // The dev server loads the stylesheet of a <link> as app.css?direct.
    const plugin = themePlugin(['harbor', 'default']);
    const load = plugin.load as (id: string) => string | undefined;
    const context = { addWatchFile: vi.fn() };
    for (const id of [
        resolve('resources/css/app.css'),
        `${resolve('resources/css/app.css')}?direct`,
    ]) {
        const css = load.call(context, id);
        expect(css).toContain("@source '../../themes/default';");
        expect(css).toContain("@source '../../themes/harbor';");
    }
    expect(context.addWatchFile).toHaveBeenCalledWith(
        resolve('themes/harbor/theme.css'),
    );
    expect(
        load.call(context, `${resolve('resources/css/other.css')}?direct`),
    ).toBeUndefined();
});
