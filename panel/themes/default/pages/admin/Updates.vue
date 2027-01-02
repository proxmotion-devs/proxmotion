<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowRight, RefreshCw } from '@lucide/vue';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import AdminTabs from '@/components/admin/AdminTabs.vue';
import FormField from '@/components/admin/FormField.vue';
import ManagedUpgrade from '@/components/admin/ManagedUpgrade.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import UpdateHistory from '@/components/admin/UpdateHistory.vue';
import UpdateChecks from '@/components/admin/UpdateChecks.vue';
import UpdateNotes from '@/components/admin/UpdateNotes.vue';
import UpdateSecurity from '@/components/admin/UpdateSecurity.vue';
import UpgradeCommands from '@/components/admin/UpgradeCommands.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    screenLinks,
    useUpdates,
    type UpdatesProps as Props,
} from '@proxmotion/theme-sdk';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Updates', href: screenLinks.updates() }],
    },
});

const props = defineProps<Props>();
const {
    upgrading,
    updateState,
    blockers,
    setupSteps,
    tab,
    securityCount,
    findings,
    hostSoftware,
    vulnerabilityStatus,
    reviewFix,
    hostUpgradeStatus,
    installHint,
    installForm,
    startUpgrade,
    releaseNotes,
    selected,
    docker,
    result,
    labels,
    commands,
    form,
    date,
    refresh,
    securityForm,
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
    refreshSecurity,
    reloadState,
    reloadSecurity,
    newer,
    target,
    choose,
    preflightTones,
    upgradeTones,
    upgradeLabels,
} = useUpdates(props);

const channels = Object.keys(labels) as (keyof typeof labels)[];
const tabs = computed(() => [
    { value: 'notes', label: "What's new" },
    { value: 'security', label: 'Security', count: securityCount.value },
    { value: 'history', label: 'History' },
]);

function selectTab(value: string) {
    if (value === 'notes' || value === 'security' || value === 'history')
        tab.value = value;
}
</script>

