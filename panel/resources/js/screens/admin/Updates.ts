import { router, useForm } from '@inertiajs/vue3';
import { h, ref, computed, watch, onUnmounted } from 'vue';
import { useDateTime } from '@/composables/useDateTime';
import { serverNow } from '@/lib/serverClock';
import { releaseNotesNodes } from '@/lib/releaseNotes';
import { check, install } from '@/routes/admin/updates';

export const labels = {
    stable: 'Stable',
    rc: 'Release candidate',
    beta: 'Beta',
} as const;
type Channel = keyof typeof labels;
type Release = {
    version: string;
    channel: Channel;
    url: string;
    notes: string;
    notes_html?: string;
};
const severity = {
    critical: { label: 'Critical', tone: 'danger' },
    high: { label: 'High', tone: 'danger' },
    medium: { label: 'Medium', tone: 'warning' },
    low: { label: 'Low', tone: 'neutral' },
    unknown: { label: 'Unknown', tone: 'neutral' },
} as const;
type Severity = keyof typeof severity;
export type RemediatedAdvisory = {
    id: string;
    cve: string | null;
    name: string;
    on: string;
};
export type SupportPeriod = {
    cycle: string;
    latest: string | null;
    ends: string | null;
    supported: boolean;
    behind: boolean;
};
export type HostSoftwareReport = {
    enabled: boolean;
    compose: boolean;
    checked: string | null;
    failed: string | null;
    software: {
        product: string;
        name: string;
        version: string | null;
        support: SupportPeriod | null;
        compared: boolean;
        open: number;
        guidance: string;
    }[];
    offered: { name: string; support: SupportPeriod | null }[];
    findings: {
        id: string;
        cve: string | null;
        name: string;
        product: string;
        summary: string;
        severity: Severity;
        published: string | null;
        fixed: string | null;
        fixedOn?: string | null;
        applies: 'applicable' | 'potential' | 'unknown';
        url: string;
    }[];
    remediated: RemediatedAdvisory[];
};
export const appliesLabels = {
    applicable: 'Applies',
    potential: 'May apply',
    unknown: 'Unknown',
} as const;
const appliesTones = {
    applicable: 'danger',
    potential: 'warning',
    unknown: 'neutral',
} as const;
const vendorNotes: Record<string, string> = {
    cpanel: 'https://docs.cpanel.net/changelogs/',
    plesk: 'https://docs.plesk.com/en/release-notes/',
    windows: 'https://msrc.microsoft.com/update-guide/',
    'windows-client': 'https://msrc.microsoft.com/update-guide/',
    freebsd: 'https://www.freebsd.org/security/advisories/',
    netbsd: 'https://www.netbsd.org/support/security/',
    openbsd: 'https://www.openbsd.org/errata.html',
    ubuntu: 'https://ubuntu.com/security/notices',
    debian: 'https://www.debian.org/security/',
    rhel: 'https://access.redhat.com/security/security-updates/',
    pve: 'https://pve.proxmox.com/wiki/Roadmap',
    qemu: 'https://www.qemu.org/download/',
    kernel: 'https://www.kernel.org/',
    php: 'https://www.php.net/ChangeLog-8.php',
    redis: 'https://github.com/redis/redis/releases',
    nginx: 'https://nginx.org/en/security_advisories.html',
};
type CatalogProduct = {
    releases?: string;
    key: string;
    family: string;
    title: string;
    checked: string | null;
    failed: boolean;
    total: number | null;
    inventory: {
        node: string;
        package: string;
        version: string;
        candidate: string | null;
    }[];
    series: { branch: string; latest: string; date: string }[];
    items: {
        id: string;
        summary: string;
        published: string;
        severity: Severity;
        ranges: string[];
    }[];
};
export type Props = {
    productNotices?: CatalogProduct[];
    hostSoftware?: HostSoftwareReport;
    vulnerabilities?: {
        remediated?: RemediatedAdvisory[];
        enabled: boolean;
        checked: string | null;
        unknown: boolean;
        failed: boolean;
        findings: {
            id: string;
            summary: string;
            severity: keyof typeof severity;
            packages: { name: string; ecosystem: string; version: string }[];
            fixed: string | null;
            cve?: string | null;
            published?: string | null;
        }[];
    };
    current: string;
    channel: Channel | null;
    configured: boolean;
    automatic: boolean;
    compose: boolean;
    checked: string | null;
    failed: string | null;
    channels: Partial<
        Record<
            Channel,
            { entries: Release[]; available: boolean; newer?: string[] }
        >
    >;
    history: { version: string; seen: string }[];
    target?: string | null;
    preflight?: PreflightCheck[];
    upgrades?: PanelUpgradeRow[];
    can?: { backup: boolean; monitoring?: string | null };
    agentPlan?: { status: string; plan?: string; version?: string };
    hostUpgrade?: {
        target: string;
        status: string;
        observation: { phase?: string; logs?: string[] } | null;
    } | null;
};
export type PreflightStatus = 'ok' | 'warning' | 'failed';
export type UpdateState =
    | 'none'
    | 'upgrading'
    | 'checking'
    | 'ready'
    | 'blocked'
    | 'setup'
    | 'unsigned';
