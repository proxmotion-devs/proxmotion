import { existsSync, readFileSync } from 'node:fs';
import { dirname, resolve, sep } from 'node:path';
import type { Plugin } from 'vite';

export const themeApi = '1.3';
const identifier = /^[a-z][a-z0-9-]{0,62}$/;

// API ranges use ^major.minor. A breaking change always bumps the major.
export function themeChain(id: string, root = 'themes'): string[] {
    const chain: string[] = [];
    while (true) {
        if (
            typeof id !== 'string' ||
            !identifier.test(id) ||
            chain.includes(id)
        ) {
            throw new Error(`Invalid or cyclic theme: ${id}`);
        }
        const path = resolve(root, id, 'theme.json');
        const manifest = JSON.parse(readFileSync(path, 'utf8'));
        const range = /^\^(\d+)\.(\d+)$/.exec(manifest?.api);
        const [major, minor] = themeApi.split('.');
        if (
            manifest?.id !== id ||
            typeof manifest.api !== 'string' ||
            typeof manifest.name !== 'string' ||
            !manifest.name.trim() ||
            typeof manifest.version !== 'string' ||
            !/^\d+\.\d+\.\d+$/.test(manifest.version) ||
            !range ||
            range[1] !== major ||
            Number(range[2]) > Number(minor) ||
            (manifest.extends !== undefined &&
                (id === 'default' || typeof manifest.extends !== 'string'))
        ) {
            throw new Error(
                `Invalid manifest or incompatible theme API: ${path}`,
            );
        }
        chain.push(id);
        if (id === 'default') return chain;
        id = manifest.extends ?? 'default';
    }
}

type Setting = { key: string; type?: string; removed?: true } & Record<
    string,
    unknown
>;

/**
 * The settings of a theme (docs/adr/0113), its parents' first. A child names a
 * key again to change single fields, or drops it with `"removed": true`; a
 * setting of another type starts afresh. The panel checks the result too.
 */
export function themeSettings(chain: string[], root = 'themes'): Setting[] {
    const merged = new Map<string, Setting>();
    for (const id of [...chain].reverse()) {
        const { settings = [] } = JSON.parse(
            readFileSync(resolve(root, id, 'theme.json'), 'utf8'),
        ) as { settings?: Setting[] };
        if (!Array.isArray(settings)) {
            throw new Error(`Invalid theme settings: ${id}`);
        }
        for (const item of settings) {
            const parent = merged.get(item?.key);
            if (item?.removed === true) {
                merged.delete(item.key);
                continue;
            }
            const setting =
                parent && (item.type ?? parent.type) === parent.type
                    ? { ...parent, ...item }
                    : item;
            const problem = settingProblem(setting);
            if (problem) {
                throw new Error(
                    `Invalid setting ${item?.key} of ${id}: ${problem}`,
                );
            }
            merged.set(item.key, setting);
        }
    }
    if (merged.size > 40) throw new Error('A theme has at most 40 settings');
    return [...merged.values()];
}

// What authors get wrong most often. App\\Domain\\Settings\\ThemeSettings decides.
function settingProblem(item: Setting): string | null {
    if (!item || !/^[a-z][a-z0-9_]{0,62}$/.test(item.key)) return 'key';
    if (!item.label) return 'label';
    if (
        item.cssVar !== undefined &&
        (item.type === 'text' ||
            typeof item.cssVar !== 'string' ||
            !/^--[a-z][a-z0-9-]{0,62}$/.test(item.cssVar))
    ) {
        return 'cssVar';
    }
    const value = item.default;
    const options = (item.options ?? []) as { value: unknown }[];
    const fits: Record<string, boolean> = {
        boolean: typeof value === 'boolean',
        color:
            value === null ||
            (typeof value === 'string' && /^#[0-9a-f]{6}$/i.test(value)),
        number: typeof value === 'number',
        range:
            typeof value === 'number' &&
            value >= Number(item.min) &&
            value <= Number(item.max),
        text: typeof value === 'string',
        select: options.some((option) => option.value === value),
        segmented: options.some((option) => option.value === value),
    };
    if (!(String(item.type) in fits)) return 'type';
    return fits[String(item.type)] ? null : 'default';
}

export function themePlugin(chain: string[]): Plugin {
    const base = resolve('themes/default');
    return {
        name: 'proxmotion-themes',
        enforce: 'pre',
        resolveId(source, importer) {
            // Also intercept the lazy page imports and relative exports in UI barrels.
            if (!source.endsWith('.vue') || !importer) return;
            if (source.startsWith('@default/')) {
                return resolve(
                    base,
                    source.slice('@default/'.length),
                ).replaceAll('\\', '/');
            }
            const file = resolve(dirname(importer), source);
            const prefix = base + sep;
            if (!file.startsWith(prefix)) return;
            const name = file.slice(prefix.length);
            for (const id of chain) {
                const candidate = resolve('themes', id, name);
                if (existsSync(candidate))
                    return candidate.replaceAll('\\', '/');
            }
        },
        load(id) {
            // The dev server asks for the stylesheet of a <link> as
            // app.css?direct: compare the path without its query, or that
            // request got app.css without the themes' @source lines and
            // every utility used only in themes/ was missing.
            const [file] = id.split('?');
            if (resolve(file) !== resolve('resources/css/app.css')) return;
            let css = readFileSync(file, 'utf8');
            for (const id of chain.slice(0, -1).reverse()) {
                if (existsSync(`themes/${id}/theme.css`)) {
                    this.addWatchFile(resolve(`themes/${id}/theme.css`));
                    css += `\n@import '../../themes/${id}/theme.css';`;
                }
            }
            return (
                css +
                chain.map((id) => `\n@source '../../themes/${id}';`).join('')
            );
        },
        generateBundle() {
            this.emitFile({
                type: 'asset',
                fileName: 'theme.json',
                source: JSON.stringify({
                    ...JSON.parse(
                        readFileSync(
                            resolve('themes', chain[0], 'theme.json'),
                            'utf8',
                        ),
                    ),
                    settings: themeSettings(chain),
                    id: chain[0],
                    api: themeApi,
                    admin_themes: true,
                    portable: process.env.THEME_PACKAGE === '1',
                }),
            });
        },
    };
}
