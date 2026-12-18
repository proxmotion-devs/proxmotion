import { existsSync, readdirSync, rmSync } from 'node:fs';
import { join, resolve } from 'node:path';
import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import i18n from 'laravel-vue-i18n/vite';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig, lazyPlugins } from 'vite-plus';
import type { Plugin } from 'vite';

import { themeChain, themePlugin } from './theme';

const theme = process.env.PANEL_THEME || 'default';
const chain = themeChain(theme);

/**
 * The default theme builds into public/build and the others into
 * public/build/themes/<theme>. Vite empties its output folder before a build,
 * so every `npm run build` of the default theme deleted Harbor and every other
 * built theme, and the Themes page then reported them missing. Empty
 * public/build for the default theme without its themes folder instead.
 */
function keepThemeBuilds(): Plugin {
    let ssr = false;

    return {
        name: 'proxmotion:keep-theme-builds',
        apply: 'build',
        configResolved(config) {
            ssr = Boolean(config.build.ssr);
        },
        buildStart() {
            const dir = resolve('public/build');

            if (theme !== 'default' || ssr || !existsSync(dir)) {
                return;
            }

            for (const entry of readdirSync(dir)) {
                if (entry !== 'themes') {
                    rmSync(join(dir, entry), { recursive: true, force: true });
                }
            }
        },
    };
}

// Vitest starts a Vite dev server, which laravel-vite-plugin refuses to run
// when `CI` is set. Tests still need the plugin (it provides the `@/` alias),
// so skip only that check, and only under Vitest.
if (process.env.VITEST) {
    process.env.LARAVEL_BYPASS_ENV_CHECK = '1';
}

export default defineConfig({
    ...(process.env.THEME_PACKAGE === '1' ? { base: './' } : {}),
    cacheDir: `node_modules/.vite/${theme}`,
    resolve: {
        alias: [
            {
                find: /^@proxmotion\/theme-sdk$/,
                replacement: resolve(
                    'resources/js/theme-sdk/index.ts',
                ).replaceAll('\\', '/'),
            },
            {
                find: /^@\/(pages|layouts|components)\//,
                replacement:
                    resolve('themes/default').replaceAll('\\', '/') + '/$1/',
            },
            {
                find: '@',
                replacement: resolve('resources/js').replaceAll('\\', '/'),
            },
        ],
    },
    // Emptied by keepThemeBuilds() instead, which keeps public/build/themes.
    ...(theme === 'default' ? { build: { emptyOutDir: false } } : {}),
    plugins: lazyPlugins(() => [
        keepThemeBuilds(),
        themePlugin(chain),
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts'],
            buildDirectory:
                theme === 'default' ? 'build' : `build/themes/${theme}`,
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
            ],
        }),
        inertia(),
        i18n(),
        tailwindcss(),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        wayfinder({
            formVariants: true,
        }),
    ]),
    // The dependency scan misses these (only lib/echo.ts imports them), so
    // they were bundled later and the changed hashes made open pages fail
    // with "Failed to fetch dynamically imported module".
    optimizeDeps: {
        include: ['laravel-echo', 'pusher-js'],
    },
    server: {
        // Inside a container Vite listens on 0.0.0.0 and laravel-vite-plugin
        // writes that address into public/hot. Browsers refuse to load from
        // 0.0.0.0 (ERR_ADDRESS_INVALID), so the page stayed blank; name the
        // address browsers reach instead (deploy/docker/compose.yml).
        ...(process.env.VITE_HMR_HOST
            ? { hmr: { host: process.env.VITE_HMR_HOST } }
            : {}),
        watch: {
            // A Docker Desktop bind mount (Windows, macOS) passes no file events into the
            // container, so edits were never seen and stale pages were served; poll there
            // (deploy/docker/compose.yml sets it).
            ...(process.env.VITE_USE_POLLING
                ? { usePolling: true, interval: 1000 }
                : {}),
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                '**/vendor/**',
                // Build output, logs, caches and tests: never part of a page, and
                // costly to poll through a bind mount.
                '**/public/**',
                '**/storage/**',
                '**/bootstrap/cache/**',
                '**/tests/**',
                '**/database/**',
                '**/app/**',
                '**/config/**',
            ],
        },
    },
    test: {
        // An inherited view can have different child imports in each build.
        fsModuleCachePath: resolve('node_modules/.vitest-cache', theme),
        env: { PANEL_THEME: theme },
        environment: 'happy-dom',
        // The SDK tests import or read its whole module graph: about 20 s through a
        // Docker Desktop bind mount, beyond the 5 s default.
        testTimeout: 60_000,
        include: [
            'resources/js/**/*.test.ts',
            'theme.test.ts',
            'theme-sdk.test.ts',
            'themeSdkCoverage.test.ts',
        ],
    },
    lint: {
        ignorePatterns: [
            'vendor/**',
            'node_modules/**',
            'public/**',
            'bootstrap/ssr/**',
            'tailwind.config.js',
            'resources/js/actions/**',
            'themes/default/components/ui/**',
            'resources/js/routes/**',
            'resources/js/wayfinder/**',
        ],
        options: {
            denyWarnings: true,
            typeAware: true,
        },
    },
    fmt: {
        printWidth: 80,
        tabWidth: 4,
        singleQuote: true,
        semi: true,
        singleAttributePerLine: false,
        htmlWhitespaceSensitivity: 'css',
        ignorePatterns: [
            '.github/**',
            'composer.json',
            'themes/default/components/ui/**',
            'resources/views/mail/*',
        ],
        sortTailwindcss: {
            functions: ['clsx', 'cn', 'cva'],
            stylesheet: 'resources/css/app.css',
        },
    },
});