export type PreflightCheck = {
    key: string;
    label: string;
    status: PreflightStatus;
    message: string;
    replace: Record<string, string>;
};
export type PanelUpgradeRow = {
    id: number;
    from: string | null;
    to: string;
    status: 'running' | 'succeeded' | 'failed';
    migrations: number;
    backup: string | null;
    error: string | null;
    started_at: string;
    finished_at: string | null;
};
export const preflightTones = {
    ok: 'success',
    warning: 'warning',
    failed: 'danger',
} as const;
export const upgradeTones = {
    running: 'progress',
    succeeded: 'success',
    failed: 'danger',
} as const;
export const upgradeLabels = {
    running: 'Running',
    succeeded: 'Succeeded',
    failed: 'Failed',
} as const;
const hostUpgradeLabels: Record<string, string> = {
    queued: 'Queued',
    ...upgradeLabels,
};

/** How a support period reads: a label (English key) and its tone. */
export function supportOf(period: SupportPeriod | null) {
    const soon =
        period?.ends != null &&
        new Date(period.ends).getTime() - serverNow() < 180 * 86400000;
    return {
        ends: period?.ends ?? null,
        latest: period?.latest ?? null,
        behind: period?.behind ?? false,
        ...(period === null
            ? ({ label: 'Unknown', tone: 'neutral' } as const)
            : !period.supported
              ? ({ label: 'No longer supported', tone: 'danger' } as const)
              : soon
                ? ({ label: 'Support ends soon', tone: 'warning' } as const)
                : ({ label: 'Supported', tone: 'success' } as const)),
    };
}

export type HostSoftwareView = NonNullable<
    ReturnType<typeof useUpdates>['hostSoftware']['value']
>;

