<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { useModulePage, type ModulePageProps } from '@proxmotion/theme-sdk';
import { ref } from 'vue';

const props = defineProps<ModulePageProps>();
const frameElement = ref<HTMLIFrameElement | null>(null);
const { state, height, attempt, loadAgain } = useModulePage(
    props,
    frameElement,
);
</script>

<template>
    <Head :title="module.name" />
    <section data-compass="modules/Show" class="compass-panel grid gap-4">
        <div>
            <h1 class="wrap-anywhere">{{ module.name }}</h1>
            <p class="text-sm wrap-anywhere text-muted-foreground">
                {{ $t('Made by :publisher', { publisher: module.publisher }) }}
            </p>
        </div>
        <nav
            v-if="pages.length > 1"
            class="flex flex-wrap gap-3"
            :aria-label="module.name"
        >
            <Link
                v-for="item in pages"
                :key="item.key"
                :href="item.href"
                :aria-current="item.current ? 'page' : undefined"
                >{{ item.title }}</Link
            >
        </nav>
        <div v-if="state === 'failed'" role="alert" class="grid gap-2">
            <p>{{ $t('The module page did not respond in time.') }}</p>
            <button type="button" class="w-fit" @click="loadAgain">
                {{ $t('Load again') }}
            </button>
        </div>
        <template v-else>
            <p v-if="state === 'loading'" role="status">
                {{ $t('Loading module page…') }}
            </p>
            <div class="border">
                <iframe
                    :key="attempt"
                    ref="frameElement"
                    :src="frame"
                    :title="`${module.name}: ${page.title}`"
                    sandbox="allow-scripts allow-forms"
                    referrerpolicy="no-referrer"
                    :style="{ height: `${height}px` }"
                    class="block w-full"
                />
            </div>
        </template>
    </section>
</template>
