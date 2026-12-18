// @vitest-environment node
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, resolve, relative, sep } from 'node:path';
import ts from 'typescript';
import { parse } from 'vue/compiler-sfc';
import { expect, it } from 'vite-plus/test';
import { screens, shared } from './resources/js/themeCoverage';

const root = resolve('themes/default');
const pages = resolve(root, 'pages');
const sdk = '@proxmotion/theme-sdk';
const paths = (dir: string) =>
    readdirSync(dir, { recursive: true, encoding: 'utf8' })
        .filter((f) => f.endsWith('.vue'))
        .map((f) => f.split(sep).join('/'))
        .sort();
const short = (path: string) => relative(root, path).split(sep).join('/');
const cache = new Map<string, string>();
function read(file: string) {
    if (!cache.has(file)) cache.set(file, readFileSync(file, 'utf8'));
    return cache.get(file)!;
}
function local(importer: string, name: string) {
    const path = name.startsWith('@/')
        ? resolve(root, name.slice(2))
        : name.startsWith('@default/')
          ? resolve(root, name.slice(9))
          : resolve(dirname(importer), name);
    return [path + '.ts', path + '.vue', path + '/index.ts', path].find(
        (file) => cache.has(file) || existsSync(file),
    );
}

type ModuleInfo = {
    children: string[];
    privateImports: string[];
    exports: string[];
    fields: string[];
};
const modules = new Map<string, ModuleInfo>();
function inspect(file: string, independent: boolean) {
    const key = String(independent) + file;
    const cached = modules.get(key);
    if (cached) return cached;
    const body = read(file);
    const component = file.endsWith('.vue')
        ? parse(body, { filename: file })
        : null;
    const descriptor = component?.descriptor;
    const blocks = descriptor
        ? [
              descriptor.script,
              descriptor.scriptSetup,
              ...descriptor.customBlocks.filter(
                  (block) => block.type.toLowerCase() === 'script',
              ),
          ]
        : [];
    const script = descriptor
        ? blocks.map((block) => block?.content ?? '').join('\n')
        : body;
    const tree = ts.createSourceFile(
        file,
        script,
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.TS,
    );
    const info: ModuleInfo = {
        children: [],
        privateImports: [],
        exports: [],
        fields: [],
    };
    const debt = (reason: string) => info.privateImports.push(reason);
    if (component?.errors.length) debt('invalid Vue component');
    if (blocks.some((block) => block?.src) || descriptor?.template?.src)
        debt('external Vue source');
    function edge(name: string, names: string[]) {
        if (name === sdk) {
            info.exports.push(...names);
            return;
        }
        if (name === 'vue') return;
        if (name === '@inertiajs/vue3') {
            for (const item of names)
                if (
                    ![
                        'Head',
                        'Link',
                        'Deferred',
                        'WhenVisible',
                        'InfiniteScroll',
                    ].includes(item)
                )
                    debt(name + ':' + item);
            return;
        }
        if (
            name.startsWith('.') ||
            /^(@default\/|@\/(components|layouts|pages)\/)/.test(name)
        ) {
            const target = local(file, name);
            if (
                !target ||
                !target.startsWith(
                    (independent ? resolve('themes/compass') : root) + sep,
                )
            ) {
                debt(name);
                return;
            }
            // Generated shadcn primitives are presentation dependencies.
            if (!short(target).startsWith('components/ui/'))
                info.children.push(target);
        } else if (
            independent ||
            name.startsWith('@/') ||
            name.startsWith('@proxmotion/') ||
            ['axios', 'laravel-echo'].includes(name)
        ) {
            debt(name + (names.length ? ':' + names.sort().join(',') : ''));
        }
    }
    function visit(node: ts.Node) {
        if (
            ts.isTypeAliasDeclaration(node) &&
            node.name.text === 'Props' &&
            ts.isTypeLiteralNode(node.type)
        ) {
            for (const field of node.type.members) {
                if (ts.isPropertySignature(field))
                    info.fields.push(
                        field.name.getText(tree) +
                            (field.questionToken ? '?' : ''),
                    );
            }
        }
        if (ts.isImportDeclaration(node) || ts.isExportDeclaration(node)) {
            const spec = node.moduleSpecifier;
            if (spec && ts.isStringLiteral(spec)) {
                const clause = ts.isImportDeclaration(node)
                    ? node.importClause?.namedBindings
                    : node.exportClause;
                const names =
                    clause &&
                    (ts.isNamedImports(clause) || ts.isNamedExports(clause))
                        ? clause.elements.map(
                              (item) => (item.propertyName ?? item.name).text,
                          )
                        : [];
                if (ts.isImportDeclaration(node) && node.importClause?.name)
                    names.push('default');
                if (clause && ts.isNamespaceImport(clause)) names.push('*');
                edge(spec.text, names);
            }
        }
        if (
            ts.isNewExpression(node) &&
            ['WebSocket', 'XMLHttpRequest'].includes(
                node.expression.getText(tree),
            )
        )
            debt('direct request');
        if (ts.isCallExpression(node)) {
            const callee = node.expression.getText(tree);
            if (callee === 'import' || callee === 'require') {
                const arg = node.arguments[0];
                if (arg && ts.isStringLiteralLike(arg)) edge(arg.text, ['*']);
                else debt('computed import');
            }
            if (
                /^(?:(?:window|globalThis)\.)?(?:fetch|router\.\w+|axios\.\w+|useHttp|usePoll)$/.test(
                    callee,
                )
            )
                debt(callee);
        }
        if (
            ts.isImportTypeNode(node) &&
            ts.isLiteralTypeNode(node.argument) &&
            ts.isStringLiteral(node.argument.literal)
        )
            edge(node.argument.literal.text, []);
        ts.forEachChild(node, visit);
    }
    visit(tree);
    if (
        /\b(?:new\s+(?:WebSocket|XMLHttpRequest)|(?:fetch|router\.\w+)\s*\()/.test(
            descriptor?.template?.content ?? '',
        )
    )
        debt('direct request');
    if (/(?:['"]\/admin(?:\/|[?'"\x60])|\x60\/admin\/)/.test(body))
        debt('literal admin path');
    modules.set(key, info);
    return info;
}

function dependencies(entry: string, independent = false) {
    const visited = new Map<string, ModuleInfo>();
    function walk(file: string) {
        if (visited.has(file)) return;
        const info = inspect(file, independent);
        visited.set(file, info);
        info.children.forEach(walk);
    }
    walk(entry);
    return visited;
}
function violations(graph: Map<string, ModuleInfo>) {
    return [...graph].flatMap(([file, info]) =>
        info.privateImports.map((item) => short(file) + ' → ' + item),
    );
}

it('accounts for each Inertia page once and checks replacement evidence', () => {
    expect(screens.map((row) => row.page + '.vue').sort()).toEqual(
        paths(pages),
    );
    const sharedViews = shared.map((row) => row.view);
    expect(new Set(sharedViews).size).toBe(shared.length);
    // Keep the baseline even if an inventory row and its snapshot are removed together.
    expect(sharedViews).toEqual(
        expect.arrayContaining([
            'layouts/AppLayout.vue',
            'layouts/AuthLayout.vue',
            'layouts/settings/Layout.vue',
            'components/admin/ServerQuickFind.vue',
            'components/admin/alerts/AlertBell.vue',
            'components/admin/ServerListToolbar.vue',
            'components/admin/Pagination.vue',
            'components/UnsavedChangesGuard.vue',
            'components/UserMenuContent.vue',
            'components/admin/TypedConfirmDialog.vue',
        ]),
    );
    for (const view of paths(resolve('themes/compass'))) {
        const file = resolve('themes/compass', view);
        expect(violations(dependencies(file, true)), file).toEqual([]);
    }
    const sdkSource = read(resolve('resources/js/theme-sdk/index.ts'));
    expect(read(resolve('resources/js/app.ts'))).toMatch(
        /pages:\s*['"]\.\.\/\.\.\/themes\/default\/pages['"]/,
    );
    for (const row of [...screens, ...shared]) {
        const file = resolve(
            root,
            'page' in row ? 'pages/' + row.page + '.vue' : row.view,
        );
        expect(existsSync(file), file).toBe(true);
        expect(row.scope.trim(), file).not.toBe('');
        expect(row.state, file).toBe('covered');
        if (row.state === 'private') continue;
        if ('page' in row) {
            const used = [...dependencies(file).values()].flatMap(
                (module) => module.exports,
            );
            for (const name of row.sdk) expect(used, file).toContain(name);
        }
        expect(row.tests.length, file).toBeGreaterThan(0);
        for (const name of row.sdk)
            expect(sdkSource).toMatch(new RegExp('\\b' + name + '\\b'));
        for (const test of row.tests) expect(existsSync(test), test).toBe(true);
        if (row.fixture) {
            const fixture = resolve(row.fixture);
            expect(fixture.startsWith(resolve('themes/compass') + sep)).toBe(
                true,
            );
            expect(violations(dependencies(fixture, true)), fixture).toEqual(
                [],
            );
        }
        if (row.state === 'covered') {
            expect(row.fixture).toBeTruthy();

            const graph = dependencies(file);
            expect(violations(graph), file).toEqual([]);
            const proof = dependencies(resolve(row.fixture), true);
            for (const name of row.sdk) {
                for (const source of [graph, proof])
                    expect(
                        [...source.values()].flatMap((info) => info.exports),
                        file,
                    ).toContain(name);
            }
        }
    }
});
it('guards transitive private dependencies and reports remaining page work by phase', async () => {
    const report: string[] = [];
    const debt = new Map<string, string[]>();
    for (const row of [...screens, ...shared]) {
        const path = 'page' in row ? 'pages/' + row.page + '.vue' : row.view;
        const graph = dependencies(resolve(root, path));
        const children: string[] = [];
        const used = new Set<string>();
        for (const [file, info] of graph) {
            for (const name of info.exports) used.add(name);
            if (info.privateImports.length) {
                debt.set(short(file), [...new Set(info.privateImports)].sort());
                if (file !== resolve(root, path)) children.push(short(file));
            }
        }
        // Keep the audit readable in CI even when the test runner hides stdout.
        report.push(
            '',
            ('page' in row ? 'Phase ' + row.phase : 'Shared') +
                ' | ' +
                path +
                ' | ' +
                row.state,
            row.scope,
        );
        if ('page' in row) {
            const controller = resolve(
                'resources/js/screens',
                row.page + '.ts',
            );
            const inputs = existsSync(controller)
                ? inspect(controller, false)
                : undefined;
            report.push(
                'Inputs: ' +
                    (inputs?.fields.length
                        ? inputs.fields.join(', ')
                        : 'shared context or local props'),
            );
            const actions =
                inputs?.privateImports.filter((item) =>
                    /^@\/(routes|actions)\//.test(item),
                ) ?? [];
            if (actions.length)
                report.push('Controller routes: ' + actions.sort().join(' | '));
            const test = 'resources/js/pages/' + row.page + '.test.ts';
            if (existsSync(test)) report.push('Page test: ' + test);
        }
        if (used.size)
            report.push('SDK imports: ' + [...used].sort().join(', '));
        if (children.length)
            report.push(
                'Children with private dependencies: ' +
                    children.sort().join(', '),
            );
    }
    function count(rows: readonly { state: string }[]) {
        return (
            rows.filter((row) => row.state === 'covered').length +
            '/' +
            rows.length +
            ' covered, ' +
            rows.filter((row) => row.state === 'partial').length +
            ' partial, ' +
            rows.filter((row) => row.state === 'private').length +
            ' private'
        );
    }
    report.unshift('Pages: ' + count(screens), 'Shared: ' + count(shared));
    expect([...debt.entries()]).toEqual([]);
    report.push('', 'Private dependencies by view');
    for (const file of [...debt.keys()].sort())
        report.push(file + ' → ' + debt.get(file)!.join(' | '));
    await expect(report.join('\n') + '\n').toMatchFileSnapshot(
        './theme-private-imports.txt',
    );
});
it.each([
    "import '@/screens/admin/Help'",
    "fetch('/secret')",
    "import {router} from '@inertiajs/vue3'",
    "import('@default/components/AppLogo.vue')",
    'import(variable)',
])('rejects independent view access through %s', (source) => {
    const file = resolve('themes/compass/negative-' + modules.size + '.ts');
    cache.set(file, source);
    try {
        expect(violations(dependencies(file, true))).not.toEqual([]);
    } finally {
        cache.delete(file);
    }
});

it('rejects a private route hidden behind a local dynamic re-export', () => {
    const file = resolve('themes/compass/rejected.vue');
    const helper = resolve('themes/compass/rejected.ts');
    cache.set(file, "<script setup>import('./rejected.ts')</script>");
    cache.set(helper, "export {index} from '@/routes/admin/servers'");
    try {
        expect(inspect(helper, true).privateImports).toContain(
            '@/routes/admin/servers:index',
        );
        expect(violations(dependencies(file, true)).join(' ')).toContain(
            '@/routes/admin/servers:index',
        );
    } finally {
        cache.delete(file);
        cache.delete(helper);
    }
});

it.each([
    "<template><div/></template><SCRIPT>import '@/screens/admin/Help'</SCRIPT>",
    '<script lang="ts">import \'@/screens/admin/Help\'</script><script setup lang="ts">const ok=true</script>',
    '<template><button @click="router.post(\'/secret\')">Go</button></template>',
    "<template><div/></template><script src='./other.ts'></script>",
    "<script setup>new WebSocket('wss://example.test')</script>",
    '<script setup>const unfinished = true',
])('rejects unsafe or incomplete Vue fixtures: %s', (source) => {
    const file = resolve('themes/compass/rejected-' + modules.size + '.vue');
    cache.set(file, source);
    try {
        expect(violations(dependencies(file, true))).not.toEqual([]);
    } finally {
        cache.delete(file);
    }
});
