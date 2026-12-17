<script setup lang="ts">
import { useServerListToolbar, type ServerList } from '@proxmotion/theme-sdk';
const props = defineProps<{ list: ServerList }>();
const emit = defineEmits<{ choose: [] }>();
const {
    filters,
    statusOptions,
    statusFilter,
    toggleTerminated,
    rows,
    selected,
    state,
    canSelectAll,
    toggleAll,
} = useServerListToolbar(props.list);
const { applied, draft, pending } = filters;
</script>
<template>
    <section class="compass-tools" data-compass="server-tools">
        <form
            role="search"
            data-test="server-search"
            class="flex min-w-0 flex-wrap gap-2"
            @submit.prevent="filters.apply"
        >
            <input
                v-model="draft.search"
                type="search"
                :aria-label="$t('Search servers')"
                :placeholder="$t('Search servers')"
                class="min-w-0 flex-1 basis-48"
            />
            <button :disabled="pending" type="submit">
                {{ $t('Search') }}
            </button>
            <button type="button" :disabled="pending" @click="filters.reset">
                {{ $t('Clear filters') }}
            </button>
        </form>
        <div class="flex flex-wrap items-center gap-4">
            <select
                v-model="statusFilter"
                data-test="status-filter"
                :aria-label="$t('Status')"
            >
                <option
                    v-for="option in statusOptions"
                    :key="option.value"
                    :value="option.value"
                >
                    {{ option.label }}
                </option>
            </select>
            <label v-if="!applied.status"
                ><input
                    type="checkbox"
                    :checked="applied.showTerminated"
                    @change="
                        toggleTerminated(
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                />
                {{ $t('Show deleted servers') }}</label
            >
        </div>
        <div
            v-if="rows.length"
            class="flex flex-wrap items-center justify-between gap-3 border-t pt-3"
        >
            <label
                ><input
                    type="checkbox"
                    data-test="select-all-servers"
                    :checked="state === 'all'"
                    :indeterminate.prop="state === 'some'"
                    :disabled="!canSelectAll"
                    @change="
                        toggleAll(($event.target as HTMLInputElement).checked)
                    "
                />
                {{ $t('Select eligible servers on this page') }}</label
            >
            <button
                v-if="selected.length"
                class="text-destructive"
                type="button"
                @click="emit('choose')"
            >
                {{
                    $t('Delete selected servers (:count)', {
                        count: String(selected.length),
                    })
                }}
            </button>
        </div>
    </section>
</template>
