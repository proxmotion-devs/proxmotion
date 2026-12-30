<script setup lang="ts">
import { Deferred, Link } from '@inertiajs/vue3';
import { ArrowUpRight } from '@lucide/vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import {
    screenLinks,
    type UpdatesProps,
    type useUpdates,
} from '@proxmotion/theme-sdk';

type Updates = ReturnType<typeof useUpdates>;
defineProps<{
    checked: UpdatesProps['checked'];
    result: Updates['result']['value'];
    selected: Updates['selected']['value'];
    labels: Updates['labels'];
    releaseNotes: Updates['releaseNotes'];
    preflight: UpdatesProps['preflight'];
    preflightTones: Updates['preflightTones'];
    can: UpdatesProps['can'];
}>();
</script>

<template>
    <section v-if="result?.entries.length" class="rounded-xl border">
        <h2 class="p-4 font-medium">{{ $t('Release notes') }}</h2>
        <details
            v-for="(release, i) in result.entries"
            :key="selected + release.version"
            :open="i === 0"
            class="border-t p-4"
        >
            <summary class="cursor-pointer text-sm font-medium">
                <span class="ml-2 font-mono">{{ release.version }}</span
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
                >{{ $t('Full release notes') }}<ArrowUpRight class="size-4"
            /></a>
        </details>
    </section>
    <p v-else class="text-sm text-muted-foreground">
        {{
            $t(
                checked
                    ? 'No published releases for this channel.'
                    : 'Check for updates to load the release list.',
            )
        }}
    </p>
    <details
        class="space-y-3 rounded-xl border p-4"
        data-test="update-preflight"
    >
        <summary class="cursor-pointer font-medium">
            {{ $t('All checks before the upgrade') }}
        </summary>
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
                <div class="flex items-center justify-between gap-2">
                    <span class="font-medium">{{ $t(item.label) }}</span>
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
    </details>
</template>
