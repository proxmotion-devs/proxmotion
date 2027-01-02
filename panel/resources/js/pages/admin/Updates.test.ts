import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { reactive, type App } from 'vue';
import { installI18n } from '@/lib/i18n';
import Updates from '@/pages/admin/Updates.vue';
import CompassUpdates from '../../../../themes/compass/pages/admin/Updates.vue';
import { useUpdates, type Props } from '@/screens/admin/Updates';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    usePage: () => ({ props: { locale: 'en', timezone: 'UTC' } }),
    // These mounts supply resolved props without an Inertia page context.
    Deferred: { template: '<slot />' },
    router: { reload: (...args: unknown[]) => reload(...args) },
}));
const reload = vi.fn();
beforeEach(() => {
    reload.mockClear();
});
const data: Props = {
    current: '1.0.0',
    channel: 'stable',
    configured: false,
    checked: '2026-12-15T00:00:00Z',
    failed: null,
    automatic: true,
    compose: false,
    history: [],
    channels: {
        stable: { entries: [], available: false },
        beta: {
            entries: [
                {
                    version: '1.0.1-beta.2',
                    channel: 'beta',
                    notes: '<b>Text only</b>',
                    notes_html: '<p>Text only</p>',
                    url: 'https://github.com/proxmotion-devs/proxmotion/releases/tag/v1.0.1-beta.2',
                },
            ],
            available: true,
            newer: ['1.0.1-beta.2'],
        },
    },
    preflight: [
        {
            key: 'disk',
            label: 'Disk space',
            status: 'failed',
            message:
                'Only :free GiB free under storage/; at least :needed GiB is needed.',
            replace: { free: '0.5', needed: '1.0' },
        },
    ],
    upgrades: [
        {
            id: 1,
            from: '0.9.0',
            to: '1.0.0',
            status: 'succeeded',
            migrations: 3,
            backup: 'b1',
            error: null,
            started_at: '2026-12-14T00:00:00Z',
            finished_at: '2026-12-14T00:01:00Z',
        },
    ],
    can: { backup: true },
};
it.each([Updates, CompassUpdates])(
    'shows an up-to-date target without a failure summary in each theme',
    (page) => {
        const view = mount(page, {
            props: {
                ...data,
                current: '1.0.7',
                target: null,
                channels: {
                    stable: {
                        entries: [
                            {
                                version: '1.0.7',
                                channel: 'stable',
                                url: 'https://github.com/proxmotion-devs/proxmotion/releases/tag/v1.0.7',
                                notes: '# Proxmotion 1.0.7',
                                notes_html:
                                    '<h1>Proxmotion 1.0.7</h1><ul><li>Fixed updates</li></ul>',
                            },
                        ],
                        available: false,
                        newer: [],
                    },
                },
                preflight: [
                    {
                        key: 'target',
                        label: 'Target version',
                        status: 'ok',
                        message:
                            'Up to date: no newer version on this channel.',
                        replace: {},
                    },
                ],
            },
            global: { plugins: [(app: App) => installI18n(app, 'en')] },
        });
        expect(view.get('[data-test="preflight-target"]').text()).toContain(
            'OK',
        );
        expect(view.text()).toContain(
            'Up to date: no newer version on this channel.',
        );
        expect(view.text()).not.toContain('Checks failed:');
        expect(view.findAll('[role="alert"]')).toHaveLength(0);
        expect(view.get('h3').text()).toBe('Proxmotion 1.0.7');
        expect(view.text()).toContain('Fixed updates');
        view.unmount();
    },
);
it.each([
    ['en', 'Updates'],
    ['tr', 'Güncellemeler'],
] as const)(
    'previews channels and host commands in %s',
    async (locale, title) => {
        const view = mount(Updates, {
            props: data,
            global: { plugins: [(app: App) => installI18n(app, locale)] },
        });
        expect(view.text()).toContain(title);
        expect(view.get('code').text()).toBe(
            'sudo proxmotion upgrade --stable --check',
        );
        const choose = async (label: string) =>
            view
                .findAll('button')
                .find((b) => b.text() === label)!
                .trigger('click');
        expect(view.find('#update-target').exists()).toBe(false);
        await view.get('#update-channel').setValue('beta');
        const panel = view.get('[role="tabpanel"]');
        expect(panel.get('summary').text()).toContain('1.0.1-beta.2');
        expect(panel.get('details').text()).toContain('Text only');
        expect(panel.find('details b').exists()).toBe(false);
        expect(view.find('#update-target').exists()).toBe(false);
        expect(reload).toHaveBeenCalledWith({
            only: ['preflight', 'target', 'agentPlan'],
            data: { channel: 'beta', target: '1.0.1-beta.2' },
        });
        expect(view.findAll('code')[1].text()).toBe(
            'sudo proxmotion upgrade --version 1.0.1-beta.2',
        );
        expect(view.get('#updates-notes').text()).toBe(
            locale === 'en' ? "What's new" : 'Yenilikler',
        );
        await choose('Docker Compose');
        expect(view.findAll('code')[1].text()).toBe(
            'bash install.sh upgrade --compose --version 1.0.1-beta.2',
        );
        await view.setProps({ failed: '2026-12-15T12:00:00Z' });
        expect(view.findAll('code')).toHaveLength(1);
        expect(view.props('channel')).toBe('stable');
        view.unmount();
    },
);

