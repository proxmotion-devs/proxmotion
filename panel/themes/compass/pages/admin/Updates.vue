<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { useUpdates, type UpdatesProps } from '@proxmotion/theme-sdk';
const props = defineProps<UpdatesProps>();
const { selected, docker, result, commands, form, labels, refresh, date } =
    useUpdates(props);
</script>
<template>
    <Head :title="$t('Updates')" />
    <section>
        <h1>{{ $t('Updates') }}</h1>
        <p>{{ current }} · {{ checked ? date(checked) : $t('Never') }}</p>
        <button :disabled="form.processing" @click="refresh">
            {{ $t('Check for updates') }}
        </button>
        <p role="alert" v-if="failed">
            {{ $t('Check failed. Previous results may be out of date.') }}
        </p>
        <select v-model="selected" :aria-label="$t('Updates')">
            <option v-for="(label, key) in labels" :key="key" :value="key">
                {{ $t(label) }}
            </option>
        </select>
        <label><input type="checkbox" v-model="docker" />Docker Compose</label>
        <pre v-for="line in commands" :key="line">{{ line }}</pre>
        <article v-for="entry in result?.entries" :key="entry.version">
            <a :href="entry.url">{{ entry.version }}</a>
            <p>{{ entry.notes }}</p>
        </article>
        <ul>
            <li v-for="item in history" :key="item.seen">
                {{ item.version }} · {{ date(item.seen) }}
            </li>
        </ul>
        <p role="alert" v-for="(error, key) in form.errors" :key="key">
            {{ error }}
        </p>
    </section>
</template>
