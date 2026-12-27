<script setup lang="ts">
import { Deferred, Head, Link } from '@inertiajs/vue3';
import {
    ArrowUpRight,
    CheckCircle2,
    RefreshCw,
    Terminal,
    History,
    ArrowUpCircle,
} from '@lucide/vue';
import Heading from '@/components/Heading.vue';
import ManagedUpgrade from '@/components/admin/ManagedUpgrade.vue';
import CopyButton from '@/components/admin/CopyButton.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import HostSoftwareReport from '@/components/admin/HostSoftwareReport.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';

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
    latest,
    labels,
    commands,
    form,
    date,
    refresh,
    newer,
    target,
    choose,
    failedChecks,
    preflightTones,
    upgradeTones,
    upgradeLabels,
} = useUpdates(props);
</script>
<template>
    <Head title="Updates" />
    <main class="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 md:p-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                title="Updates"
                description="Review panel releases and prepare a host upgrade."
            />
            <Button :disabled="form.processing" @click="refresh"
                ><RefreshCw :class="{ 'animate-spin': form.processing }" />{{
                    $t(
                        form.processing
                            ? 'Checking for updates…'
                            : 'Check for updates',
                    )
                }}</Button
            >
        </div>
        <div id="upgrade-review" class="scroll-mt-20"></div>
        <ManagedUpgrade
            :available="canInstall"
            :hint="installHint"
            :target="target"
            :form="installForm"
            :operation="hostUpgrade"
            :status="hostUpgradeStatus"
            @start="startUpgrade"
        />
        <div
            v-if="failed"
            role="alert"
            class="rounded-xl border border-destructive/40 p-4 text-sm text-destructive"
        >
            {{ date(failed) }} ·
            {{ $t('Check failed. Previous results may be out of date.') }}
        </div>
        <div v-if="!channel" role="alert" class="rounded-xl border p-4 text-sm">
            {{
                $t(
                    'Unknown host channel. Check the panel version and PROXMOTION_CHANNEL.',
                )
            }}
        </div>
        <section
            class="grid gap-4 rounded-xl border bg-card p-5 text-card-foreground sm:grid-cols-3"
        >
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ $t('Installed version') }}
                </p>
                <p class="mt-1 font-mono text-lg font-semibold">
                    {{ current }}
                </p>
            </div>
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ $t('Host channel') }}
                </p>
                <p class="mt-1 font-medium">
                    {{ channel ? $t(labels[channel]) : '—' }}
                    <span class="text-xs text-muted-foreground"
                        >·
                        {{ $t(configured ? 'Configured' : 'Inferred') }}</span
                    >
                </p>
            </div>
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ $t('Last successful check') }}
                </p>
                <p class="mt-1 text-sm font-medium">
                    {{ checked ? date(checked) : $t('Never') }}
                </p>
                <p class="text-xs text-muted-foreground">
                    {{ $t(automatic ? 'Checks daily' : 'Manual checks only') }}
                </p>
            </div>
        </section>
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
        <HostSoftwareReport
            v-if="hostSoftware"
            :report="hostSoftware"
            :remediated="[
                ...hostSoftware.remediated,
                ...(vulnerabilities?.remediated ?? []),
            ]"
        />
        <div
            class="grid items-start gap-6 lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)]"
        >
            <div class="flex min-w-0 flex-col gap-5">
                <section class="space-y-4 rounded-xl border p-5">
                    <h2 class="font-semibold">
                        {{ $t('Release channel preview') }}
                    </h2>
                    <div class="flex flex-wrap gap-1 rounded-lg bg-muted p-1">
                        <button
                            v-for="(label, key) in labels"
                            :key="key"
                            type="button"
                            class="flex-1 rounded-md px-2 py-2 text-sm font-medium whitespace-nowrap focus-visible:ring-2"
                            :class="
                                selected === key
                                    ? 'bg-background shadow-sm'
                                    : 'text-muted-foreground hover:text-foreground'
                            "
                            :aria-pressed="selected === key"
                            @click="selected = key"
                        >
                            {{ $t(label) }}
                        </button>
                    </div>
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t(
                                'Previewing a channel leaves the host preference unchanged.',
                            )
                        }}
                    </p>
                    <div aria-live="polite" class="rounded-lg border p-4">
                        <p v-if="!checked" class="text-sm">
                            {{
                                $t(
                                    'Check for updates to load the release list.',
                                )
                            }}
                        </p>
                        <p v-else-if="!latest" class="text-sm">
                            {{ $t('No published releases for this channel.') }}
                        </p>
                        <div v-else class="flex items-center gap-3">
                            <ArrowUpCircle
                                v-if="result?.available"
                                class="size-6 text-primary"
                            />
                            <CheckCircle2
                                v-else
                                class="size-6 text-muted-foreground"
                            />
                            <div>
                                <p class="text-sm font-medium">
                                    {{
                                        $t(
                                            failed
                                                ? 'Last known release'
                                                : result?.available
                                                  ? 'Update available'
                                                  : 'No newer release',
                                        )
                                    }}
                                </p>
                                <p class="font-mono text-lg">
                                    {{ latest.version }}
                                </p>
                            </div>
                            <a
                                :href="latest.url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="ml-auto inline-flex items-center gap-1 text-sm underline underline-offset-4"
                                >GitHub<ArrowUpRight class="size-4"
                            /></a>
                        </div>
                    </div>
                </section>
                <section
                    v-if="result?.entries.length"
                    class="rounded-xl border"
                >
                    <h2 class="p-5 font-semibold">{{ $t('Release notes') }}</h2>
                    <details
                        v-for="(release, i) in result.entries"
                        :key="selected + release.version"
                        :open="i === 0"
                        class="border-t p-4"
                    >
                        <summary class="cursor-pointer text-sm font-medium">
                            <span class="ml-2 font-mono">{{
                                release.version
                            }}</span
                            ><span class="ml-3 text-muted-foreground">{{
                                $t(labels[release.channel])
                            }}</span>
                        </summary>
                        <component
                            :is="releaseNotes(release)"
                            v-if="release.notes"
                            class="mt-4 max-h-72 space-y-3 overflow-auto text-sm leading-relaxed wrap-anywhere [&_a]:underline [&_a]:underline-offset-4 [&_blockquote]:border-l-2 [&_blockquote]:pl-3 [&_blockquote]:text-muted-foreground [&_code]:font-mono [&_code]:text-xs [&_h3]:text-base [&_h3]:font-medium [&_li]:my-1 [&_ol]:list-decimal [&_ol]:pl-5 [&_pre]:overflow-auto [&_pre]:rounded-md [&_pre]:bg-muted [&_pre]:p-3 [&_ul]:list-disc [&_ul]:pl-5"
                        />
                        <a
                            :href="release.url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="mt-3 inline-flex items-center gap-1 text-sm underline underline-offset-4"
                            >{{ $t('Full release notes')
                            }}<ArrowUpRight class="size-4"
                        /></a>
                    </details>
                </section>
            </div>
            <div class="flex min-w-0 flex-col gap-5">
                <section class="space-y-4 rounded-xl border p-5">
                    <h2 class="flex items-center gap-2 font-semibold">
                        <Terminal class="size-5" />{{
                            $t('Upgrade on the host')
                        }}
                    </h2>
                    <div class="flex gap-2">
                        <Button
                            size="sm"
                            :variant="docker ? 'outline' : 'default'"
                            :aria-pressed="!docker"
                            @click="docker = false"
                            >{{ $t('Native') }}</Button
                        ><Button
                            size="sm"
                            :variant="docker ? 'default' : 'outline'"
                            :aria-pressed="docker"
                            @click="docker = true"
                            >Docker Compose</Button
                        >
                    </div>
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t(
                                docker
                                    ? 'Run the updated installer from your Compose project directory.'
                                    : 'Run these commands on the panel host.',
                            )
                        }}
                    </p>
                    <label
                        v-if="newer.length"
                        class="flex flex-col gap-1 text-sm"
                        for="update-target"
                        >{{ $t('Target version') }}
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
                            @update:model-value="choose($event)"
                        />
                    </label>
                    <p
                        v-if="failedChecks.length"
                        role="alert"
                        class="text-sm text-destructive"
                    >
                        {{
                            $t('Checks failed: :checks', {
                                checks: failedChecks
                                    .map((check) => $t(check.label))
                                    .join(', '),
                            })
                        }}
                    </p>
                    <div
                        v-for="line in commands"
                        :key="line"
                        class="flex items-center justify-between gap-2 rounded-md bg-muted p-3"
                    >
                        <code
                            class="text-xs leading-relaxed wrap-anywhere select-all"
                            >{{ line }}</code
                        >
                        <CopyButton :value="line" label="Copy command" />
                    </div>
                    <p class="text-xs leading-relaxed text-muted-foreground">
                        {{
                            $t(
                                'Verify the target and back up your panel before upgrading. The host resolves the latest eligible version at run time.',
                            )
                        }}
                    </p>
                </section>
                <section
                    class="space-y-3 rounded-xl border p-5"
                    data-test="update-preflight"
                >
                    <h2 class="font-semibold">
                        {{ $t('Before the upgrade') }}
                    </h2>
                    <Deferred data="preflight">
                        <template #fallback>
                            <p class="text-sm text-muted-foreground">
                                {{ $t('Checking…') }}
                            </p>
                        </template>
                        <div
                            v-for="item in preflight"
                            :key="item.key"
                            class="flex flex-col gap-1 border-t pt-3 text-sm"
                            :data-test="'preflight-' + item.key"
                        >
                            <div
                                class="flex items-center justify-between gap-2"
                            >
                                <span class="font-medium">{{
                                    $t(item.label)
                                }}</span>
                                <StatusBadge
                                    :tone="preflightTones[item.status]"
                                    :label="
                                        item.status === 'ok'
                                            ? 'OK'
                                            : item.status === 'warning'
                                              ? 'Warning'
                                              : 'Failed'
                                    "
                                />
                            </div>
                            <p class="text-muted-foreground">
                                {{ $t(item.message, item.replace) }}
                            </p>
                            <Link
                                v-if="
                                    item.key === 'backup' &&
                                    item.status !== 'ok' &&
                                    can?.backup
                                "
                                :href="screenLinks.panelBackups()"
                                class="text-sm underline underline-offset-4"
                                >{{ $t('Open panel backups') }}</Link
                            >
                        </div>
                    </Deferred>
                    <p class="text-xs text-muted-foreground">
                        {{
                            $t(
                                'These checks describe the panel. The host upgrade checks the archive or images and the host itself, and stops on its own.',
                            )
                        }}
                    </p>
                </section>
                <section
                    v-if="upgrades?.length"
                    class="space-y-3 rounded-xl border p-5"
                    data-test="update-history"
                >
                    <h2 class="flex items-center gap-2 font-semibold">
                        <History class="size-5" />{{ $t('Upgrade history') }}
                    </h2>
                    <div
                        v-for="row in upgrades"
                        :key="row.id"
                        class="flex flex-col gap-1 border-t pt-3 text-sm"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <span class="font-mono"
                                >{{ row.from ?? '—' }} → {{ row.to }}</span
                            >
                            <StatusBadge
                                :tone="upgradeTones[row.status]"
                                :label="upgradeLabels[row.status]"
                            />
                        </div>
                        <p class="text-xs text-muted-foreground">
                            <time :datetime="row.started_at">{{
                                date(row.started_at)
                            }}</time>
                            ·
                            {{
                                $t(':count migrations', {
                                    count: String(row.migrations),
                                })
                            }}
                            <template v-if="row.backup">
                                · {{ $t('Backed up first') }}</template
                            >
                        </p>
                        <p v-if="row.error" class="text-xs text-destructive">
                            {{ row.error }}
                        </p>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        {{
                            $t(
                                'After a failed upgrade, see the recovery guide.',
                            )
                        }}
                    </p>
                </section>
                <section v-else class="space-y-3 rounded-xl border p-5">
                    <h2 class="flex items-center gap-2 font-semibold">
                        <History class="size-5" />{{ $t('Version history') }}
                    </h2>
                    <p class="text-xs text-muted-foreground">
                        {{
                            $t(
                                'Dates show when a check first detected each installed version.',
                            )
                        }}
                    </p>
                    <div
                        v-for="row in history"
                        :key="row.seen + row.version"
                        class="flex flex-wrap justify-between gap-2 border-t pt-3 text-sm"
                    >
                        <span class="font-mono">{{ row.version }}</span
                        ><time
                            class="text-muted-foreground"
                            :datetime="row.seen"
                            >{{ date(row.seen) }}</time
                        >
                    </div>
                    <p
                        v-if="!history.length"
                        class="text-sm text-muted-foreground"
                    >
                        {{ $t('No versions recorded yet.') }}
                    </p>
                </section>
            </div>
        </div>
    </main>
</template>