it.each([Updates, CompassUpdates])(
    'reviews a fix on the host channel without starting an install',
    async (page) => {
        const report = {
            enabled: true,
            checked: data.checked,
            failed: true,
            unknown: false,
            findings: [
                {
                    id: 'GHSA-abcd-abcd-abcd',
                    summary: '<img src=x>',
                    severity: 'high' as const,
                    packages: [
                        { ecosystem: 'npm', name: 'ws', version: '8.0.0' },
                    ],
                    fixed: '1.0.8',
                },
            ],
        };
        const view = mount(page, {
            props: {
                ...data,
                vulnerabilities: report,
                productNotices: [
                    {
                        key: 'qemu',
                        family: 'Proxmox VE',
                        title: 'QEMU',
                        total: 1,
                        checked: '2027-01-01T00:00:00Z',
                        failed: false,
                        series: [],
                        inventory: [],
                        items: [
                            {
                                id: 'CVE-2026-12345',
                                summary: 'Example notice',
                                severity: 'low',
                                ranges: ['qemu/qemu < 9'],
                                published: '2026-12-27',
                            },
                        ],
                    },
                ],
                channels: {
                    ...data.channels,
                    stable: {
                        entries: [],
                        available: true,
                        newer: ['1.0.9', '1.0.8'],
                    },
                },
            },
            global: { plugins: [(app: App) => installI18n(app, 'en')] },
        });
        const security = view
            .findAll('[role="tab"]')
            .find((button) => button.text().startsWith('Security'));
        if (security) await security.trigger('click');
        expect(view.text()).toContain('Check security now');
        const refresh = view.get('[data-test="refresh-security"]');
        await refresh.trigger('click');
        expect(refresh.attributes('disabled')).toBeDefined();
        expect(refresh.text()).toBe('Refreshing results…');
        const request = reload.mock.lastCall![0];
        expect(request.only).toEqual([
            'vulnerabilities',
            'hostSoftware',
            'productNotices',
        ]);
        request.onSuccess();
        request.onFinish();
        await view.vm.$nextTick();
        expect(view.text()).toContain('No changes since the last check.');
        await refresh.trigger('click');
        reload.mock.lastCall![0].onFinish();
        await view.vm.$nextTick();
        expect(view.text()).toContain('Could not refresh results.');
        expect(refresh.attributes('disabled')).toBeUndefined();
        expect(view.text()).toContain('every 15 minutes');
        await refresh.trigger('click');
        await view.setProps({
            vulnerabilities: { ...report, checked: '2027-01-01T00:00:00Z' },
        });
        reload.mock.lastCall![0].onSuccess();
        reload.mock.lastCall![0].onFinish();
        await view.vm.$nextTick();
        expect(view.text()).toContain('New results loaded.');
        const catalog = view.get('[data-test="product-catalog"]');
        expect(catalog.attributes('open')).toBeUndefined();
        expect(
            view
                .get('[data-test="vulnerabilities"]')
                .element.compareDocumentPosition(catalog.element) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        const search = view.get('[data-test="security-search"]');
        await search.setValue('CVE-2026-12345');
        expect(view.text()).toContain('Example notice');
        expect(view.text()).not.toContain('GHSA-abcd-abcd-abcd');
        await search.setValue('ws');
        expect(view.text()).not.toContain('Example notice');
        await search.setValue('');
        const block = view.get('[data-test="vulnerabilities"]');
        expect(block.text()).toContain('The check failed');
        expect(block.text()).toContain('High');
        expect(block.text()).toContain('<img src=x>');
        expect(block.find('img').exists()).toBe(false);
        expect(block.get('a').attributes('href')).toBe(
            'https://osv.dev/vulnerability/GHSA-abcd-abcd-abcd',
        );
        await block.get('[data-test="review-fix"]').trigger('click');
        expect(reload).toHaveBeenCalledWith(
            expect.objectContaining({
                data: { channel: 'stable', target: '1.0.8' },
            }),
        );
        expect(view.text()).toContain('--version 1.0.8');
        expect(view.find('input[type=password]').exists()).toBe(false);
        await view.setProps({
            vulnerabilities: {
                ...report,
                findings: [],
                failed: false,
                checked: null,
            },
        });
        expect(block.text()).toContain('Not checked yet.');
        await view.setProps({
            vulnerabilities: { ...report, findings: [], failed: false },
        });
        expect(block.text()).toContain(
            'No known vulnerabilities at the last check.',
        );
        view.unmount();
    },
);

const ready: Props = {
    ...data,
    target: '1.0.9',
    agentPlan: { status: 'signed', version: '1.0.9', plan: 'plan-id' },
    channels: {
        ...data.channels,
        stable: { entries: [], available: true, newer: ['1.0.9', '1.0.8'] },
    },
    preflight: [
        {
            key: 'extensions',
            label: 'Extensions',
            status: 'warning',
            message: 'Incompatible extension',
            replace: {},
        },
        {
            key: 'disk',
            label: 'Disk space',
            status: 'ok',
            message: 'Enough space',
            replace: {},
        },
    ],
};

function pageWith(props: Partial<Props> = {}) {
    return mount(Updates, {
        props: { ...ready, ...props },
        global: { plugins: [(app: App) => installI18n(app, 'en')] },
    });
}

it('posts the reviewed version only when the checks allow it', () => {
    const props = reactive<Props>({ ...ready });
    let model!: ReturnType<typeof useUpdates>;
    const wrapper = mount({
        setup() {
            model = useUpdates(props);
            return () => null;
        },
    });
    const { updateState, installForm, startUpgrade } = model;
    const post = vi.fn();
    vi.spyOn(installForm, 'post').mockImplementation(() => {
        post(installForm.data());
    });
    expect(model.tab.value).toBe('notes');
    expect(updateState.value).toBe('ready');
    expect(model.blockers.value).toEqual([]);
    model.choose('1.0.8');
    expect(updateState.value).toBe('checking');
    startUpgrade();
    expect(post).not.toHaveBeenCalled();
    props.agentPlan = undefined;
    expect(updateState.value).toBe('checking');
    props.preflight = undefined;
    props.agentPlan = { status: 'unsigned', version: '1.0.8' };
    expect(updateState.value).toBe('checking');
    props.preflight = data.preflight;
    expect(updateState.value).toBe('unsigned');
    props.agentPlan = { status: 'unavailable' };
    expect(updateState.value).toBe('setup');
    props.agentPlan = { status: 'signed', version: '1.0.8', plan: 'new-plan' };
    expect(updateState.value).toBe('blocked');
    props.preflight = ready.preflight;
    expect(updateState.value).toBe('ready');
    installForm.password = 'secret';
    expect(installForm.confirm_version).toBe('');
    startUpgrade();
    expect(post).toHaveBeenCalledTimes(1);
    expect(post).toHaveBeenCalledWith({
        target: '1.0.8',
        confirm_version: '1.0.8',
        password: 'secret',
        plan: 'new-plan',
        channel: 'stable',
    });
    props.agentPlan = undefined;
    for (const status of ['queued', 'running']) {
        props.hostUpgrade = { target: '1.0.8', status, observation: null };
        expect(model.upgrading.value).toBe(true);
        expect(updateState.value).toBe('upgrading');
    }
    model.target.value = null;
    expect(updateState.value).toBe('none');
    expect(model.upgrading.value).toBe(true);
    props.hostUpgrade = {
        target: '1.0.8',
        status: 'succeeded',
        observation: null,
    };
    expect(model.upgrading.value).toBe(false);
    wrapper.unmount();
});

it('keeps the card visible with advanced controls folded away', async () => {
    const view = pageWith();
    const card = view.get('#upgrade-review');
    expect(card.text()).toContain('1.0.0');
    expect(card.text()).toContain('Check for updates');
    const action = card.get('[data-test="managed-upgrade"] button');
    expect(action.text()).toBe('Update to 1.0.9');
    expect(action.attributes('disabled')).toBeUndefined();
    const sections = card.findAll('details');
    expect(sections.map((section) => section.get('summary').text())).toEqual([
        'Other versions and channels',
        'Update from the command line',
    ]);
    for (const section of sections) {
        expect(section.attributes('open')).toBeUndefined();
    }
    await card.get('[data-test="update-target"]').setValue('1.0.8');
    expect(action.text()).toBe('Checking…');
    expect(action.attributes('disabled')).toBeDefined();
    expect(reload).toHaveBeenCalledWith(
        expect.objectContaining({
            data: { channel: 'stable', target: '1.0.8' },
        }),
    );
    await view.setProps({ agentPlan: { status: 'signed', version: '1.0.8' } });
    expect(action.text()).toBe('Update to 1.0.8');
    await card.get('#update-channel').setValue('rc');
    expect(card.text()).toContain('Proxmotion is up to date');
    await view.setProps({ checked: null });
    expect(card.text()).toContain('Not checked for updates yet');
    expect(card.find('[data-test="managed-upgrade"] button').exists()).toBe(
        false,
    );
    view.unmount();
});

it('shows blockers on the card and all checks above the tabs', async () => {
    const view = pageWith({
        preflight: [
            ...ready.preflight!.slice(0, 1),
            ...data.preflight!,
            {
                key: 'backup',
                label: 'Panel backup',
                status: 'warning',
                message: 'No verified backup',
                replace: {},
            },
        ],
    });
    const card = view.get('#upgrade-review');
    const action = card.get('[data-test="managed-upgrade"] button');
    expect(action.text()).toBe('Update to 1.0.9');
    expect(action.attributes('disabled')).toBeDefined();
    const blockers = card.get('[role="alert"]');
    expect(action.attributes('aria-describedby')).toBe(
        blockers.attributes('id'),
    );
    expect(blockers.text()).toContain('Only 0.5 GiB free');
    expect(blockers.text()).toContain('Panel backup');
    expect(blockers.text()).toContain('No verified backup');
    expect(blockers.get('a').text()).toBe('Open panel backups');
    expect(card.text()).not.toContain('Incompatible extension');
    const checks = view.get('details[data-test="update-preflight"]');
    expect(checks.attributes('open')).toBeUndefined();
    expect(checks.get('summary').text()).toBe('All checks before the upgrade');
    expect(checks.text()).toContain('Incompatible extension');
    expect(checks.text()).toContain('No verified backup');
    await view.setProps({ can: { backup: false } });
    expect(card.find('a').exists()).toBe(false);
    view.unmount();
});

it('keeps setup steps independent of the CLI preview', async () => {
    const view = pageWith({ agentPlan: { status: 'unavailable' } });
    const setup = view.get('[data-test="managed-upgrade"]');
    expect(setup.text()).toContain(
        'One-click updates are not set up on this server yet.',
    );
    expect(setup.get('ol li code').text()).toBe(
        'sudo bash install.sh --with-agent',
    );
    await view.setProps({ compose: true });
    expect(setup.text()).toContain('.env');
    expect(setup.findAll('ol li code').map((line) => line.text())).toEqual([
        'COMPOSE_PROFILES=updater',
        'docker compose up -d',
    ]);
    await view.setProps({
        agentPlan: { status: 'unsigned', version: '1.0.9' },
    });
    expect(setup.text()).toContain('--verify-release --version 1.0.9');
    expect(setup.find('ol').exists()).toBe(false);
    view.unmount();
});

it('links tabs to their panel and navigates by keyboard', async () => {
    const view = pageWith({
        history: [{ version: '0.8.0', seen: data.checked! }],
        failed: data.checked,
        channel: null,
    });
    const tabs = view.get('[role="tablist"]').findAll('button[role="tab"]');
    const panel = view.get('[role="tabpanel"]');
    expect(tabs.map((button) => button.text())).toEqual([
        "What's new",
        'Security',
        'History',
    ]);
    const selected = (index: number) => {
        tabs.forEach((button, i) => {
            expect(button.attributes('aria-selected')).toBe(
                String(i === index),
            );
            expect(button.attributes('tabindex')).toBe(
                i === index ? '0' : '-1',
            );
        });
        expect(tabs[index].attributes('aria-controls')).toBe(
            panel.attributes('id'),
        );
        expect(panel.attributes('aria-labelledby')).toBe(
            tabs[index].attributes('id'),
        );
        expect(view.findAll('[role="alert"]')).toHaveLength(2);
        expect(view.find('#upgrade-review').exists()).toBe(true);
    };
    selected(0);
    await tabs[0].trigger('keydown', { key: 'ArrowRight' });
    selected(1);
    await tabs[1].trigger('keydown', { key: 'End' });
    selected(2);
    expect(panel.get('[data-test="update-history"]').text()).toContain(
        '0.9.0 → 1.0.0',
    );
    expect(panel.text()).toContain('0.8.0');
    await tabs[2].trigger('keydown', { key: 'Home' });
    selected(0);
    await tabs[0].trigger('keydown', { key: 'ArrowLeft' });
    selected(2);
    view.unmount();
});

it('counts component and host findings in Security', async () => {
    const view = pageWith({
        vulnerabilities: {
            enabled: true,
            checked: data.checked,
            failed: false,
            unknown: false,
            findings: [
                {
                    id: 'component',
                    summary: 'Component issue',
                    severity: 'high',
                    packages: [],
                    fixed: null,
                },
            ],
        },
        hostSoftware: {
            enabled: true,
            compose: false,
            checked: data.checked,
            failed: null,
            software: [],
            offered: [],
            remediated: [],
            findings: [
                {
                    id: 'host',
                    name: 'PHP',
                    product: 'php',
                    cve: null,
                    summary: 'Host issue',
                    severity: 'medium',
                    published: null,
                    fixed: null,
                    applies: 'potential',
                    url: 'https://example.org/advisory',
                },
            ],
        },
    });
    const security = view.get('#updates-security');
    expect(security.text()).toContain('2');
    expect(view.text()).not.toContain('Component issue');
    await security.trigger('click');
    expect(view.get('[data-test="vulnerabilities"]').text()).toContain(
        'Component issue',
    );
    expect(view.get('[data-test="host-software"]').text()).toContain(
        'Host issue',
    );
    view.unmount();
});
