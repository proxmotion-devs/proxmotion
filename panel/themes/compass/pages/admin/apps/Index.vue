<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { reactive } from 'vue';
import {
    useAppCatalog,
    type AppCatalogProps,
    catalogLinks,
    useLocale,
    useAppSystems,
    type AppCatalogProps as Catalog,
} from '@proxmotion/theme-sdk';
const props = defineProps<AppCatalogProps>();
const ui = reactive(useAppCatalog(props));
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
import { defineComponent, h, type PropType } from 'vue';
const Systems = defineComponent({
    props: {
        app: {
            type: Object as PropType<Catalog['apps'][number]>,
            required: true,
        },
    },
    setup(p) {
        const picker = reactive(
            useAppSystems({
                get app() {
                    return p.app;
                },
                get osVersions() {
                    return props.osVersions;
                },
            }),
        );
        return () =>
            h('fieldset', [
                h('legend', $tConfirm('Operating systems')),
                ...props.osVersions.map((v) =>
                    h('label', [
                        h('input', {
                            type: 'checkbox',
                            checked: picker.ticked.includes(v.id),
                            disabled:
                                picker.saving ||
                                (!picker.fits(v) &&
                                    !picker.ticked.includes(v.id)),
                            onChange: (e: Event) =>
                                picker.tick(
                                    v.id,
                                    (e.target as HTMLInputElement).checked,
                                ),
                        }),
                        v.system + ' ' + v.version,
                    ]),
                ),
                h('p', { role: 'alert' }, picker.error ?? ''),
            ]);
    },
});
</script>
<template>
    <Head :title="$t('Apps')" />
    <section class="grid gap-4">
        <h1>{{ $t('Apps') }}</h1>
        <button type="button" @click="ui.openCreate">{{ $t('New app') }}</button
        ><template v-if="ui.createOpen"
            ><form
                class="grid gap-3 border p-4"
                @submit.prevent="ui.submitCreate"
            >
                <label
                    >{{ $t('Slug')
                    }}<input type="text" v-model="ui.createForm.slug" /></label
                ><label
                    >{{ $t('Name')
                    }}<input type="text" v-model="ui.createForm.name" /></label
                ><label
                    >{{ $t('Platform')
                    }}<select v-model="ui.createForm.platform">
                        <option
                            v-for="o in ui.platformOptions"
                            :key="String(o.value)"
                            :value="o.value"
                            :disabled="'disabled' in o && !!o.disabled"
                        >
                            {{ o.label }}
                        </option>
                    </select></label
                >
                <p
                    role="alert"
                    v-for="(message, key) in ui.createForm.errors"
                    :key="key"
                >
                    {{ message }}
                </p>
                <button :disabled="ui.createForm.processing || false">
                    {{ $t('New app') }}</button
                ><button type="button" @click="ui.createOpen = false">
                    {{ $t('Cancel') }}
                </button>
            </form></template
        >
        <button type="button" @click="ui.openImport">
            {{ $t('Import app') }}</button
        ><template v-if="ui.importOpen"
            ><form
                class="grid gap-3 border p-4"
                @submit.prevent="ui.submitImport"
            >
                <label
                    >{{ $t('Import app')
                    }}<input
                        type="file"
                        required
                        @change="ui.pickArchive" /></label
                ><label
                    >{{ $t('Slug')
                    }}<input type="text" v-model="ui.importForm.slug" /></label
                ><label
                    >{{ $t('Name')
                    }}<input type="text" v-model="ui.importForm.name"
                /></label>
                <p
                    role="alert"
                    v-for="(message, key) in ui.importForm.errors"
                    :key="key"
                >
                    {{ message }}
                </p>
                <button :disabled="ui.importForm.processing || false">
                    {{ $t('Import app') }}</button
                ><button type="button" @click="ui.importOpen = false">
                    {{ $t('Cancel') }}
                </button>
            </form></template
        >
        <button type="button" @click="ui.openPackage">
            {{ $t('Install package') }}</button
        ><template v-if="ui.packageOpen"
            ><form
                class="grid gap-3 border p-4"
                @submit.prevent="ui.submitPackage"
            >
                <label
                    >{{ $t('Install package')
                    }}<input type="file" required @change="ui.pickPackage"
                /></label>
                <p
                    role="alert"
                    v-for="(message, key) in ui.packageForm.errors"
                    :key="key"
                >
                    {{ message }}
                </p>
                <button :disabled="ui.packageForm.processing || false">
                    {{ $t('Install package') }}</button
                ><button type="button" @click="ui.packageOpen = false">
                    {{ $t('Cancel') }}
                </button>
            </form></template
        >
        <label
            >{{ $t('Platform')
            }}<select v-model="ui.platformFilter">
                <option
                    v-for="o in ui.platformFilterOptions"
                    :key="String(o.value)"
                    :value="o.value"
                    :disabled="'disabled' in o && !!o.disabled"
                >
                    {{ o.label }}
                </option>
            </select></label
        ><label
            >{{ $t('Operating system')
            }}<select v-model="ui.osFilter">
                <option
                    v-for="o in ui.osOptions"
                    :key="String(o.value)"
                    :value="o.value"
                    :disabled="'disabled' in o && !!o.disabled"
                >
                    {{ o.label }}
                </option>
            </select></label
        >
        <button type="button" @click="ui.clearFilters">
            {{ $t('Clear filters') }}
        </button>
        <p v-if="!ui.filteredApps.length">
            {{ $t('No apps match the filters.') }}
        </p>
        <article
            v-for="app in ui.filteredApps"
            :key="app.slug"
            class="grid gap-2 border p-4"
        >
            <Link :href="catalogLinks.recipe(app.slug)"
                >{{ app.name }} · {{ app.version }}</Link
            >
            <p>{{ ui.describe(app.description) }}</p>
            <p>{{ ui.tickedLabel(app.os_version_ids) }}</p>
            <button
                type="button"
                @click="
                    ui.systemsSlug =
                        ui.systemsSlug === app.slug ? null : app.slug
                "
            >
                {{ $t('Choose systems') }}
            </button>
            <Systems v-if="ui.systemsSlug === app.slug" :app="app" />
            <button
                v-if="app.published"
                @click="ui.toggle(app.slug, !app.is_active)"
            >
                {{ $t(app.is_active ? 'Deactivate' : 'Activate') }}
            </button>
            <button
                v-if="app.source === 'bundled' && !app.in_use"
                :disabled="removing"
                @click="
                    confirmRemoval(app.name, (finish) =>
                        ui.removePackage(app.slug, finish),
                    )
                "
            >
                {{ $t('Delete') }}
            </button>
        </article>
    </section>
</template>
