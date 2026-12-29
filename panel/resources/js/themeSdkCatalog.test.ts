import { router } from '@inertiajs/vue3';
import { mount, enableAutoUnmount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { effectScope, type App } from 'vue';
import { installI18n } from '@/lib/i18n';
import Packages from '@/pages/admin/packages/Index.vue';
import {
    useOsTemplates,
    useTemplateScripts,
    useAppCatalog,
    useRecipeEditor,
    useAppPackage,
    type OsTemplatesProps,
    type TemplateScriptsProps,
    type RecipeEditorProps,
    type AppPackageProps,
    usePackageCatalog,
    type PackageCatalogProps,
} from '@proxmotion/theme-sdk';
import Templates from '@/pages/admin/os-templates/Index.vue';
import Scripts from '@/pages/admin/os-templates/Scripts.vue';
import Apps from '@/pages/admin/apps/Index.vue';
import Editor from '@/pages/admin/apps/Edit.vue';
import PackageReview from '@/pages/admin/apps/Package.vue';
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href.url??href"><slot/></a>',
    },
    usePoll: () => ({ start: vi.fn(), stop: vi.fn() }),
    setLayoutProps: vi.fn(),
    usePage: () => ({ props: { locale: 'en', errors: {} } }),
}));
const global = { plugins: [(app: App) => installI18n(app, 'en')] };
enableAutoUnmount(afterEach);
afterEach(() => vi.restoreAllMocks());

const props: PackageCatalogProps = {
    packages: [],
    placementGroups: [{ id: 2, name: 'Group', location: 'East' }],
    osTemplates: [{ id: 4, name: 'Linux', active: false }],
    firewallRulesets: [],
};
it('opens the package editor from the active theme', async () => {
    const page = mount(Packages, { props, global });
    await page
        .findAll('button')
        .find((b) => b.text().includes('Add package'))!
        .trigger('click');
    expect(document.body.textContent + page.text()).toContain('Linux');
});
it('keeps requests private and normalizes package restrictions', () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const c = usePackageCatalog(props);
    c.openForm(null);
    expect(c.form).not.toHaveProperty('submit');
    c.toggleGroup(2, true);
    c.toggleTemplate(4, true);
    c.form.name = 'Small';
    c.form.traffic_gb = '';
    c.submit();
    expect(post.mock.calls[0][1]).toMatchObject({
        name: 'Small',
        traffic_gb: null,
        reinstall_period_days: null,
        placement_group_ids: [2],
        os_template_ids: [4],
    });
    post.mock.calls[0][2]?.onStart?.({} as never);
    c.submit();
    expect(post).toHaveBeenCalledTimes(1);
    c.openForm(null);
    expect(c.form.os_template_ids).toEqual([]);
});

