import { readFileSync, readdirSync } from 'node:fs';
import { dirname, relative, resolve, sep } from 'node:path';
import ts from 'typescript';
import { expect, it } from 'vite-plus/test';

const entry = resolve('resources/js/theme-sdk/index.ts');
const config = ts.readConfigFile('tsconfig.json', (file) =>
    ts.sys.readFile(file),
);
const { options } = ts.parseJsonConfigFileContent(
    config.config,
    ts.sys,
    process.cwd(),
);

function resolveImport(source: string, importer: string) {
    const file = ts.resolveModuleName(source, importer, options, ts.sys)
        .resolvedModule?.resolvedFileName;
    return file && resolve(file);
}

it('resolves the public SDK from a theme without exposing SDK subpaths', () => {
    const consumer = resolve('themes/harbor/pages/admin/Dashboard.vue');
    expect(resolveImport('@proxmotion/theme-sdk', consumer)).toBe(entry);
    expect(
        resolveImport('@proxmotion/theme-sdk/index', consumer),
    ).toBeUndefined();
});

it('keeps the independent example on public SDK imports', () => {
    const root = resolve('themes/compass');
    const views = readdirSync(root, {
        recursive: true,
        encoding: 'utf8',
    }).filter((file) => file.endsWith('.vue'));
    expect(views).toEqual(
        expect.arrayContaining(
            [
                'components/admin/ServerListToolbar.vue',
                'components/admin/Pagination.vue',
            ].map((file) => file.split('/').join(sep)),
        ),
    );
    for (const file of views) {
        const source = readFileSync(resolve(root, file), 'utf8').split(
            '</script>',
        )[0];
        const imports = ts
            .preProcessFile(source, true, true)
            .importedFiles.map((item) => item.fileName);
        expect(imports, file).toContain('@proxmotion/theme-sdk');
        for (const name of imports) {
            // Only another Compass SFC audited by this same loop may be imported locally.
            if (name.startsWith('.') && name.endsWith('.vue')) {
                const child = relative(
                    root,
                    resolve(dirname(resolve(root, file)), name),
                );
                expect(views, file).toContain(child);
                continue;
            }
            expect(
                ['vue', '@inertiajs/vue3', '@proxmotion/theme-sdk'],
                file,
            ).toContain(name);
        }
        expect(source, file).not.toMatch(
            /\b(?:fetch|router|usePoll|useHttp)\b/,
        );
    }
});

// Keep bootstrap, requests and subscriptions out of the entry point.
it('uses the SDK for formatting in migrated Default views', () => {
    const internal = [
        '@/lib/format',
        '@/composables/useFormatters',
        '@/composables/useDateTime',
    ];
    for (const file of [
        'themes/default/pages/admin/Dashboard.vue',
        'themes/default/components/servers/ServerStatsCards.vue',
    ]) {
        const path = resolve(file);
        const source = readFileSync(path, 'utf8').split('</script>')[0];
        const imports = ts
            .preProcessFile(source, true, true)
            .importedFiles.map(({ fileName }) => resolveImport(fileName, path))
            .filter(Boolean);
        expect(imports, file).toContain(entry);
        for (const name of internal) {
            expect(imports, file).not.toContain(resolveImport(name, path));
        }
    }
});

it('allows only explicit named re-exports in the SDK entry', () => {
    const source = ts.createSourceFile(
        entry,
        readFileSync(entry, 'utf8'),
        ts.ScriptTarget.Latest,
    );
    expect(source.statements.length).toBeGreaterThan(0);
    for (const statement of source.statements) {
        expect(
            ts.isExportDeclaration(statement) &&
                statement.moduleSpecifier !== undefined &&
                statement.exportClause !== undefined &&
                ts.isNamedExports(statement.exportClause),
            statement.getText(source),
        ).toBe(true);
    }
});

// Console styling belongs to the on-demand renderer, never the SDK entry.
const terminalStyle = '@xterm/xterm/css/xterm.css';
function lazyTerminalStyle(source: string, position: number) {
    const tree = ts.createSourceFile(
        'Terminal.ts',
        source,
        ts.ScriptTarget.Latest,
        true,
    );
    function visit(node: ts.Node): boolean {
        if (
            ts.isCallExpression(node) &&
            node.expression.kind === ts.SyntaxKind.ImportKeyword
        ) {
            const target = node.arguments[0];
            if (
                target &&
                ts.isStringLiteral(target) &&
                target.text === terminalStyle &&
                target.getStart() <= position &&
                position < target.end
            ) {
                return !!ts.findAncestor(node, ts.isFunctionLike);
            }
        }
        return ts.forEachChild(node, visit) || false;
    }
    return visit(tree);
}
it('requires the terminal stylesheet to load inside a function', () => {
    for (const [source, allowed] of [
        [`import '${terminalStyle}'`, false],
        [`void import('${terminalStyle}')`, false],
        [`async function connect(){await import('${terminalStyle}')}`, true],
    ] as const) {
        const [edge] = ts.preProcessFile(source, true, true).importedFiles;
        expect(lazyTerminalStyle(source, edge.pos)).toBe(allowed);
    }
});

// Follow local dependencies, including type imports, re-exports and dynamic imports.
// A view pulled in through a helper would couple every theme to that view.
it('keeps the SDK dependency graph inside the frontend core', () => {
    const visited = new Set<string>();
    const core = resolve('resources/js') + sep;
    const sdk = resolve('resources/js/theme-sdk') + sep;
    function check(file: string) {
        if (visited.has(file)) return;
        visited.add(file);
        const source = readFileSync(file, 'utf8');
        for (const { fileName: name, pos } of ts.preProcessFile(
            source,
            true,
            true,
        ).importedFiles) {
            const edge = file + ' imports ' + name;
            if (
                name === terminalStyle &&
                file === resolve('resources/js/screens/console/Terminal.ts')
            ) {
                expect(lazyTerminalStyle(source, pos), edge).toBe(true);
                continue;
            }
            expect(name, edge).not.toMatch(
                /^(?:@default\/|@\/(?:components|layouts|pages)\/)|\.(?:vue|css)(?:\?|$)/,
            );
            if (
                !name.startsWith('.') &&
                !name.startsWith('@/') &&
                !name.startsWith('@proxmotion/')
            )
                continue;
            const target = resolveImport(name, file);
            if (!target?.startsWith(core))
                throw new Error(edge + ' outside the frontend core');
            if (!file.startsWith(sdk) && target.startsWith(sdk))
                throw new Error(edge + ' back into the SDK');
            check(target);
        }
    }
    check(entry);
});
