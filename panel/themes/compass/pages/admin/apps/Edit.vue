<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { reactive } from 'vue';
import {
    useRecipeEditor,
    type RecipeEditorProps,
    screenLinks,
    useLocale,
    useAppSystems,
} from '@proxmotion/theme-sdk';
const props = defineProps<RecipeEditorProps>();
const ui = reactive(useRecipeEditor(props));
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
ui.switchTab('yaml');
const systems = reactive(
    useAppSystems({
        get app() {
            return props.systems;
        },
        get osVersions() {
            return props.osVersions;
        },
    }),
);
function confirmAction(label: string, go: () => void) {
    if (window.confirm($tConfirm(label))) go();
}
</script>
<template>
    <Head :title="$t('Apps')" />
    <section class="grid gap-4">
        <h1>{{ $t('Apps') }}</h1>
        <Link :href="screenLinks.apps()">{{ $t('Apps') }}</Link>
        <h2>{{ app.name }}</h2>
        <p v-for="(error, key) in ui.errors" :key="key" role="alert">
            {{ error }}
        </p>
        <p v-for="issue in draft?.errors" :key="issue" role="alert">
            {{ issue }}
        </p>
        <label
            >recipe.yaml<textarea
                rows="16"
                class="w-full font-mono"
                v-model="ui.yamlText"
                :readonly="ui.readonly"
            />
        </label>
        <p v-if="ui.yamlError" role="alert">{{ ui.yamlError }}</p>
        <div v-for="file in ui.fileNames" :key="file">
            <button @click="ui.selectedFile = file">{{ file }}</button>
            <button
                v-if="!ui.readonly"
                @click="confirmAction('Delete', () => ui.removeFile(file))"
            >
                {{ $t('Delete') }}
            </button>
        </div>
        <label v-if="ui.selectedFile"
            >{{ ui.selectedFile
            }}<textarea
                rows="10"
                class="w-full font-mono"
                :readonly="ui.readonly || ui.selectedFile.startsWith('_lib/')"
                v-model="ui.selectedContent"
            />
        </label>
        <template v-if="!ui.readonly">
            <label
                >{{ $t('Name')
                }}<input type="text" v-model="ui.newFile" /></label
            ><button type="button" @click="ui.addFile">
                {{ $t('Add file') }}
            </button>
            <button type="button" @click="ui.saveDraft" :disabled="ui.saving">
                {{ $t('Save draft') }}
            </button>
            <label
                >{{ $t('Import app')
                }}<input type="file" @change="ui.importDraft"
            /></label>
            <div v-if="ui.confirmingImport">
                <button
                    type="button"
                    :disabled="ui.importing"
                    @click="ui.runImport"
                >
                    {{ $t('Replace draft') }}</button
                ><button
                    type="button"
                    :disabled="ui.importing"
                    @click="ui.confirmingImport = false"
                >
                    {{ $t('Cancel') }}
                </button>
            </div>
            <button
                v-if="draft && published"
                @click="confirmAction('Discard draft', ui.discardDraft)"
            >
                {{ $t('Discard draft') }}
            </button>
            <button
                v-if="app.source === 'custom' && !app.installed"
                :disabled="removing"
                @click="confirmRemoval(app.name, ui.removeRecipe)"
            >
                {{ $t('Delete') }}
            </button>
            <template v-if="draft && !draft.errors.length">
                <button type="button" @click="ui.publishOpen = true">
                    {{ $t('Publish') }}
                </button>
                <template v-if="ui.publishOpen"
                    ><form
                        class="grid gap-3 border p-4"
                        @submit.prevent="ui.submitPublish"
                    >
                        <label
                            >{{ $t('Version change')
                            }}<select v-model="ui.publishForm.bump">
                                <option
                                    v-for="o in ui.bumps"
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
                            v-for="(message, key) in ui.publishForm.errors"
                            :key="key"
                        >
                            {{ message }}
                        </p>
                        <button :disabled="ui.publishForm.processing || false">
                            {{ $t('Publish') }}</button
                        ><button type="button" @click="ui.publishOpen = false">
                            {{ $t('Cancel') }}
                        </button>
                    </form></template
                >
                <button
                    type="button"
                    @click="ui.openTrial"
                    :disabled="!ui.serverOptions.some((o) => !o.disabled)"
                >
                    {{ $t('Try') }}
                </button>
                <template v-if="ui.trialOpen"
                    ><form
                        class="grid gap-3 border p-4"
                        @submit.prevent="ui.submitTrial"
                    >
                        <label
                            >{{ $t('Test server')
                            }}<select v-model="ui.trialForm.server">
                                <option
                                    v-for="o in ui.serverOptions"
                                    :key="String(o.value)"
                                    :value="o.value"
                                    :disabled="'disabled' in o && !!o.disabled"
                                >
                                    {{ o.label }}
                                </option>
                            </select></label
                        ><label v-for="field in trialInputs" :key="field.key"
                            >{{ field.key }}
                            <select
                                v-if="field.type === 'enum'"
                                v-model="ui.trialForm.inputs[field.key]"
                            >
                                <option v-for="o in field.options" :key="o">
                                    {{ o }}
                                </option>
                            </select>
                            <input
                                v-else-if="field.type === 'boolean'"
                                type="checkbox"
                                v-model="ui.trialForm.inputs[field.key]" />
                            <input
                                v-else
                                :type="
                                    field.type === 'password'
                                        ? 'password'
                                        : 'text'
                                "
                                autocomplete="off"
                                :required="field.required"
                                v-model="ui.trialForm.inputs[field.key]"
                        /></label>
                        <p
                            role="alert"
                            v-for="(message, key) in ui.trialForm.errors"
                            :key="key"
                        >
                            {{ message }}
                        </p>
                        <button
                            :disabled="
                                ui.trialForm.processing || !ui.trialForm.server
                            "
                        >
                            {{ $t('Try') }}</button
                        ><button type="button" @click="ui.trialOpen = false">
                            {{ $t('Cancel') }}
                        </button>
                    </form></template
                >
            </template></template
        >
        <button
            v-if="app.modified"
            @click="
                confirmAction('Back to bundled version', ui.revertToBundled)
            "
        >
            {{ $t('Back to bundled version') }}
        </button>
        <button type="button" @click="ui.openCopy">{{ $t('Copy') }}</button
        ><template v-if="ui.copyOpen"
            ><form
                class="grid gap-3 border p-4"
                @submit.prevent="ui.submitCopy"
            >
                <label
                    >{{ $t('Slug')
                    }}<input type="text" v-model="ui.copyForm.slug" /></label
                ><label
                    >{{ $t('Name')
                    }}<input type="text" v-model="ui.copyForm.name"
                /></label>
                <p
                    role="alert"
                    v-for="(message, key) in ui.copyForm.errors"
                    :key="key"
                >
                    {{ message }}
                </p>
                <button :disabled="ui.copyForm.processing || false">
                    {{ $t('Copy') }}</button
                ><button type="button" @click="ui.copyOpen = false">
                    {{ $t('Cancel') }}
                </button>
            </form></template
        >
        <fieldset>
            <legend>{{ $t('Operating systems') }}</legend>
            <label v-for="v in osVersions" :key="v.id"
                ><input
                    type="checkbox"
                    :checked="systems.ticked.includes(v.id)"
                    :disabled="
                        systems.saving ||
                        (!systems.fits(v) && !systems.ticked.includes(v.id))
                    "
                    @change="
                        systems.tick(
                            v.id,
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                />{{ v.system }} {{ v.version }}</label
            >
            <p role="alert">{{ systems.error }}</p>
        </fieldset>
        <article v-for="run in trials" :key="run.uuid">
            <Link :href="screenLinks.showServer(run.server.uuid)">{{
                run.server.hostname
            }}</Link>
            {{ run.version }} {{ $t(ui.trialStatusLabels[run.status]) }}
            {{ run.step }} {{ run.progress }}% {{ run.error }}
        </article>
        <h2>{{ $t('Versions') }}</h2>
        <a
            v-for="v in ui.versionOptions"
            :key="v.value"
            :href="ui.exportUrl(v.value)"
            >{{ v.label }} · {{ $t('Export zip') }}</a
        >
        <label
            >{{ $t('From')
            }}<select v-model="ui.diffFrom">
                <option
                    v-for="o in ui.versionOptions"
                    :key="String(o.value)"
                    :value="o.value"
                    :disabled="'disabled' in o && !!o.disabled"
                >
                    {{ o.label }}
                </option>
            </select></label
        ><label
            >{{ $t('To')
            }}<select v-model="ui.diffTo">
                <option
                    v-for="o in ui.versionOptions"
                    :key="String(o.value)"
                    :value="o.value"
                    :disabled="'disabled' in o && !!o.disabled"
                >
                    {{ o.label }}
                </option>
            </select></label
        ><button type="button" @click="ui.loadDiff">{{ $t('Compare') }}</button>
        <p role="alert" v-if="ui.diffFailed">
            {{ $t('The versions could not be compared.') }}
        </p>
        <pre v-if="ui.diffText !== null">{{
            ui.diffText || $t('No differences.')
        }}</pre>
    </section>
</template>
