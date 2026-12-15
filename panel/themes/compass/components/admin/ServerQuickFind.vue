<script setup lang="ts">
import { onMounted, onBeforeUnmount, ref, watch } from 'vue';
import { useGlobalSearch, useLocale } from '@proxmotion/theme-sdk';
const {
    query,
    open,
    attributes,
    groups,
    matches,
    incomplete,
    state,
    active,
    listId,
    keys,
    suggest,
    dismiss,
    submit,
    find,
    openGroup,
} = useGlobalSearch();
const { t } = useLocale();
const input = ref<HTMLInputElement>();
function shortcut(event: KeyboardEvent) {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        input.value?.focus();
        input.value?.select();
        if (!open.value) suggest();
    }
}
function leave(event: FocusEvent) {
    if (
        !(event.currentTarget as HTMLElement).contains(
            event.relatedTarget as Node | null,
        )
    )
        dismiss();
}
watch(
    active,
    (index) => {
        if (index >= 0)
            document
                .getElementById(listId + '-' + index)
                ?.scrollIntoView({ block: 'nearest' });
    },
    { flush: 'post' },
);
onMounted(() => window.addEventListener('keydown', shortcut));
onBeforeUnmount(() => window.removeEventListener('keydown', shortcut));
</script>
<template>
    <form
        role="search"
        class="relative"
        data-compass="search"
        @submit.prevent="submit()"
        @focusout="leave"
    >
        <input
            ref="input"
            v-model="query"
            v-bind="attributes"
            type="search"
            maxlength="100"
            autocomplete="off"
            :aria-label="t('Search servers, infrastructure and pages')"
            :placeholder="t('Search panel')"
            class="w-24 rounded-full border px-3 py-2 text-sm sm:w-56"
            @keydown="keys"
            @focus="!open && suggest()"
            @click="!open && suggest()"
        />
        <div v-if="open" class="compass-popover text-sm" @mousedown.prevent>
            <p role="status">
                {{
                    state === 'loading'
                        ? t('Searching the panel…')
                        : state === 'error'
                          ? t('Search is unavailable.')
                          : incomplete
                            ? t('Some results are unavailable.')
                            : matches.length
                              ? t('Search results: :count', {
                                    count: String(matches.length),
                                })
                              : t('No matching results.')
                }}
            </p>
            <button
                v-if="state === 'error' || incomplete"
                type="button"
                @click="suggest"
            >
                {{ t('Try again') }}
            </button>
            <div :id="listId" role="listbox">
                <div
                    v-for="group in groups"
                    :key="group.type"
                    role="group"
                    :aria-label="t(group.title)"
                >
                    <h3 class="mt-2 border-t pt-2 font-semibold">
                        {{ t(group.title) }}
                    </h3>
                    <button
                        v-for="item in group.items"
                        :id="listId + '-' + item.position"
                        :key="item.position"
                        type="button"
                        role="option"
                        tabindex="-1"
                        :aria-selected="active === item.position"
                        class="block w-full text-left"
                        @click="find(item)"
                    >
                        {{ item.label }} <small>{{ item.context }}</small>
                    </button>
                </div>
            </div>
            <template v-for="group in groups" :key="group.type">
                <button
                    v-if="group.more"
                    type="button"
                    @click="openGroup(group)"
                >
                    {{
                        t('Open :resource', {
                            resource: t(
                                group.type === 'node'
                                    ? 'Clusters'
                                    : group.title,
                            ),
                        })
                    }}
                </button>
            </template>
            <button type="button" @click="find()">
                {{ t('View all server results') }}
            </button>
        </div>
    </form>
</template>
