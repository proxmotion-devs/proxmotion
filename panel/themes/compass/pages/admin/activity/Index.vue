<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    useActivityLog,
    type ActivityLogProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ActivityLogProps>();
const { form, apply, reset, exportUrl, actorName, resultLabels } =
    useActivityLog(props);
</script>
<template>
    <Head :title="$t('Activity log')" />
    <section>
        <h1>{{ $t('Activity log') }}</h1>
        <form @submit.prevent="apply">
            <input v-model="form.q" :aria-label="$t('Search')" />
            <button type="submit">{{ $t('Filter') }}</button>
            <button type="button" @click="reset">{{ $t('Clear') }}</button>
            <a v-if="exportUrl" :href="exportUrl">{{ $t('Export CSV') }}</a>
        </form>
        <article v-for="entry in entries.data" :key="entry.id">
            <p>
                {{ entry.created_at }} · {{ entry.action }} ·
                {{ entry.actor.name ?? $t(actorName(entry)) }}
                <template v-if="entry.result">
                    · {{ $t(resultLabels[entry.result]) }}
                </template>
            </p>
            <p v-if="entry.subject.label">{{ entry.subject.label }}</p>
        </article>
    </section>
</template>