export function useUpdates(props: Props) {
    const releaseNotes = (release: Release) =>
        h('div', {}, releaseNotesNodes(release.notes_html ?? '', release.url));
    const selected = ref<Channel>(props.channel ?? 'stable');
    const tab = ref<'notes' | 'security' | 'history'>('notes');
    const target = ref<string | null>(props.target ?? null);
    const docker = ref(props.compose);
    const result = computed(() => props.channels[selected.value]);
    const latest = computed(() => result.value?.entries[0]);
    const form = useForm({});
    const installForm = useForm({
        target: '',
        channel: '',
        plan: '',
        confirm_version: '',
        password: '',
    });
    const upgrading = computed(() =>
        ['queued', 'running'].includes(props.hostUpgrade?.status ?? ''),
    );
    const blockers = computed(() =>
        (props.preflight ?? []).filter(
            // An incompatible extension is reported but does not block upgrades.
            (item) => item.status !== 'ok' && item.key !== 'extensions',
        ),
    );
    const canInstall = computed(
        () =>
            props.agentPlan?.status === 'signed' &&
            props.agentPlan.version === target.value &&
            !!props.preflight?.length &&
            !blockers.value.length &&
            !upgrading.value,
    );
    const updateState = computed<UpdateState>(() => {
        if (!target.value) return 'none';
        if (upgrading.value) return 'upgrading';
        const plan = props.agentPlan;
        if (
            plan === undefined ||
            props.preflight === undefined ||
            (plan.version !== undefined && plan.version !== target.value)
        )
            return 'checking';
        if (plan.status === 'unsigned') return 'unsigned';
        if (plan.status !== 'signed') return 'setup';
        return canInstall.value ? 'ready' : 'blocked';
    });
    const setupSteps = computed(() =>
        props.compose
            ? ['COMPOSE_PROFILES=updater', 'docker compose up -d']
            : ['sudo bash install.sh --with-agent'],
    );
    /** Why the selected version cannot be installed from this page; null when it can or while loading. */
    const installHint = computed<string | null>(() => {
        if (canInstall.value || props.agentPlan === undefined) return null;
        if (upgrading.value) return null;
        if (!target.value) return 'There is no newer version to install.';
        // Still the answer for the version chosen before, until the reload brings the new one.
        if (
            props.agentPlan.version !== undefined &&
            props.agentPlan.version !== target.value
        )
            return null;
        if (props.agentPlan.status === 'signed')
            return props.preflight === undefined
                ? null
                : 'To install from this page, every check below has to be OK first.';
        if (props.compose)
            return props.agentPlan.status === 'unsigned'
                ? 'The updater could not verify the images of this release, so it cannot be installed from this page. For the reason, run docker compose exec updater proxmotion upgrade --compose --verify-release --version :version on the Docker host.'
                : 'To install updates from this page, set COMPOSE_PROFILES=updater in .env and run docker compose up -d. This starts one more container, which holds the Docker socket and so is as powerful as root on the host. Until then, use the command below.';
        return props.agentPlan.status === 'unsigned'
            ? 'The host agent could not verify the signature of this release, so it cannot be installed from this page. For the reason, run sudo proxmotion upgrade --verify-release --version :version on the host.'
            : 'Panel installation requires the native host agent and a signed release. To opt in, run sudo bash install.sh --with-agent on the host.';
    });
    /** What the host agent last said about an upgrade started from this page, as an English key. */
    const hostUpgradeStatus = computed(() => {
        const upgrade = props.hostUpgrade;
        if (!upgrade) return '';
        const phase = upgrade.observation?.phase ?? upgrade.status;
        return hostUpgradeLabels[phase] ?? phase;
    });
    const poll = setInterval(() => {
        if (upgrading.value) router.reload({ only: ['hostUpgrade'] });
    }, 15000);
    onUnmounted(() => clearInterval(poll));
    function startUpgrade() {
        if (!canInstall.value || installForm.processing) return;
        installForm.target = target.value ?? '';
        installForm.confirm_version = installForm.target;
        installForm.channel = selected.value;
        installForm.plan = props.agentPlan?.plan ?? '';
        installForm.post(install().url, {
            onFinish: () => installForm.reset('password'),
        });
    }
    /** Releases of the previewed channel newer than the installed one. */
    const newer = computed(() => result.value?.newer ?? []);
    const failedChecks = computed(() =>
        (props.preflight ?? []).filter((check) => check.status === 'failed'),
    );
    function choose(version: string | null) {
        target.value = version;
        router.reload({
            only: ['preflight', 'target', 'agentPlan'],
            data: { channel: selected.value, target: version ?? '' },
        });
    }
    let reviewingFix = false;
    watch(
        selected,
        () => {
            const first = newer.value[0] ?? null;
            if (!reviewingFix && first !== target.value) choose(first);
        },
        { flush: 'sync' },
    );
    const vulnerabilityStatus = computed(() => {
        const report = props.vulnerabilities;
        if (!report?.enabled) return 'Component checks are off.';
        if (report.unknown)
            return 'Component inventory unknown. The check failed.';
        if (report.failed)
            return 'The check failed. Previous results may be out of date.';
        if (!report.checked) return 'Not checked yet.';
        return report.findings.length
            ? null
            : 'No known vulnerabilities at the last check.';
    });
    const searchSecurity = ref('');
    const productSecurity = ref('');
    const severitySecurity = ref('');
    const filtering = computed(
        () =>
            !!(
                searchSecurity.value.trim() ||
                productSecurity.value ||
                severitySecurity.value
            ),
    );
    const products = computed(() =>
        [
            ...new Set([
                ...(props.hostSoftware?.software ?? []).map((row) => row.name),
                ...(props.productNotices ?? []).map((row) => row.family),
                ...(props.vulnerabilities?.findings ?? []).flatMap((row) =>
                    row.packages.map((p) => p.name),
                ),
                ...(props.hostSoftware?.findings ?? []).map(
                    (row) =>
                        props.hostSoftware?.software.find(
                            (item) => item.product === row.product,
                        )?.name ?? row.product,
                ),
            ]),
        ].sort(),
    );
    function resetSecurity() {
        searchSecurity.value = '';
        productSecurity.value = '';
        severitySecurity.value = '';
    }
    const matches = (s: string) =>
        s.toLowerCase().includes(searchSecurity.value.toLowerCase().trim());
    const productMatches = (name: string) =>
        !productSecurity.value || name === productSecurity.value;
    const severityMatches = (level: string) =>
        !severitySecurity.value || severitySecurity.value === level;
    const catalogForm = useForm({ security_only: true, catalog_product: '' });
    function refreshProduct(key: string) {
        if (catalogForm.processing) return;
        catalogForm.catalog_product = key;
        catalogForm.post(check().url, {
            preserveScroll: true,
            preserveState: true,
        });
    }
    const groups = computed(() => {
        const groups = new Map<string, CatalogProduct[]>();
        for (const product of props.productNotices ?? []) {
            const inventory = product.inventory
                .map((row) => Object.values(row).join(' '))
                .join(' ');
            const common =
                product.family +
                ' ' +
                product.title +
                ' ' +
                inventory +
                ' ' +
                product.series
                    .map((item) => Object.values(item).join(' '))
                    .join(' ');
            const items = product.items.filter(
                (row) =>
                    severityMatches(row.severity) &&
                    matches(
                        [
                            common,
                            row.id,
                            row.summary,
                            row.published,
                            ...row.ranges,
                        ].join(' '),
                    ),
            );
            for (const family of product.key === 'kernel'
                ? ['Proxmox VE', 'Linux']
                : [product.family]) {
                if (
                    !productMatches(family) ||
                    (!items.length &&
                        (severitySecurity.value || !matches(common)))
                )
                    continue;
                const list = groups.get(family) ?? [];
                list.push({
                    ...product,
                    releases: vendorNotes[product.key],
                    items,
                });
                groups.set(family, list);
            }
        }
        return Array.from(groups, ([name, entries]) => ({
            name,
            entries,
            count: entries.some((entry) => entry.checked)
                ? new Set(
                      entries.flatMap((entry) =>
                          entry.items.map((item) => item.id),
                      ),
                  ).size
                : null,
        }));
    });
    const findings = computed(() =>
        (props.vulnerabilities?.findings ?? [])
            .filter(
                (row) =>
                    severityMatches(row.severity) &&
                    (!productSecurity.value ||
                        row.packages.some((p) => productMatches(p.name))) &&
                    matches(
                        [
                            row.id,
                            row.cve,
                            row.summary,
                            row.fixed,
                            row.published,
                            ...row.packages.map(
                                (p) => p.name + ' ' + p.version,
                            ),
                        ].join(' '),
                    ),
            )
            .map((row) => ({
                ...row,
                ...severity[row.severity],
                url:
                    'https://osv.dev/vulnerability/' +
                    encodeURIComponent(row.id),
                fixed:
                    row.fixed &&
                    props.channel &&
                    props.channels[props.channel]?.newer?.includes(row.fixed)
                        ? row.fixed
                        : null,
            })),
    );
    const hostSoftware = computed(() => {
        const report = props.hostSoftware;
        if (!report) return null;
        return {
            ...report,
            status: !report.enabled
                ? 'Component checks are off.'
                : report.failed
                  ? 'The check failed. Previous results may be out of date.'
                  : !report.checked
                    ? 'Not checked yet.'
                    : null,
            software: report.software
                .filter(
                    (row) =>
                        productMatches(row.name) &&
                        ((!severitySecurity.value &&
                            matches(
                                row.name +
                                    ' ' +
                                    row.version +
                                    ' ' +
                                    row.support?.latest,
                            )) ||
                            report.findings.some(
                                (f) =>
                                    f.product === row.product &&
                                    severityMatches(f.severity) &&
                                    matches(
                                        [
                                            f.name,
                                            f.id,
                                            f.summary,
                                            f.cve,
                                            f.fixed,
                                        ].join(' '),
                                    ),
                            )),
                )
                .map((row) => ({
                    ...row,
                    support: supportOf(row.support),
                })),
            offered: report.offered
                .filter(
                    (row) =>
                        productMatches(row.name) &&
                        matches(row.name) &&
                        !severitySecurity.value,
                )
                .map((row) => ({
                    ...row,
                    support: supportOf(row.support),
                })),
            findings: report.findings
                .filter(
                    (row) =>
                        productMatches(
                            report.software.find(
                                (item) => item.product === row.product,
                            )?.name ?? row.product,
                        ) &&
                        severityMatches(row.severity) &&
                        matches(
                            [
                                row.name,
                                row.id,
                                row.cve,
                                row.summary,
                                row.published,
                                row.fixed,
                            ].join(' '),
                        ),
                )
                .map((row) => ({
                    ...row,
                    ...severity[row.severity],
                    appliesLabel: appliesLabels[row.applies],
                    appliesTone: appliesTones[row.applies],
                })),
        };
    });
    const securityCount = computed(
        () =>
            (props.vulnerabilities?.findings.length ?? 0) +
            (props.hostSoftware?.findings.length ?? 0),
    );
    function reviewFix(version: string) {
        if (
            !props.channel ||
            !findings.value.some((row) => row.fixed === version)
        )
            return;
        reviewingFix = true;
        selected.value = props.channel;
        reviewingFix = false;
        docker.value = props.compose;
        installForm.reset('confirm_version', 'password');
        choose(version);
        const card = document.getElementById('upgrade-review');
        card?.focus({ preventScroll: true });
        card?.scrollIntoView?.();
    }
    const command = computed(() => {
        const prefix = docker.value
            ? 'bash install.sh upgrade --compose'
            : 'sudo proxmotion upgrade';
        return target.value && newer.value.includes(target.value)
            ? prefix + ' --version ' + target.value
            : prefix + ' --' + selected.value;
    });
    const commands = computed(() => {
        const checkOnly = command.value + ' --check';
        return result.value?.available && !props.failed
            ? [checkOnly, command.value]
            : [checkOnly];
    });
    const { formatDateTime: date } = useDateTime();
    const securityForm = useForm({ security_only: true });
    function refreshSecurity() {
        if (!securityForm.processing)
            securityForm.post(check().url, {
                preserveScroll: true,
                preserveState: true,
            });
    }
    const reloadState = ref<'idle' | 'loading' | 'same' | 'updated' | 'error'>(
        'idle',
    );
    const snapshot = () =>
        JSON.stringify([
            props.vulnerabilities,
            props.hostSoftware,
            props.productNotices,
        ]);
    function reloadSecurity() {
        if (reloadState.value === 'loading') return;
        const before = snapshot();
        reloadState.value = 'loading';
        router.reload({
            only: ['vulnerabilities', 'hostSoftware', 'productNotices'],
            onSuccess: () => {
                reloadState.value = before === snapshot() ? 'same' : 'updated';
            },
            onFinish: () => {
                if (reloadState.value === 'loading')
                    reloadState.value = 'error';
            },
        });
    }
    function refresh() {
        if (form.processing) return;
        // The check redirects to the host channel with a freshly chosen target.
        form.post(check().url, { preserveScroll: true, preserveState: false });
    }
    return {
        upgrading,
        updateState,
        blockers,
        setupSteps,
        tab,
        securityCount,
        searchSecurity,
        productSecurity,
        severitySecurity,
        filtering,
        products,
        groups,
        resetSecurity,
        refreshProduct,
        catalogForm,
        severity,
        hostSoftware,
        findings,
        vulnerabilityStatus,
        reviewFix,
        releaseNotes,
        canInstall,
        installHint,
        hostUpgradeStatus,
        installForm,
        startUpgrade,
        labels,
        newer,
        target,
        choose,
        failedChecks,
        preflightTones,
        upgradeTones,
        upgradeLabels,
        commands,
        selected,
        docker,
        result,
        latest,
        command,
        form,
        date,
        refresh,
        securityForm,
        refreshSecurity,
        reloadState,
        reloadSecurity,
    };
}
