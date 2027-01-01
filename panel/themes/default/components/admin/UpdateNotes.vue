<script setup lang="ts">
import { ArrowUpRight } from '@lucide/vue';
import { type UpdatesProps, type useUpdates } from '@proxmotion/theme-sdk';

type Updates = ReturnType<typeof useUpdates>;
defineProps<{
    checked: UpdatesProps['checked'];
    result: Updates['result']['value'];
    selected: Updates['selected']['value'];
    labels: Updates['labels'];
    releaseNotes: Updates['releaseNotes'];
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
</template>
