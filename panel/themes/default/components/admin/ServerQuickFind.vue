<script setup lang="ts">
import { watch } from 'vue';
import { createReusableTemplate, onClickOutside } from '@vueuse/core';
import ServerStatusBadge from '@/components/admin/ServerStatusBadge.vue';
import { Search } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { useGlobalSearch } from '@proxmotion/theme-sdk';
const {
    query,
    open,
    phoneOpen,
    active,
    state,
    listId,
    matches,
    groups,
    incomplete,
    attributes,
    keys,
    find,
    dismiss,
    suggest,
    openGroup,
    submit,
} = useGlobalSearch();
watch(
    active,
    (position) => {
        if (position >= 0)
            document
                .getElementById(listId + '-' + position)
                ?.scrollIntoView({ block: 'nearest' });
    },
    { flush: 'post' },
);
const [DefineResults, Results] = createReusableTemplate();
const desktop = ref<HTMLElement | null>(null);
onClickOutside(desktop, () => {
    if (!phoneOpen.value) dismiss();
});
function leave(event: FocusEvent) {
    if (!desktop.value?.contains(event.relatedTarget as Node | null)) dismiss();
}
function focusSearch() {
    if (!open.value) suggest();
}
const input = ref<HTMLInputElement | null>(null);
const phoneInput = ref<HTMLInputElement | null>(null);

const isMac = computed(
    () =>
        typeof navigator !== 'undefined' &&
        /Mac|iPhone|iPad/.test(navigator.platform),
);

// The sheet focuses its search box rather than its first control.
const focusPhoneInput = (event: Event) => {
    event.preventDefault();
    phoneInput.value?.focus();
};

// Inertia may focus a destination row before the sheet finishes closing.
function restoreFocus(event: Event) {
    if (document.activeElement?.hasAttribute('data-search-key'))
        event.preventDefault();
}

const onKeydown = (event: KeyboardEvent) => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        if (window.matchMedia('(max-width: 639px)').matches) {
            phoneOpen.value = true;
            phoneInput.value?.focus();
            phoneInput.value?.select();
            if (phoneInput.value) focusSearch();
            return;
        }
        input.value?.focus();
        input.value?.select();
        focusSearch();
    }
};

onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
    <DefineResults>
        <div
            v-if="open"
            class="overflow-hidden rounded-xl border bg-popover text-popover-foreground shadow-lg"
            :class="phoneOpen ? '' : 'absolute top-full right-0 z-50 mt-2 w-96'"
        >
            <p
                role="status"
                :class="
                    matches.length
                        ? 'sr-only'
                        : 'p-3 text-sm text-muted-foreground'
                "
            >
                <template v-if="state === 'loading'">{{
                    $t('Searching the panel…')
                }}</template>
                <template v-else-if="state === 'error'">{{
                    $t('Search is unavailable.')
                }}</template>
                <template v-else-if="!matches.length">{{
                    $t('No matching results.')
                }}</template>
                <template v-else>{{
                    $t('Search results: :count', {
                        count: String(matches.length),
                    })
                }}</template>
            </p>
            <div
                v-if="incomplete || state === 'error'"
                class="flex items-center justify-between gap-2 px-3 py-2 text-sm"
            >
                <span v-if="incomplete" role="status">{{
                    $t('Some results are unavailable.')
                }}</span>
                <button type="button" class="underline" @click="suggest">
                    {{ $t('Try again') }}
                </button>
            </div>
            <div class="max-h-[48dvh] overflow-y-auto overscroll-contain">
                <div
                    :id="listId"
                    role="listbox"
                    :aria-label="$t('Search panel')"
                >
                    <div
                        v-for="group in groups"
                        :key="group.type"
                        role="group"
                        :aria-label="$t(group.title)"
                    >
                        <div
                            aria-hidden="true"
                            class="bg-muted px-3 py-1.5 text-xs font-semibold text-muted-foreground"
                        >
                            {{ $t(group.title) }}
                        </div>
                        <div
                            v-for="item in group.items"
                            :id="listId + '-' + item.position"
                            :key="item.key"
                            role="option"
                            :aria-selected="item.position === active"
                            class="flex cursor-pointer items-center justify-between gap-2 px-3 py-2 text-sm hover:bg-muted aria-selected:bg-accent aria-selected:text-accent-foreground"
                            @mousedown.prevent
                            @click="find(item)"
                        >
                            <div class="min-w-0">
                                <div class="truncate font-medium">
                                    {{ item.label }}
                                </div>
                                <div
                                    v-if="item.context"
                                    class="text-xs wrap-anywhere text-muted-foreground"
                                >
                                    {{ item.context }}
                                </div>
                            </div>
                            <ServerStatusBadge
                                v-if="item.status"
                                :status="item.status"
                            />
                        </div>
                    </div>
                </div>
                <template v-for="group in groups" :key="group.type">
                    <button
                        v-if="group.more"
                        type="button"
                        @click="openGroup(group)"
                        class="block border-t px-3 py-2 text-sm underline"
                    >
                        {{
                            $t('Open :resource', {
                                resource: $t(
                                    group.type === 'node'
                                        ? 'Clusters'
                                        : group.title,
                                ),
                            })
                        }}
                    </button>
                </template>
            </div>
            <button
                type="button"
                class="w-full border-t p-3 text-start text-sm font-medium hover:bg-muted focus-visible:ring-2 focus-visible:ring-inset"
                @click="find()"
            >
                {{ $t('View all server results') }}
            </button>
        </div>
    </DefineResults>
    <form
        ref="desktop"
        @focusout="leave"
        role="search"
        class="relative hidden sm:block"
        data-test="server-quick-find"
        @submit.prevent="submit()"
    >
        <Search
            class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
            aria-hidden="true"
        />
        <input
            ref="input"
            v-model="query"
            v-bind="phoneOpen ? {} : attributes"
            @keydown="keys"
            @focus="focusSearch"
            @click="focusSearch"
            maxlength="100"
            type="search"
            class="h-9 w-64 rounded-md border border-input bg-transparent pr-14 pl-8 text-sm shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 lg:w-80 dark:bg-input/30"
            :placeholder="$t('Search panel')"
            :aria-label="$t('Search servers, infrastructure and pages')"
            :aria-keyshortcuts="isMac ? 'Meta+K' : 'Control+K'"
            autocomplete="off"
            spellcheck="false"
        />
        <kbd
            class="pointer-events-none absolute top-1/2 right-2 -translate-y-1/2 rounded border bg-muted px-1.5 font-sans text-xs text-muted-foreground"
            aria-hidden="true"
            >{{ isMac ? '⌘K' : 'Ctrl K' }}</kbd
        >
        <Results v-if="!phoneOpen" />
    </form>

    <Sheet v-model:open="phoneOpen">
        <SheetTrigger as-child>
            <Button
                variant="ghost"
                size="icon"
                class="sm:hidden"
                :aria-label="$t('Search panel')"
                data-test="server-quick-find-phone"
            >
                <Search class="size-4" />
            </Button>
        </SheetTrigger>
        <SheetContent
            side="top"
            class="max-h-dvh overflow-y-auto p-4"
            @escape-key-down="keys"
            @open-auto-focus="focusPhoneInput"
            @close-auto-focus="restoreFocus"
        >
            <SheetHeader class="p-0 pr-8">
                <SheetTitle>{{ $t('Search panel') }}</SheetTitle>
                <SheetDescription>
                    {{ $t('Search servers, infrastructure and pages') }}
                </SheetDescription>
            </SheetHeader>
            <form role="search" class="flex gap-2" @submit.prevent="submit()">
                <input
                    ref="phoneInput"
                    v-bind="attributes"
                    @keydown="keys"
                    @focus="focusSearch"
                    @click="focusSearch"
                    maxlength="100"
                    v-model="query"
                    type="text"
                    inputmode="search"
                    enterkeyhint="search"
                    class="h-10 min-w-0 flex-1 rounded-md border border-input bg-transparent px-3 text-base shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                    :placeholder="$t('Search panel')"
                    :aria-label="$t('Search servers, infrastructure and pages')"
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck="false"
                    data-test="server-quick-find-phone-input"
                />
                <Button type="submit" size="lg">
                    {{ $t('Search') }}
                </Button>
            </form>
            <Results v-if="phoneOpen"
        /></SheetContent>
    </Sheet>
</template>
