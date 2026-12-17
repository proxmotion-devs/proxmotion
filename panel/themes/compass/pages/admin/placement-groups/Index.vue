<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    type PlacementGroupsProps,
    screenLinks,
    infrastructureRemoval,
    useLocale,
    usePlacementGroups,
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
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Placement groups', href: screenLinks.placementGroups() },
        ],
    },
});
const props = defineProps<PlacementGroupsProps>();
const {
    dialogOpen,
    form,
    openForm,
    locationNodes,
    chosenNodes,
    toggled,
    nodeNames,
    storageNames,
    submit,
} = usePlacementGroups(props);
const remove = infrastructureRemoval;
</script>
<template>
    <Head :title="$t('Placement groups')" />
    <section
        data-compass="placement-groups/Index"
        class="compass-panel grid gap-4"
    >
        <h1>{{ $t('Placement groups') }}</h1>
        <button :disabled="!locations.length" @click="openForm(null)">
            {{ $t('Add placement group') }}
        </button>
        <article v-for="g in groups" :key="g.uuid">
            {{ g.name }} · {{ nodeNames(g) }} · {{ storageNames(g)
            }}<button @click="openForm(g)">{{ $t('Edit') }}</button
            ><button
                :disabled="removing"
                @click="
                    confirmRemoval(g.name, (done) => remove.group(g.uuid, done))
                "
            >
                {{ $t('Delete') }}
            </button>
        </article>
        <form class="grid gap-2" v-if="dialogOpen" @submit.prevent="submit">
            <label>{{ $t('Name') }}<input v-model="form.name" required /></label
            ><label
                >{{ $t('Description') }}<input v-model="form.description"
            /></label>
            <label
                >{{ $t('Location')
                }}<select v-model="form.location">
                    <option
                        v-for="loc in locations"
                        :key="loc.value"
                        :value="loc.value"
                    >
                        {{ loc.label }}
                    </option>
                </select></label
            >
            <label v-for="n in locationNodes" :key="n.id"
                ><input
                    type="checkbox"
                    :checked="form.node_ids.includes(n.id)"
                    @change="
                        form.node_ids = toggled(
                            form.node_ids,
                            n.id,
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                />{{ n.cluster }} / {{ n.name }}
                {{ n.maintenance ? $t('Maintenance') : '' }}</label
            >
            <fieldset v-for="n in chosenNodes" :key="n.id">
                <legend>{{ n.name }}</legend>
                <label v-for="s in n.storages" :key="s.id"
                    ><input
                        v-model="form.storage_ids"
                        type="checkbox"
                        :value="s.id"
                    />{{ s.name }} · {{ s.type }} · {{ s.free_mib }} MiB</label
                >
            </fieldset>
            <p v-for="(msg, key) in form.errors" :key="key" role="alert">
                {{ msg }}
            </p>
            <button :disabled="form.processing">{{ $t('Save') }}</button
            ><button
                type="button"
                :disabled="form.processing"
                @click="dialogOpen = false"
            >
                {{ $t('Cancel') }}
            </button>
        </form>
    </section>
</template>
