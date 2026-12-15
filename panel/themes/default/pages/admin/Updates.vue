<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    ArrowUpRight,
    CheckCircle2,
    RefreshCw,
    Terminal,
    History,
    ArrowUpCircle,
} from '@lucide/vue';
import Heading from '@/components/Heading.vue';
import CopyButton from '@/components/admin/CopyButton.vue';
import { Button } from '@/components/ui/button';
import { index } from '@/routes/admin/updates';
import { labels, useUpdates } from '@/screens/admin/Updates';
import type { Props } from '@/screens/admin/Updates';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Updates', href: index() }] },
});
const props = defineProps<Props>();
const { selected, docker, result, latest, command, form, date, refresh } =
    useUpdates(props);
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
                        <p
                            v-if="release.notes"
                            class="mt-4 max-h-72 overflow-auto text-sm leading-relaxed wrap-anywhere whitespace-pre-wrap"
                        >
                            {{ release.notes }}
                        </p>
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
                    <div
                        v-for="line in result?.available && !failed
                            ? [command + ' --check', command]
                            : [command + ' --check']"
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
                <section class="space-y-3 rounded-xl border p-5">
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
