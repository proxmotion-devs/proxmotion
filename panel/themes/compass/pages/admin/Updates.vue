<script setup lang="ts">
import StatusBadge from '../../components/admin/StatusBadge.vue';
import { Deferred, Head, Link } from '@inertiajs/vue3';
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
    canInstall,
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
    failedChecks,
    upgradeLabels,
    refresh,
    date,
} = useUpdates(props);
const statusLabels = { ok: 'OK', warning: 'Warning', failed: 'Failed' };
</script>
<template>
    <Head :title="$t('Updates')" />
    <section>
        <h1>{{ $t('Updates') }}</h1>
        <div id="upgrade-review" class="scroll-mt-20"></div>
        <section v-if="canInstall">
            <p>
                {{
                    $t(
                        'The panel will be unavailable during the upgrade. Type the version and confirm your password.',
                    )
                }}
            </p>
            <form @submit.prevent="startUpgrade">
                <label>
                    {{ $t('Target version') }}
                    <input
                        v-model="installForm.confirm_version"
                        :placeholder="target ?? ''"
                        autocomplete="off"
                    />
                </label>
                <label>
                    {{ $t('Password') }}
                    <input
                        v-model="installForm.password"
                        type="password"
                        autocomplete="current-password"
                    />
                </label>
                <p
                    role="alert"
                    v-if="
                        installForm.errors.confirm_version ||
                        installForm.errors.target ||
                        installForm.errors.password ||
                        installForm.errors.plan
                    "
                >
                    {{
                        installForm.errors.confirm_version ||
                        installForm.errors.target ||
                        installForm.errors.password ||
                        installForm.errors.plan
                    }}
                </p>
                <button
                    type="submit"
                    :disabled="
                        installForm.processing ||
                        installForm.confirm_version !== target ||
                        !installForm.password
                    "
                >
                    {{ $t('Install :version', { version: target ?? '' }) }}
                </button>
            </form>
        </section>
        <p v-else-if="installHint">
            {{ $t(installHint, { version: target ?? '' }) }}
        </p>
        <div v-if="hostUpgrade" role="status">
            <p>
                {{ hostUpgrade.target }} ·
                {{ $t(hostUpgradeStatus) }}
            </p>
            <pre>{{ hostUpgrade.observation?.logs?.join('\n') }}</pre>
        </div>
        <p>{{ current }} · {{ checked ? date(checked) : $t('Never') }}</p>
        <button :disabled="form.processing" @click="refresh">
            {{ $t('Check for updates') }}
        </button>
        <p role="alert" v-if="failed">
            {{ $t('Check failed. Previous results may be out of date.') }}
        </p>
        <section
            v-if="vulnerabilities"
            class="min-w-0 space-y-3 rounded-xl border p-4 text-sm wrap-anywhere"
            data-test="vulnerabilities"
        >
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="text-base font-semibold">
                    {{ $t('Known vulnerabilities') }}
                </h2>
                <p v-if="vulnerabilities.checked" class="text-muted-foreground">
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
                        {{ pkg.name }} {{ pkg.version }} · {{ pkg.ecosystem }}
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
        <select v-model="selected" :aria-label="$t('Updates')">
            <option v-for="(label, key) in labels" :key="key" :value="key">
                {{ $t(label) }}
            </option>
        </select>
        <label><input type="checkbox" v-model="docker" />Docker Compose</label>
        <label v-if="newer.length">
            {{ $t('Target version') }}
            <select
                :value="target"
                data-test="update-target"
                @change="choose(($event.target as HTMLSelectElement).value)"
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
        <p role="alert" v-if="failedChecks.length">
            {{
                $t('Checks failed: :checks', {
                    checks: failedChecks
                        .map((check) => $t(check.label))
                        .join(', '),
                })
            }}
        </p>
        <pre v-for="line in commands" :key="line">{{ line }}</pre>
        <section data-test="update-preflight">
            <h2>{{ $t('Before the upgrade') }}</h2>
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
        </section>
        <article v-for="entry in result?.entries" :key="entry.version">
            <a :href="entry.url" target="_blank" rel="noopener noreferrer">{{
                entry.version
            }}</a>
            <component :is="releaseNotes(entry)" />
        </article>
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
            <p>{{ $t('After a failed upgrade, see the recovery guide.') }}</p>
        </section>
        <ul v-else>
            <li v-for="item in history" :key="item.seen">
                {{ item.version }} · {{ date(item.seen) }}
            </li>
        </ul>
        <p role="alert" v-for="(error, key) in form.errors" :key="key">
            {{ error }}
        </p>
    </section>
</template>
