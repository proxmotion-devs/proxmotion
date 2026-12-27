<script setup lang="ts">
import { Search } from '@lucide/vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Link } from '@inertiajs/vue3';
import {
    useBulkActions,
    useServerListToolbar,
    type ServerList,
} from '@proxmotion/theme-sdk';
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
const { applied } = filters;
const { actions } = useBulkActions(props.list);
</script>
<template>
    <div class="flex flex-wrap items-center gap-4">
        <form
            class="flex w-full gap-2 sm:w-auto"
            role="search"
            data-test="server-search"
            @submit.prevent="filters.apply"
        >
            <Input
                v-model="filters.draft.search"
                type="search"
                class="min-w-0 flex-1 sm:w-96 sm:flex-none"
                :placeholder="$t('Hostname, IP address, billing ID or VMID')"
                :aria-label="$t('Search servers')"
            />
            <Button
                type="submit"
                variant="outline"
                size="icon"
                :aria-label="$t('Search')"
            >
                <Search class="h-4 w-4" />
            </Button>
        </form>
        <NativeSelect
            v-model="statusFilter"
            :options="statusOptions"
            class="w-48"
            :aria-label="$t('Status')"
            data-test="status-filter"
        />
        <!-- A chosen status already says which servers are listed. -->
        <Label
            v-if="!applied.status"
            class="flex min-h-9 items-center gap-2 font-normal"
        >
            <Checkbox
                :model-value="applied.showTerminated"
                @update:model-value="toggleTerminated"
            />
            {{ $t('Show deleted servers') }}
        </Label>
    </div>

    <div v-if="rows.length" class="flex flex-wrap items-center gap-4">
        <Label class="flex min-h-9 items-center gap-2 font-normal">
            <Checkbox
                :model-value="
                    state === 'some' ? 'indeterminate' : state === 'all'
                "
                data-test="select-all-servers"
                :disabled="!canSelectAll"
                @update:model-value="toggleAll($event === true)"
            />
            {{ $t('Select eligible servers on this page') }}
        </Label>
        <Button
            v-for="action in actions"
            :key="action.key"
            variant="outline"
            as-child
        >
            <Link :href="action.href" :data-test="`bulk-${action.key}`">{{
                $t(action.label)
            }}</Link>
        </Button>
        <Button
            v-if="selected.length"
            variant="destructive"
            @click="emit('choose')"
        >
            {{
                $t('Delete selected servers (:count)', {
                    count: String(selected.length),
                })
            }}
        </Button>
    </div>
</template>
