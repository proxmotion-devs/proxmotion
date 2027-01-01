<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { useModulePage, type ModulePageProps } from '@proxmotion/theme-sdk';
import { ref } from 'vue';
import Notice from '@/components/admin/Notice.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

const props = defineProps<ModulePageProps>();
const frameElement = ref<HTMLIFrameElement | null>(null);
const { state, height, attempt, loadAgain } = useModulePage(
    props,
    frameElement,
);
</script>

<template>
    <Head :title="module.name" />

    <div class="flex flex-col gap-6 p-4">
        <header class="space-y-0.5">
            <h1 class="text-xl font-semibold tracking-tight wrap-anywhere">
                {{ module.name }}
            </h1>
            <p class="text-xs wrap-anywhere text-muted-foreground">
                {{ $t('Made by :publisher', { publisher: module.publisher }) }}
            </p>
        </header>

        <nav
            v-if="pages.length > 1"
            class="-mt-2 flex [scrollbar-width:none] gap-1 overflow-x-auto border-b"
            :aria-label="module.name"
        >
            <Link
                v-for="item in pages"
                :key="item.key"
                :href="item.href"
                class="-mb-px inline-flex h-9 shrink-0 items-center border-b-2 px-3 text-sm whitespace-nowrap outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:ring-inset"
                :class="
                    item.current
                        ? 'border-foreground font-medium text-foreground'
                        : 'border-transparent text-muted-foreground hover:text-foreground'
                "
                :aria-current="item.current ? 'page' : undefined"
                :data-test="`module-page-${item.key}`"
            >
                {{ item.title }}
            </Link>
        </nav>

        <Notice v-if="state === 'failed'" tone="danger" role="alert">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p>{{ $t('The module page did not respond in time.') }}</p>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    class="bg-background"
                    data-test="module-load-again"
                    @click="loadAgain"
                >
                    {{ $t('Load again') }}
                </Button>
            </div>
        </Notice>

        <div v-else class="grid min-w-0 gap-3">
            <p
                v-if="state === 'loading'"
                role="status"
                class="flex items-center gap-2 text-sm text-muted-foreground"
            >
                <Spinner />
                <span>{{ $t('Loading module page…') }}</span>
            </p>
            <!-- The border is outside: the height is the height of the content. -->
            <div class="overflow-hidden rounded-xl border bg-background">
                <iframe
                    :key="attempt"
                    ref="frameElement"
                    :src="frame"
                    :title="`${module.name}: ${page.title}`"
                    sandbox="allow-scripts allow-forms"
                    referrerpolicy="no-referrer"
                    :style="{ height: `${height}px` }"
                    class="block w-full"
                    data-test="module-frame"
                />
            </div>
        </div>
    </div>
</template>