const templates: OsTemplatesProps = {
    section: 'vm',
    templates: [],
    proxmoxTemplates: [],
    systems: [],
    found: [],
    containerTemplates: [],
    containerArchives: [],
    iconPresets: [],
};
const scripts: TemplateScriptsProps = {
    template: {
        uuid: 't1',
        name: 'Ubuntu',
        platform: 'linux',
        kernel_family: 'linux',
    },
    scripts: [
        {
            event: 'provisioned',
            draft: 'echo draft',
            default: null,
            content: null,
            default_family: null,
            inputs: [],
            can_be_tried: true,
            critical: false,
            timeout_seconds: 60,
        },
    ],
    logs: {
        provisioned: [],
        addresses_changed: [],
        disk_resized: [],
        password_reset: [],
        hostname_changed: [],
        ssh_keys_changed: [],
    },
    customScripts: [],
    customLogs: {},
    servers: [{ value: 's1', label: 'host', hostname: 'host', test: false }],
    maxBytes: 500,
    canTrace: false,
};
const app = {
    name: 'Example',
    slug: 'demo',
    source: 'custom' as const,
    is_active: true,
    editable: true,
    installed: false,
    copied_from: null,
    upstream_version: null,
    modified: false,
    bundled_version: null,
    bundled_newer: false,
};
const recipe: RecipeEditorProps = {
    app,
    draft: null,
    published: null,
    versions: [],
    osVersions: [],
    systems: {
        slug: 'demo',
        platform: 'linux',
        suggested_ids: [],
        os_version_ids: [],
    },
    library: {},
    trials: [],
    testServers: [],
    trialInputs: [],
};
const review: AppPackageProps = {
    token: 'abc',
    package: {
        name: 'Example',
        slug: 'demo',
        category: 'web',
        description: { en: 'Demo' },
        files: ['recipe.yaml'],
        platform: 'linux',
        version: '1.0.0',
    },
    status: 'new',
    current: null,
    diff: '+ example',
};
it('renders template and script actions through the active theme', async () => {
    const view = mount(Templates, { props: templates, global });
    await view
        .findAll('button')
        .find((b) => b.text().includes('Add VM template'))!
        .trigger('click');
    expect(view.text() + document.body.textContent).toContain('Clone method');
    const script = mount(Scripts, {
        props: scripts,
        global: { ...global, stubs: { CodeEditor: true } },
    });
    expect(script.text()).toContain('After installation');
});
it('requires an eligible template version and keeps the form client private', () => {
    const api = useOsTemplates(templates);
    api.openForm(null);
    api.toggleGroup([1, 2], true);
    expect(api.groupState([1, 2])).toBe(true);
    expect(api.canSubmit.value).toBe(false);
    expect(api.form).not.toHaveProperty('submit');
});
it('requires the correct hostname and suppresses duplicate draft runs', () => {
    const scope = effectScope();
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const api = scope.run(() => useTemplateScripts(scripts))!;
    api.tryScript(scripts.scripts[0]);
    const old = api.draftRun.value!;
    old.confirm_hostname = 'host';
    api.tryOn.provisioned = null;
    expect(api.draftRun.value).toBeNull();
    expect(old.confirm_hostname).toBe('');
    api.tryOn.provisioned = 's1';
    api.tryScript(scripts.scripts[0]);
    const confirm = api.draftRun.value!;
    confirm.confirm_hostname = 'other';
    confirm.submit(vi.fn());
    expect(visit).not.toHaveBeenCalled();
    confirm.confirm_hostname = 'host';
    confirm.submit(vi.fn());
    confirm.submit(vi.fn());
    expect(visit).toHaveBeenCalledOnce();
    expect(visit.mock.calls[0][1]?.data).toMatchObject({
        server: 's1',
        trace: false,
        draft: true,
        confirm_hostname: 'host',
    });
    scope.stop();
});
it('renders app creation and the recipe editor without private routes', async () => {
    const props = { apps: [], osVersions: [] };
    const view = mount(Apps, { props, global });
    await view
        .findAll('button')
        .find((b) => b.text().includes('New app'))!
        .trigger('click');
    expect(view.text() + document.body.textContent).toContain('Slug');
    const api = useAppCatalog(props);
    api.openCreate();
    expect(api.createForm).not.toHaveProperty('post');
    const editor = mount(Editor, {
        props: recipe,
        global: { ...global, stubs: { CodeEditor: true } },
    });
    expect(editor.text()).toContain('Example');
});
it('ignores a stale version comparison and clears closed trial inputs', async () => {
    const scope = effectScope();
    const api = scope.run(() => useRecipeEditor(recipe))!;
    api.openTrial();
    api.trialForm.inputs = { key: 'temporary' };
    api.trialForm.server = 'another';
    expect(api.trialForm.inputs).toEqual({});
    api.trialForm.inputs = { key: 'temporary' };
    api.trialOpen.value = false;
    expect(api.trialForm.inputs).toEqual({});
    api.diffFrom.value = '1';
    api.diffTo.value = '2';
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(
        Response.json({ diff: 'old' }),
    );
    const pending = api.loadDiff();
    api.diffTo.value = '3';
    await pending;
    expect(api.diffText.value).toBeNull();
    scope.stop();
});
it('shows package differences and prevents duplicate or conflicting installations', async () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    useAppPackage({ ...review, status: 'conflict' }).install();
    expect(post).not.toHaveBeenCalled();
    const page = mount(PackageReview, { props: review, global });
    expect(page.text()).toContain('+ example');
    const button = page
        .findAll('button')
        .find((b) => b.text().includes('Install'))!;
    await button.trigger('click');
    await button.trigger('click');
    expect(post).toHaveBeenCalledOnce();
});