<template>
    <Head title="Updates" />
    <main class="mx-auto flex w-full max-w-6xl min-w-0 flex-col gap-6 p-4">
        <Heading title="Updates" />
        <section
            id="upgrade-review"
            class="min-w-0 scroll-mt-20 space-y-4 rounded-xl border p-4 text-sm"
            :aria-label="$t('Panel update')"
            tabindex="-1"
        >
            <div class="flex flex-wrap items-end gap-3" aria-live="polite">
                <div>
                    <p class="text-muted-foreground">
                        {{ $t('Installed version') }}
                    </p>
                    <p class="font-mono text-lg tabular-nums">
                        {{ current }}
                    </p>
                </div>
                <template v-if="target">
                    <ArrowRight
                        class="mb-1 size-5 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <div>
                        <p class="text-muted-foreground">
                            {{ $t('Target version') }}
                        </p>
                        <p class="font-mono text-lg font-semibold tabular-nums">
                            {{ target }}
                        </p>
                    </div>
                </template>
                <p v-else-if="!upgrading" class="text-base font-medium">
                    {{
                        checked
                            ? $t('Proxmotion is up to date')
                            : $t('Not checked for updates yet')
                    }}
                </p>
            </div>
            <ManagedUpgrade
                :state="updateState"
                :upgrading="upgrading"
                :target="target"
                :form="installForm"
                :hint="installHint"
                :setup-steps="setupSteps"
                :blockers="blockers"
                :can-backup="can?.backup"
                :operation="hostUpgrade"
                :status="hostUpgradeStatus"
                @start="startUpgrade"
            />
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="text-muted-foreground">
                    {{ $t('Last successful check') }} ·
                    <span class="tabular-nums">
                        {{ checked ? date(checked) : $t('Never') }}
                    </span>
                    ·
                    {{ $t(automatic ? 'Checks daily' : 'Manual checks only') }}
                </div>
                <Button
                    variant="outline"
                    :disabled="form.processing"
                    @click="refresh"
                >
                    <Spinner v-if="form.processing" />
                    <RefreshCw v-else aria-hidden="true" />
                    {{
                        $t(
                            form.processing
                                ? 'Checking for updates…'
                                : 'Check for updates',
                        )
                    }}
                </Button>
            </div>
            <div class="border-t pt-2">
                <details>
                    <summary class="cursor-pointer py-2 font-medium">
                        {{ $t('Other versions and channels') }}
                    </summary>
                    <div class="space-y-3 py-2">
                        <div class="grid max-w-xl gap-3 sm:grid-cols-2">
                            <FormField
                                label="Release channel preview"
                                for="update-channel"
                            >
                                <NativeSelect
                                    id="update-channel"
                                    :model-value="selected"
                                    :options="
                                        channels.map((value) => ({
                                            value,
                                            label: $t(labels[value]),
                                        }))
                                    "
                                    @update:model-value="
                                        selected = $event ?? selected
                                    "
                                />
                            </FormField>
                            <FormField
                                v-if="newer.length > 1"
                                label="Target version"
                                for="update-target"
                            >
                                <NativeSelect
                                    id="update-target"
                                    :model-value="target"
                                    :options="
                                        newer.map((version) => ({
                                            value: version,
                                            label: version,
                                        }))
                                    "
                                    data-test="update-target"
                                    @update:model-value="choose"
                                />
                            </FormField>
                        </div>
                        <p class="text-muted-foreground">
                            {{ $t('Host channel') }} ·
                            {{ channel ? $t(labels[channel]) : '—' }}
                            ({{ $t(configured ? 'Configured' : 'Inferred') }}).
                            {{
                                $t(
                                    'Previewing a channel leaves the host preference unchanged.',
                                )
                            }}
                        </p>
                    </div>
                </details>
                <details>
                    <summary class="cursor-pointer py-2 font-medium">
                        {{ $t('Update from the command line') }}
                    </summary>
                    <div class="space-y-3 py-2">
                        <div class="flex flex-wrap gap-2">
                            <Button
                                size="sm"
                                :variant="docker ? 'outline' : 'secondary'"
                                :aria-pressed="!docker"
                                @click="docker = false"
                            >
                                {{ $t('Native') }}
                            </Button>
                            <Button
                                size="sm"
                                :variant="docker ? 'secondary' : 'outline'"
                                :aria-pressed="docker"
                                @click="docker = true"
                            >
                                {{ $t('Docker Compose') }}
                            </Button>
                        </div>
                        <p class="text-muted-foreground">
                            {{
                                $t(
                                    docker
                                        ? 'Run the updated installer from your Compose project directory.'
                                        : 'Run these commands on the panel host.',
                                )
                            }}
                        </p>
                        <UpgradeCommands :lines="commands" />
                        <p class="text-xs text-muted-foreground">
                            {{
                                $t(
                                    'Verify the target and back up your panel before upgrading. The host resolves the latest eligible version at run time.',
                                )
                            }}
                        </p>
                    </div>
                </details>
            </div>
        </section>

        <Notice v-if="failed" role="alert" tone="danger">
            {{ date(failed) }} ·
            {{ $t('Check failed. Previous results may be out of date.') }}
        </Notice>
        <Notice v-if="!channel" role="alert">
            {{
                $t(
                    'Unknown host channel. Check the panel version and PROXMOTION_CHANNEL.',
                )
            }}
        </Notice>

        <UpdateChecks
            :preflight="preflight"
            :preflight-tones="preflightTones"
            :can="can"
            :expanded="
                updateState !== 'blocked' &&
                !!preflight?.some((item) => item.status !== 'ok')
            "
        />
        <div class="min-w-0 border-b">
            <AdminTabs
                label="Updates"
                id-prefix="updates"
                panel-id="updates-panel"
                :tabs="tabs"
                :model-value="tab"
                @select="selectTab"
            />
        </div>
        <div
            id="updates-panel"
            role="tabpanel"
            :aria-labelledby="`updates-${tab}`"
            tabindex="0"
            class="min-w-0 space-y-4"
        >
            <UpdateNotes
                v-if="tab === 'notes'"
                :checked="checked"
                :result="result"
                :selected="selected"
                :labels="labels"
                :release-notes="releaseNotes"
            />
            <template v-else-if="tab === 'security'"
                ><div class="flex flex-wrap items-center gap-2">
                    <span
                        v-if="vulnerabilities?.enabled"
                        class="me-auto text-sm text-muted-foreground"
                        >{{ $t('Security checks run every 15 minutes.') }}</span
                    >
                    <button
                        v-if="vulnerabilities?.enabled"
                        type="button"
                        class="rounded-md border px-3 py-2 text-sm font-medium hover:bg-muted disabled:opacity-50"
                        :disabled="securityForm.processing"
                        @click="refreshSecurity"
                    >
                        {{ $t('Check security now') }}
                    </button>
                    <button
                        type="button"
                        class="rounded-md border px-3 py-2 text-sm font-medium hover:bg-muted disabled:opacity-50"
                        data-test="refresh-security"
                        :aria-busy="reloadState === 'loading'"
                        :disabled="reloadState === 'loading'"
                        aria-describedby="security-refresh-status"
                        @click="reloadSecurity"
                    >
                        {{
                            reloadState === 'loading'
                                ? $t('Refreshing results…')
                                : $t('Refresh results')
                        }}
                    </button>
                    <Link
                        v-if="can?.monitoring"
                        :href="can.monitoring"
                        class="rounded-md border px-3 py-2 text-sm font-medium hover:bg-muted disabled:opacity-50"
                        >{{ $t('Monitoring settings') }}</Link
                    >
                </div>
                <p
                    id="security-refresh-status"
                    role="status"
                    class="text-sm text-muted-foreground"
                    :class="{ 'text-destructive': reloadState === 'error' }"
                >
                    <template v-if="reloadState === 'loading'">{{
                        $t('Refreshing results…')
                    }}</template>
                    <template v-else-if="reloadState === 'same'">{{
                        $t(
                            'Results refreshed. No changes since the last check.',
                        )
                    }}</template>
                    <template v-else-if="reloadState === 'updated'">{{
                        $t('New results loaded.')
                    }}</template>
                    <template v-else-if="reloadState === 'error'">{{
                        $t('Could not refresh results. Try again.')
                    }}</template>
                    <template v-else>{{
                        $t(
                            'Refresh results loads saved results without starting a new check.',
                        )
                    }}</template>
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <input
                        type="search"
                        v-model="searchSecurity"
                        data-test="security-search"
                        :aria-label="$t('Search by CVE, component or version')"
                        :placeholder="$t('Search by CVE, component or version')"
                        class="min-w-48 flex-1 rounded-md border bg-background px-3 py-2 text-sm"
                    />
                    <select
                        v-model="productSecurity"
                        :aria-label="$t('All products')"
                        class="max-w-full rounded-md border bg-background px-3 py-2 text-sm"
                    >
                        <option value="">{{ $t('All products') }}</option>
                        <option
                            v-for="item in products"
                            :key="item"
                            :value="item"
                        >
                            {{ item }}
                        </option>
                    </select>
                    <select
                        v-model="severitySecurity"
                        data-test="security-severity"
                        :aria-label="$t('Severity')"
                        class="rounded-md border bg-background px-3 py-2 text-sm"
                    >
                        <option value="">{{ $t('All severities') }}</option>
                        <option
                            v-for="(level, id) in severity"
                            :key="id"
                            :value="id"
                        >
                            {{ $t(level.label) }}
                        </option>
                    </select>
                    <button
                        v-if="filtering"
                        type="button"
                        class="rounded-md border px-3 py-2 text-sm"
                        @click="resetSecurity"
                    >
                        {{ $t('Clear filters') }}
                    </button>
                </div>
                <p
                    v-if="
                        filtering &&
                        !findings.length &&
                        !hostSoftware?.findings.length &&
                        !groups.length
                    "
                    role="status"
                >
                    {{ $t('No matching notices') }}
                </p>

                <UpdateSecurity
                    :vulnerabilities="vulnerabilities"
                    :findings="findings"
                    :vulnerability-status="vulnerabilityStatus"
                    :host-software="hostSoftware"
                    @review="reviewFix"
                />
                <details
                    :open="filtering"
                    data-test="product-catalog"
                    v-if="groups.length"
                    class="min-w-0 rounded-xl border p-4 text-sm"
                >
                    <summary class="cursor-pointer text-base font-semibold">
                        {{ $t('Product bulletins') }}
                    </summary>
                    <p class="mt-1 mb-3 text-muted-foreground">
                        {{
                            $t(
                                'The latest 20 NVD keyword matches per component over 30 days are for review. They do not confirm exposure. Distributions may backport fixes.',
                            )
                        }}
                    </p>
                    <details
                        v-for="group in groups"
                        :key="group.name"
                        :open="filtering"
                        class="border-t py-2"
                        data-test="product-family"
                    >
                        <summary class="cursor-pointer py-1 font-semibold">
                            {{ group.name }}
                            <span class="ms-2 font-normal text-muted-foreground"
                                >{{ group.entries.length }}
                                {{ $t('Components') }} ·
                                {{ group.count ?? '—' }} CVE</span
                            >
                        </summary>
                        <details
                            v-for="part in group.entries"
                            :key="part.key"
                            :open="filtering"
                            class="ms-3 border-s py-1 ps-3"
                        >
                            <summary class="cursor-pointer py-1 font-medium">
                                {{ part.title }} ·
                                {{
                                    filtering
                                        ? part.items.length
                                        : (part.total ?? '—')
                                }}
                                CVE
                                <span
                                    class="ms-2 font-normal text-muted-foreground"
                                    >{{
                                        part.checked
                                            ? date(part.checked)
                                            : $t('Not checked yet.')
                                    }}</span
                                >
                            </summary>
                            <div class="grid gap-2 py-2 wrap-anywhere">
                                <button
                                    v-if="vulnerabilities?.enabled"
                                    type="button"
                                    :disabled="catalogForm.processing"
                                    class="w-fit rounded-md border px-3 py-1.5"
                                    @click="refreshProduct(part.key)"
                                >
                                    {{ $t('Check this component') }}
                                </button>
                                <a
                                    v-if="part.releases"
                                    :href="part.releases"
                                    class="w-fit underline"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    >{{
                                        $t('Vendor releases and advisories')
                                    }}</a
                                >
                                <p v-if="part.failed" role="status">
                                    {{
                                        $t(
                                            'The check failed. Previous results may be out of date.',
                                        )
                                    }}
                                </p>
                                <div
                                    v-for="pkg in part.inventory"
                                    :key="pkg.node + pkg.package"
                                    class="text-muted-foreground"
                                >
                                    {{ pkg.node }} · {{ pkg.package }}
                                    <strong>{{ pkg.version }}</strong
                                    ><span
                                        v-if="
                                            pkg.candidate &&
                                            pkg.candidate !== pkg.version
                                        "
                                    >
                                        · {{ $t('Available') }}
                                        {{ pkg.candidate }}</span
                                    >
                                </div>
                                <div
                                    v-if="part.series.length"
                                    class="flex flex-wrap gap-2"
                                >
                                    <span
                                        v-for="series in part.series"
                                        :key="series.branch"
                                        class="rounded bg-muted px-2 py-1"
                                        >{{ series.branch }} →
                                        {{ series.latest }}
                                        <span v-if="series.date">
                                            · {{ $t('Release date') }}
                                            {{ series.date }}</span
                                        ></span
                                    >
                                </div>
                                <article
                                    v-for="notice in part.items"
                                    :key="notice.id"
                                    class="space-y-1 border-t pt-2"
                                >
                                    <a
                                        class="font-medium underline"
                                        :href="
                                            'https://nvd.nist.gov/vuln/detail/' +
                                            notice.id
                                        "
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        >{{ notice.id }}</a
                                    >
                                    ·
                                    {{ $t(severity[notice.severity].label) }} ·
                                    {{ $t('CVE publication') }}
                                    {{ notice.published }}
                                    <p>{{ notice.summary }}</p>
                                    <p class="text-muted-foreground">
                                        {{ $t('Listed version ranges') }} ·
                                        {{
                                            notice.ranges.join(' · ') ||
                                            $t('No version data')
                                        }}
                                    </p>
                                </article>
                            </div>
                        </details>
                    </details>
                </details> </template
            ><UpdateHistory
                v-else
                :upgrades="upgrades"
                :history="history"
                :operation="upgrading ? null : hostUpgrade"
                :status="hostUpgradeStatus"
                :upgrade-tones="upgradeTones"
                :upgrade-labels="upgradeLabels"
            />
        </div>
    </main>
</template>
