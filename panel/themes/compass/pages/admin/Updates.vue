<script setup lang="ts">
import { Deferred, Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useUpdates,
    type UpdatesProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<UpdatesProps>();
const {
    canInstall,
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
                {{ hostUpgrade.observation?.phase ?? hostUpgrade.status }}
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
