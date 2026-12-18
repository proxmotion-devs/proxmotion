<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    type LocationEditorProps,
    screenLinks,
    infrastructureRemoval,
    useLocale,
    useLocationEditor,
} from '@proxmotion/theme-sdk';
import { ref } from 'vue';
const removing = ref(false);
function confirmRemoval(name: string, submit: (finish: () => void) => void) {
    if (removing.value || !window.confirm($tConfirm('Delete :name?', { name })))
        return;
    removing.value = true;
    submit(() => {
        removing.value = false;
    });
}
const { t: $tConfirm } = useLocale();
import { watch, nextTick } from 'vue';
defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Locations', href: screenLinks.locations() }],
    },
});
defineProps<LocationEditorProps>();
const {
    dialogOpen,
    form,
    openForm,
    templateExample,
    discardOpen,
    discard,
    failure,
    needsRefresh,
    refresh,
} = useLocationEditor();
const { values, errors, error, processing, submit } = form;
const labels = {
    name: 'Name',
    code: 'Code',
    country_code: 'Country code',
    description: 'Description',
    hostname_template: 'Hostname template',
    protected_networks: 'Protected networks',
} as const;
function message(key: string) {
    return Object.entries(errors.value)
        .filter(([name]) => name === key || name.startsWith(key + '.'))
        .map(([, v]) => v)
        .join(' ');
}
const editor = ref<HTMLFormElement>();
watch(failure, async () => {
    await nextTick();
    editor.value
        ?.querySelector<HTMLElement>('[aria-invalid="true"],[role="alert"]')
        ?.focus();
});
const remove = infrastructureRemoval;
</script>
<template>
    <Head :title="$t('Locations')" />
    <section data-compass="locations/Index" class="compass-panel grid gap-4">
        <h1>{{ $t('Locations') }}</h1>
        <button @click="openForm(null)">{{ $t('Add location') }}</button>
        <article v-for="loc in locations" :key="loc.uuid">
            {{ loc.name }} · {{ loc.code }} · {{ loc.clusters_count }} /
            {{ loc.ip_pools_count }}
            <button @click="openForm(loc)">{{ $t('Edit') }}</button
            ><button
                :disabled="removing"
                @click="
                    confirmRemoval(loc.name, (done) =>
                        remove.location(loc.uuid, done),
                    )
                "
            >
                {{ $t('Delete') }}
            </button>
        </article>
        <form
            ref="editor"
            v-if="dialogOpen"
            class="grid gap-2"
            @submit.prevent="submit"
        >
            <div v-for="(label, key) in labels" :key="key">
                <label :for="key">{{ $t(label) }}</label>
                <textarea
                    v-if="key === 'protected_networks'"
                    :id="key"
                    v-model="values[key]"
                    :aria-invalid="!!message(key)"
                    :aria-describedby="key + '-error'"
                />
                <input
                    v-else
                    :id="key"
                    v-model="values[key]"
                    :aria-invalid="!!message(key)"
                    :aria-describedby="key + '-error'"
                />
                <span :id="key + '-error'">{{ message(key) }}</span>
            </div>
            <output>{{ templateExample }}</output>
            <p v-if="error" tabindex="-1" role="alert">{{ error }}</p>
            <button type="button" v-if="needsRefresh" @click="refresh">
                {{ $t('Refresh') }}</button
            ><button :disabled="processing || needsRefresh">
                {{ $t('Save') }}</button
            ><button type="button" @click="dialogOpen = false">
                {{ $t('Cancel') }}
            </button>
        </form>
        <aside role="alert" v-if="discardOpen">
            {{ $t('Leave without saving?')
            }}<button @click="discard">{{ $t('Discard changes') }}</button
            ><button @click="discardOpen = false">{{ $t('Cancel') }}</button>
        </aside>
    </section>
</template>
