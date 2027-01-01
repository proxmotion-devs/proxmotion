<script setup lang="ts">
import StatusBadge from '../../components/admin/StatusBadge.vue';
import { Deferred, Head, Link } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import {
    screenLinks,
    useUpdates,
    type UpdatesProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<UpdatesProps>();
const {
    findings,
    hostSoftware,
    vulnerabilityStatus,
    reviewFix,
    updateState,
    blockers,
    setupSteps,
    tab,
    securityCount,
    hostUpgradeStatus,
    installHint,
    installForm,
    startUpgrade,
    releaseNotes,
    selected,
    docker,
    result,
    commands,
    form,
    labels,
    newer,
    target,
    choose,
    upgradeLabels,
    refresh,
    securityForm,
    refreshSecurity,
    reloadSecurity,
    date,
} = useUpdates(props);
const statusLabels = { ok: 'OK', warning: 'Warning', failed: 'Failed' };
const tabs = [
    { key: 'notes', label: "What's new" },
    { key: 'security', label: 'Security' },
    { key: 'history', label: 'History' },
] as const;
const confirming = ref(false);
watch([target, updateState], () => {
    confirming.value = false;
    installForm.reset('password');
});
/** The arrow keys move between the tabs, as their role promises. */
function step(event: KeyboardEvent) {
    const by = { ArrowRight: 1, ArrowLeft: -1 }[event.key];
    if (!by) return;
    event.preventDefault();
    const now = tabs.findIndex((item) => item.key === tab.value);
    tab.value = tabs[(now + by + tabs.length) % tabs.length].key;
    document.getElementById('updates-tab-' + tab.value)?.focus();
}
</script>
<template>
    <Head :title="$t('Updates')" />
    <section class="compass-panel grid min-w-0 gap-4">
        <h1>{{ $t('Updates') }}</h1>
        <p v-if="failed" role="alert">
            {{ $t('Check failed. Previous results may be out of date.') }}
        </p>
        <p v-if="!channel" role="alert">
            {{
                $t(
                    'Unknown host channel. Check the panel version and PROXMOTION_CHANNEL.',
                )
            }}
        </p>
        <section
            id="upgrade-review"
            class="grid min-w-0 scroll-mt-20 gap-4 rounded-lg border p-4"
            data-test="managed-upgrade"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-lg font-medium wrap-anywhere">
                        <span class="font-mono">{{ current }}</span>
                        <template v-if="target">
                            →
                            <span class="font-mono">{{ target }}</span>
                        </template>
                        <template v-else>
                            ·
                            {{
                                checked
                                    ? $t('Proxmotion is up to date')
                                    : $t('Not checked for updates yet')
                            }}
                        </template>
                    </p>
                    <p class="text-sm text-muted-foreground">
                        {{ $t('Last successful check') }} ·
                        {{ checked ? date(checked) : $t('Never') }}
                    </p>
                </div>
                <button
                    type="button"
                    :disabled="form.processing"
                    @click="refresh"
                >
                    {{ $t('Check for updates') }}
                </button>
            </div>

            <div v-if="hostUpgrade" role="status" class="min-w-0">
                <p>{{ hostUpgrade.target }} · {{ $t(hostUpgradeStatus) }}</p>
                <pre
                    v-if="hostUpgrade.observation?.logs?.length"
                    class="max-h-64 overflow-auto text-xs"
                    >{{ hostUpgrade.observation.logs.join('\n') }}</pre>
            </div>

            <template
                v-if="['ready', 'blocked', 'checking'].includes(updateState)"
            >
                <button
                    v-if="!confirming"
                    type="button"
                    class="justify-self-start"
                    data-test="update-now"
                    :disabled="updateState !== 'ready'"
                    @click="confirming = true"
                >
                    {{ $t('Update to :version', { version: target ?? '' }) }}
                </button>
                <p v-if="updateState === 'checking'" role="status">
                    {{ $t('Checking…') }}
                </p>
                <form
                    v-if="confirming"
                    class="grid max-w-md gap-3"
                    @submit.prevent="startUpgrade"
                >
                    <p>
                        {{
                            $t(
                                'The panel will be unavailable during the upgrade.',
                            )
                        }}
                    </p>
                    <label>
                        {{ $t('Password') }}
                        <input
                            v-model="installForm.password"
                            type="password"
                            autocomplete="current-password"
                        />
                    </label>
                    <p v-if="installForm.hasErrors" role="alert">
                        {{ Object.values(installForm.errors).join(' ') }}
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <button
                            type="submit"
                            :disabled="
                                installForm.processing || !installForm.password
                            "
                        >
                            {{
                                $t('Update to :version', {
                                    version: target ?? '',
                                })
                            }}
                        </button>
                        <button type="button" @click="confirming = false">
                            {{ $t('Cancel') }}
                        </button>
                    </div>
                </form>
                <ul
                    v-if="updateState === 'blocked'"
                    class="grid gap-2"
                    data-test="update-blockers"
                >
                    <li v-for="item in blockers" :key="item.key">
                        <strong>{{ $t(item.label) }}</strong> ·
                        {{ $t(item.message, item.replace) }}
                        <Link
                            v-if="item.key === 'backup' && can?.backup"
                            :href="screenLinks.panelBackups()"
                            >{{ $t('Open panel backups') }}</Link
                        >
                    </li>
                </ul>
            </template>
            <template v-else-if="updateState === 'setup'">
                <p>
                    {{
                        $t(
                            'One-click updates are not set up on this server yet.',
                        )
                    }}
                </p>
                <p v-if="installHint" class="text-sm text-muted-foreground">
                    {{ $t(installHint, { version: target ?? '' }) }}
                </p>
                <ol class="grid min-w-0 gap-2">
                    <li v-for="line in setupSteps" :key="line">
                        <code class="wrap-anywhere select-all">{{ line }}</code>
                    </li>
                </ol>
            </template>
            <p v-else-if="updateState === 'unsigned' && installHint">
                {{ $t(installHint, { version: target ?? '' }) }}
            </p>

            <details>
                <summary class="cursor-pointer">
                    {{ $t('Other versions and channels') }}
                </summary>
                <div class="mt-3 flex flex-wrap gap-3">
                    <label>
                        {{ $t('Release channel preview') }}
                        <select v-model="selected">
                            <option
                                v-for="(label, key) in labels"
                                :key="key"
                                :value="key"
                            >
                                {{ $t(label) }}
                            </option>
                        </select>
                    </label>
                    <label v-if="newer.length > 1">
                        {{ $t('Target version') }}
                        <select
                            :value="target"
                            data-test="update-target"
                            @change="
                                choose(
                                    ($event.target as HTMLSelectElement).value,
                                )
                            "
                        >
                            <option
                                v-for="version in newer"
                                :key="version"
                                :value="version"
                            >
                                {{ version }}
                            </option>
                        </select>
                    </label>
                </div>
            </details>
            <details>
                <summary class="cursor-pointer">
                    {{ $t('Update from the command line') }}
                </summary>
                <label class="mt-3">
                    <input v-model="docker" type="checkbox" />Docker Compose
                </label>
                <pre
                    v-for="line in commands"
                    :key="line"
                    class="overflow-auto select-all"
                    >{{ line }}</pre>
            </details>
        </section>

        <div
            role="tablist"
            :aria-label="$t('Updates')"
            class="flex flex-wrap gap-2"
        >
            <button
                v-for="item in tabs"
                :id="'updates-tab-' + item.key"
                :key="item.key"
                type="button"
                role="tab"
                :aria-selected="tab === item.key"
                :aria-controls="'updates-panel-' + item.key"
                :tabindex="tab === item.key ? 0 : -1"
                @click="tab = item.key"
                @keydown="step"
            >
                {{ $t(item.label) }}
                <template v-if="item.key === 'security' && securityCount">
                    ({{ securityCount }})
                </template>
            </button>
        </div>
        <div
            v-if="tab === 'notes'"
            id="updates-panel-notes"
            role="tabpanel"
            aria-labelledby="updates-tab-notes"
            class="grid min-w-0 gap-4"
        >
            <p v-if="!result?.entries.length">
                {{ $t('No published releases for this channel.') }}
            </p>
            <details
                v-for="(entry, i) in result?.entries"
                :key="selected + entry.version"
                :open="i === 0"
            >
                <summary class="cursor-pointer">{{ entry.version }}</summary>
                <component
                    :is="releaseNotes(entry)"
                    v-if="entry.notes"
                    class="my-3 grid gap-2 wrap-anywhere [&_h2]:font-medium [&_h3]:font-medium [&_ol]:list-decimal [&_ol]:pl-5 [&_pre]:overflow-auto [&_ul]:list-disc [&_ul]:pl-5"
                />
                <a
                    :href="entry.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="underline"
                    >{{ $t('Full release notes') }}</a
                >
            </details>
            <details data-test="update-preflight">
                <summary class="cursor-pointer">
                    {{ $t('All checks before the upgrade') }}
                </summary>
                <Deferred data="preflight">
                    <template #fallback>
                        <p>{{ $t('Checking…') }}</p>
                    </template>
                    <dl>
                        <template v-for="item in preflight" :key="item.key">
                            <dt :data-test="'preflight-' + item.key">
                                {{ $t(item.label) }} ·
                                {{ $t(statusLabels[item.status]) }}
                            </dt>
                            <dd>
                                {{ $t(item.message, item.replace) }}
                                <Link
                                    v-if="
                                        item.key === 'backup' &&
                                        item.status !== 'ok' &&
                                        can?.backup
                                    "
                                    :href="screenLinks.panelBackups()"
                                    >{{ $t('Open panel backups') }}</Link
                                >
                            </dd>
                        </template>
                    </dl>
                </Deferred>
            </details>
        </div>
        <div
            v-else-if="tab === 'security'"
            id="updates-panel-security"
            role="tabpanel"
            aria-labelledby="updates-tab-security"
            class="grid min-w-0 gap-4"
        >
            <div class="flex flex-wrap items-center gap-2">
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
                    @click="reloadSecurity"
                >
                    {{ $t('Refresh results') }}
                </button>
                <Link
                    v-if="can?.monitoring"
                    :href="can.monitoring"
                    class="rounded-md border px-3 py-2 text-sm font-medium hover:bg-muted disabled:opacity-50"
                    >{{ $t('Monitoring settings') }}</Link
                >
            </div>
            <section
                v-if="vulnerabilities"
                class="min-w-0 space-y-3 rounded-xl border p-4 text-sm wrap-anywhere"
                data-test="vulnerabilities"
            >
                <div
                    class="flex flex-wrap items-baseline justify-between gap-2"
                >
                    <h2 class="text-base font-semibold">
                        {{ $t('Known vulnerabilities') }}
                    </h2>
                    <p
                        v-if="vulnerabilities.checked"
                        class="text-muted-foreground"
                    >
                        {{ $t('Last successful check') }} ·
                        {{ date(vulnerabilities.checked) }}
                    </p>
                </div>
                <p v-if="vulnerabilityStatus" role="status">
                    {{ $t(vulnerabilityStatus) }}
                </p>
                <article
                    v-for="row in findings"
                    :key="row.id"
                    class="grid min-w-0 gap-2 border-t pt-3 md:grid-cols-[1fr_auto]"
                >
                    <div class="min-w-0 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <StatusBadge :tone="row.tone" :label="row.label" />
                            <a
                                :href="row.url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="underline"
                                >{{ row.cve ?? row.id }}</a
                            >
                            <span
                                v-if="row.published"
                                class="text-muted-foreground"
                                >{{ row.published }}</span
                            >
                        </div>
                        <p
                            v-for="pkg in row.packages"
                            :key="pkg.ecosystem + pkg.name + pkg.version"
                            class="font-mono"
                        >
                            {{ pkg.name }} {{ pkg.version }} ·
                            {{ pkg.ecosystem }}
                        </p>
                        <p>{{ row.summary }}</p>
                    </div>
                    <button
                        v-if="row.fixed"
                        type="button"
                        class="self-center justify-self-start rounded-md border px-3 py-2 text-left font-medium hover:bg-muted"
                        data-test="review-fix"
                        @click="reviewFix(row.fixed)"
                    >
                        {{ $t('Fixed in :version', { version: row.fixed }) }} ·
                        {{ $t('Review upgrade') }}
                    </button>
                    <p v-else class="text-muted-foreground">
                        {{ $t('No fixed release known yet.') }}
                    </p>
                </article>
            </section>
            <section v-if="hostSoftware">
                <h2>{{ $t('Host software and security notices') }}</h2>
                <p v-if="hostSoftware.status">{{ $t(hostSoftware.status) }}</p>
                <p
                    v-for="row in hostSoftware.software"
                    :key="row.product + row.version"
                >
                    {{ row.name }} {{ row.version ?? $t('Unknown') }} ·
                    {{ $t(row.support.label) }} {{ row.support.ends }} ·
                    <a :href="row.guidance" rel="noopener noreferrer">{{
                        $t('Guidance')
                    }}</a>
                </p>
                <p v-for="row in hostSoftware.findings" :key="row.id">
                    {{ $t(row.label) }} · {{ $t(row.appliesLabel) }} ·
                    <a :href="row.url" rel="noopener noreferrer">{{
                        row.cve ?? row.id
                    }}</a>
                    · {{ row.name }} · {{ row.summary }}
                    <template v-if="row.fixed">
                        · {{ $t('Fixed in :version', { version: row.fixed }) }}
                    </template>
                </p>
                <p v-for="row in hostSoftware.offered" :key="row.name">
                    {{ row.name }} · {{ $t(row.support.label) }}
                    {{ row.support.ends }}
                </p>
            </section>
        </div>
        <div
            v-else
            id="updates-panel-history"
            role="tabpanel"
            aria-labelledby="updates-tab-history"
        >
            <section v-if="upgrades?.length" data-test="update-history">
                <h2>{{ $t('Upgrade history') }}</h2>
                <ul>
                    <li v-for="row in upgrades" :key="row.id">
                        {{ row.from ?? '—' }} → {{ row.to }} ·
                        {{ $t(upgradeLabels[row.status]) }} ·
                        {{ date(row.started_at) }} ·
                        {{
                            $t(':count migrations', {
                                count: String(row.migrations),
                            })
                        }}
                        <span v-if="row.error"> · {{ row.error }}</span>
                    </li>
                </ul>
                <p>
                    {{ $t('After a failed upgrade, see the recovery guide.') }}
                </p>
            </section>
            <ul v-else>
                <li v-for="item in history" :key="item.seen">
                    {{ item.version }} · {{ date(item.seen) }}
                </li>
            </ul>
        </div>
        <p v-for="(error, key) in form.errors" :key="key" role="alert">
            {{ error }}
        </p>
    </section>
</template>
