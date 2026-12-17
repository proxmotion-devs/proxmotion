import { resolve } from 'node:path';
import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import i18n from 'laravel-vue-i18n/vite';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig, lazyPlugins } from 'vite-plus';

import { themeChain, themePlugin } from './theme';

const theme = process.env.PANEL_THEME || 'default';
const chain = themeChain(theme);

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
    plugins: lazyPlugins(() => [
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
        watch: {
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                '**/vendor/**',
            ],
        },
    },
    test: {
        // An inherited view can have different child imports in each build.
        fsModuleCachePath: resolve('node_modules/.vitest-cache', theme),
        env: { PANEL_THEME: theme },
        environment: 'happy-dom',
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
