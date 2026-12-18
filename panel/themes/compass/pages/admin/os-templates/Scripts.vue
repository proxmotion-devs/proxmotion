<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { reactive } from 'vue';
import {
    useTemplateScripts,
    type TemplateScriptsProps,
    useLocale,
    useGuestScriptRuns,
    useCustomScript,
    type CustomScript,
    catalogLinks,
} from '@proxmotion/theme-sdk';
const props = defineProps<TemplateScriptsProps>();
const ui = reactive(useTemplateScripts(props));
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
import {
    defineComponent,
    type PropType,
    type SlotsType,
    type UnwrapNestedRefs,
} from 'vue';
const runs = reactive(useGuestScriptRuns());
const Script = defineComponent({
    props: {
        script: { type: Object as PropType<CustomScript>, required: true },
        position: { type: Number, required: true },
    },
    slots: Object as SlotsType<{
        default: { card: UnwrapNestedRefs<ReturnType<typeof useCustomScript>> };
    }>,
    setup(p, { slots }) {
        const card = reactive(
            useCustomScript(
                {
                    get template() {
                        return props.template;
                    },
                    get script() {
                        return p.script;
                    },
                    get runs() {
                        return props.customLogs[p.script.uuid] ?? [];
                    },
                    get servers() {
                        return props.servers;
                    },
                    eventTitles: ui.eventTitles,
                    get canTrace() {
                        return props.canTrace;
                    },
                    maxBytes: props.maxBytes,
                    get first() {
                        return p.position === 0;
                    },
                    get last() {
                        return p.position === props.customScripts.length - 1;
                    },
                },
                (after) => ui.follow(p.script.uuid, after),
            ),
        );
        return () => slots.default({ card });
    },
});
function confirmAction(label: string, go: () => void) {
    if (window.confirm($tConfirm(label))) go();
}
</script>
<template>
    <Head :title="$t('Scripts')" />
    <section class="grid gap-4">
        <h1>{{ $t('Scripts') }}</h1>
        <Link :href="catalogLinks.templates()">{{ template.name }}</Link>
        <article
            class="grid gap-2 border p-4"
            v-for="slot in scripts"
            :key="slot.event"
        >
            <h2>{{ $t(ui.eventTitles[slot.event]) }}</h2>
            <p>
                {{ $t(ui.eventDescriptions[slot.event]) }} ·
                {{ ui.timeLimit(slot.timeout_seconds) }}
            </p>
            <textarea
                rows="9"
                :aria-label="$t(ui.eventTitles[slot.event])"
                v-model="ui.forms[slot.event].script"
            />
            <p role="alert">{{ ui.forms[slot.event].errors.script }}</p>
            <button
                type="button"
                @click="ui.save(slot.event)"
                :disabled="
                    !ui.forms[slot.event].isDirty ||
                    ui.forms[slot.event].processing
                "
            >
                {{ $t('Save draft') }}
            </button>
            <template v-if="slot.draft !== null">
                <button
                    :disabled="ui.forms[slot.event].isDirty"
                    @click="
                        confirmAction('Publish', () =>
                            ui.visit('publish', slot.event),
                        )
                    "
                >
                    {{ $t('Publish') }}
                </button>
                <button
                    @click="
                        confirmAction('Discard draft', () =>
                            ui.visit('discard', slot.event),
                        )
                    "
                >
                    {{ $t('Discard draft') }}
                </button></template
            >
            <button
                v-if="slot.content !== null"
                @click="
                    confirmAction('Reset to default', () =>
                        ui.visit('destroy', slot.event),
                    )
                "
            >
                {{ $t('Reset to default') }}
            </button>
            <template
                v-if="
                    slot.can_be_tried &&
                    servers.length &&
                    (slot.content !== null ||
                        slot.draft !== null ||
                        slot.default !== null)
                "
            >
                <label
                    >{{ $t('Server')
                    }}<select v-model="ui.tryOn[slot.event]">
                        <option
                            v-for="o in servers"
                            :key="String(o.value)"
                            :value="o.value"
                            :disabled="'disabled' in o && !!o.disabled"
                        >
                            {{ o.label }}
                        </option>
                    </select></label
                >
                <label v-if="canTrace"
                    ><input type="checkbox" v-model="ui.trace[slot.event]" />sh
                    -x</label
                >
                <button
                    :disabled="
                        ui.forms[slot.event].isDirty || !ui.tryOn[slot.event]
                    "
                    @click="ui.tryScript(slot)"
                >
                    {{
                        $t(
                            slot.draft !== null
                                ? 'Run draft on server'
                                : 'Run on server',
                        )
                    }}
                </button></template
            >
            <button
                v-for="run in logs[slot.event]"
                :key="run.uuid"
                @click="runs.details(run)"
            >
                {{ run.server }} · {{ $t(runs.statusLabels[run.status]) }}
                {{ run.started_at }}
            </button>
        </article>
        <form
            v-if="ui.draftRun"
            @submit.prevent="
                ui.draftRun.submit(() => (ui.draftRunOpen = false))
            "
        >
            <p>
                {{
                    $t(
                        'This is not a test server. The draft has not been published yet and runs on it as root, or as SYSTEM on Windows. Try drafts on a test server first.',
                    )
                }}
            </p>
            <label
                >{{ ui.draftRun.hostname
                }}<input
                    v-model="ui.draftRun.confirm_hostname"
                    autocomplete="off"
            /></label>
            <p role="alert">{{ ui.draftRun.error }}</p>
            <button :disabled="!ui.draftRun.matches || ui.draftRun.processing">
                {{ $t('Run draft') }}
            </button>
            <button type="button" @click="ui.draftRunOpen = false">
                {{ $t('Cancel') }}
            </button>
        </form>
        <button type="button" @click="ui.openSettings(null)">
            {{ $t('Add script') }}
        </button>
        <template v-if="ui.settingsOpen"
            ><form
                class="grid gap-3 border p-4"
                @submit.prevent="ui.saveSettings"
            >
                <label
                    >{{ $t('Name')
                    }}<input type="text" v-model="ui.settings.name" /></label
                ><label
                    >{{ $t('Run by hand')
                    }}<input
                        type="checkbox"
                        v-model="ui.settings.manual" /></label
                ><label v-for="event in ui.events" :key="event"
                    ><input
                        type="checkbox"
                        v-model="ui.settings.events"
                        :value="event"
                    />{{ $t(ui.eventTitles[event]) }}</label
                >
                <p
                    role="alert"
                    v-for="(message, key) in ui.settings.errors"
                    :key="key"
                >
                    {{ message }}
                </p>
                <button :disabled="ui.settings.processing || false">
                    {{ $t('Save') }}</button
                ><button type="button" @click="ui.settingsOpen = false">
                    {{ $t('Cancel') }}
                </button>
            </form></template
        >
        <Script
            v-for="(script, i) in customScripts"
            :key="script.uuid"
            :script="script"
            :position="i"
            v-slot="{ card }"
        >
            <article class="grid gap-2 border p-4">
                <h2>{{ script.name }}</h2>
                <button type="button" @click="ui.openSettings(script)">
                    {{ $t('Edit') }}</button
                ><button
                    type="button"
                    @click="card.moveTo('up')"
                    :disabled="i === 0"
                >
                    {{ $t('Move up') }}</button
                ><button
                    type="button"
                    @click="card.moveTo('down')"
                    :disabled="i === customScripts.length - 1"
                >
                    {{ $t('Move down') }}
                </button>
                <button
                    type="button"
                    @click="confirmRemoval(script.name, card.remove)"
                >
                    {{ $t('Delete') }}
                </button>
                <textarea
                    rows="9"
                    :aria-label="script.name"
                    v-model="card.form.script"
                />
                <p role="alert">{{ card.form.errors.script }}</p>
                <button
                    type="button"
                    @click="card.save"
                    :disabled="card.form.processing || !card.form.isDirty"
                >
                    {{ $t('Save draft') }}
                </button>
                <template v-if="script.draft !== null">
                    <button
                        type="button"
                        @click="confirmAction('Publish', card.publishDraft)"
                        :disabled="card.form.isDirty"
                    >
                        {{ $t('Publish') }}</button
                    ><button
                        type="button"
                        @click="
                            confirmAction('Discard draft', card.discardDraft)
                        "
                    >
                        {{ $t('Discard draft') }}
                    </button></template
                >
                <label
                    >{{ $t('Server')
                    }}<select v-model="card.tryOn.server">
                        <option
                            v-for="o in servers"
                            :key="String(o.value)"
                            :value="o.value"
                            :disabled="'disabled' in o && !!o.disabled"
                        >
                            {{ o.label }}
                        </option>
                    </select></label
                >
                <label v-if="canTrace"
                    ><input type="checkbox" v-model="card.tryOn.trace" />sh
                    -x</label
                >
                <button
                    :disabled="!card.tryOn.server || card.form.isDirty"
                    @click="card.tryScript"
                >
                    {{
                        $t(
                            script.draft !== null
                                ? 'Run draft on server'
                                : 'Run on server',
                        )
                    }}
                </button>
                <form
                    v-if="card.draftRun"
                    @submit.prevent="
                        card.draftRun.submit(() => (card.draftRunOpen = false))
                    "
                >
                    <p>
                        {{
                            $t(
                                'This is not a test server. The draft has not been published yet and runs on it as root, or as SYSTEM on Windows. Try drafts on a test server first.',
                            )
                        }}
                    </p>
                    <label
                        >{{ card.draftRun.hostname
                        }}<input
                            v-model="card.draftRun.confirm_hostname"
                            autocomplete="off"
                    /></label>
                    <p role="alert">{{ card.draftRun.error }}</p>
                    <button
                        :disabled="
                            !card.draftRun.matches || card.draftRun.processing
                        "
                    >
                        {{ $t('Run draft') }}
                    </button>
                    <button type="button" @click="card.draftRunOpen = false">
                        {{ $t('Cancel') }}
                    </button>
                </form>
                <button
                    v-for="run in customLogs[script.uuid]"
                    :key="run.uuid"
                    @click="runs.details(run)"
                >
                    {{ run.server }} · {{ $t(runs.statusLabels[run.status]) }}
                    {{ run.started_at }}
                </button>
            </article></Script
        >
        <aside v-if="runs.open">
            <p v-if="runs.loading">{{ $t('Loading…') }}</p>
            <p role="alert" v-if="runs.failed">
                {{ $t('The run could not be loaded.') }}
            </p>
            <template v-if="runs.detail"
                ><h2>{{ runs.detail.server }}</h2>
                <h3>{{ $t('Standard output') }}</h3>
                <pre>{{ runs.detail.stdout }}</pre>
                <h3>{{ $t('Error output') }}</h3>
                <pre>{{ runs.detail.stderr }}</pre>
                <h3>{{ $t('Inputs') }}</h3>
                <pre>{{ runs.inputsText }}</pre>
                <h3>{{ $t('Script that ran') }}</h3>
                <pre>{{ runs.detail.script }}</pre>
            </template>
            <button type="button" @click="runs.open = false">
                {{ $t('Close') }}
            </button>
        </aside>
    </section>
</template>
