<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Pagination from '@/components/admin/Pagination.vue';
import Heading from '@/components/Heading.vue';
import TaskList from '@/components/servers/TaskList.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { screenLinks, useTasks, type TasksProps } from '@proxmotion/theme-sdk';

/** The tasks of every server the administrator may see. */
defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Tasks', href: screenLinks.tasks() }],
    },
});
const props = defineProps<TasksProps>();
const {
    form,
    apply,
    show,
    clear,
    filtered,
    stateLabels,
    actorLabels,
    typeLabels,
} = useTasks(props);
</script>

<template>
    <Head title="Tasks" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Tasks"
            description="What ran on the servers, who started it and how it ended."
        />

        <form class="flex flex-col gap-3" @submit.prevent="apply">
            <div
                class="flex flex-wrap gap-1"
                role="group"
                :aria-label="$t('State')"
            >
                <Button
                    v-for="(label, state) in stateLabels"
                    :key="state"
                    type="button"
                    size="sm"
                    :variant="filters.state === state ? 'default' : 'outline'"
                    :aria-pressed="filters.state === state"
                    :data-test="`state-${state}`"
                    @click="show(state)"
                >
                    {{ $t(label) }}
                </Button>
            </div>
            <div
                class="grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-[2fr_1fr_1fr_1fr_1fr_auto]"
            >
                <div class="grid gap-1.5">
                    <Label for="task-search">{{ $t('Server') }}</Label>
                    <Input
                        id="task-search"
                        v-model="form.search"
                        type="search"
                        :placeholder="$t('Hostname, VMID or service id')"
                    />
                </div>
                <div class="grid gap-1.5">
                    <Label for="task-type">{{ $t('Operation') }}</Label>
                    <NativeSelect
                        id="task-type"
                        v-model="form.type"
                        :options="[
                            { value: '', label: $t('Any') },
                            ...types.map((value) => ({
                                value,
                                label: $t(typeLabels[value]),
                            })),
                        ]"
                        @update:model-value="apply"
                    />
                </div>
                <div class="grid gap-1.5">
                    <Label for="task-actor">{{ $t('Started by') }}</Label>
                    <NativeSelect
                        id="task-actor"
                        v-model="form.actor"
                        :options="[
                            { value: '', label: $t('Any') },
                            ...Object.entries(actorLabels).map(
                                ([value, label]) => ({
                                    value,
                                    label: $t(label),
                                }),
                            ),
                        ]"
                        @update:model-value="apply"
                    />
                </div>
                <div class="grid gap-1.5">
                    <Label for="task-cluster">{{ $t('Cluster') }}</Label>
                    <NativeSelect
                        id="task-cluster"
                        v-model="form.cluster"
                        :options="[
                            { value: '', label: $t('Any') },
                            ...clusters,
                        ]"
                        @update:model-value="apply"
                    />
                </div>
                <div class="grid gap-1.5">
                    <Label for="task-days">{{ $t('Period') }}</Label>
                    <NativeSelect
                        id="task-days"
                        v-model="form.days"
                        :options="[
                            { value: '', label: $t('Any') },
                            ...periods.map((days) => ({
                                value: String(days),
                                label: $t('Last :count days', {
                                    count: String(days),
                                }),
                            })),
                        ]"
                        @update:model-value="apply"
                    />
                </div>
                <div class="flex gap-2">
                    <Button type="submit" variant="outline">{{
                        $t('Search')
                    }}</Button>
                    <Button
                        v-if="filtered"
                        type="button"
                        variant="ghost"
                        data-test="clear"
                        @click="clear"
                        >{{ $t('Clear') }}</Button
                    >
                </div>
            </div>
            <p v-if="server" class="text-sm text-muted-foreground">
                {{ $t('Only tasks of') }}
                <Link
                    :href="screenLinks.showServer(server.uuid)"
                    class="font-medium underline underline-offset-4"
                    >{{ server.hostname }}</Link
                >
            </p>
        </form>

        <TaskList v-if="tasks.data.length > 0" :tasks="tasks.data" compact />
        <p
            v-else
            class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
        >
            {{
                filtered
                    ? $t('No tasks match these filters.')
                    : $t('No tasks yet.')
            }}
        </p>

        <Pagination :paginator="tasks" />
    </div>
</template>
