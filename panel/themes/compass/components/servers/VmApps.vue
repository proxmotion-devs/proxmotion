<script setup lang="ts">
import {
    useLocale,
    type ServerDetailsProps,
    type useServerDetails,
} from '@proxmotion/theme-sdk';
const props = defineProps<{
    page: ServerDetailsProps;
    details: ReturnType<typeof useServerDetails>;
}>();
const { t } = useLocale();
const server = props.page.server.uuid;
import {
    useServerApps,
    useAppLog,
    useAppOutputs,
    useServerEntitlements,
} from '@proxmotion/theme-sdk';
const apps = useServerApps({
    server,
    get apps() {
        return props.page.apps;
    },
    get options() {
        return props.page.appOptions;
    },
    get unavailable() {
        return props.page.unavailableApps;
    },
    get disabled() {
        return !props.details.active.value || props.details.agentDown.value;
    },
});
const rights = useServerEntitlements({
    server,
    get entitlements() {
        return props.page.entitlements;
    },
    get options() {
        return props.page.entitlementOptions;
    },
    get disabled() {
        return props.page.server.status === 'terminated';
    },
});
const log = useAppLog(
    {
        get heading() {
            return apps.logHeading.value;
        },
        get logs() {
            return apps.logOptions.value;
        },
    },
    apps.logOpen,
);
const outputs = useAppOutputs();
</script>
<template>
    <section class="space-y-4">
        <article v-for="app in page.apps" :key="app.uuid">
            <h2>
                {{ app.app }} · {{ app.version }} ·
                {{ t(apps.statusLabels[app.status]) }}
            </h2>
            <p v-if="app.error" role="alert">{{ app.error }}</p>
            <button v-if="app.logs.length" @click="apps.openAppLog(app)">
                {{ t('Logs') }}
            </button>
            <button v-if="app.has_outputs" @click="apps.showOutputs(app)">
                {{ t('Show details') }}
            </button>
            <template
                v-if="
                    details.revealedAppOutputs.value?.installation === app.uuid
                "
            >
                <p
                    v-for="out in details.revealedAppOutputs.value.outputs"
                    :key="out.key"
                >
                    {{ outputs.text(out.label, out.key) }}
                    <a
                        v-if="out.content_base64 !== null"
                        :href="outputs.fileHref(out.content_base64)"
                        :download="out.filename ?? out.key"
                        >{{ t('Download') }}</a
                    ><code v-else>{{ out.value }}</code>
                </p></template
            >
            <p v-for="run in app.runs" :key="run.uuid">
                {{ apps.runLabel(run) }} ·
                {{ t(apps.runStatusLabels[run.status]) }}
                <button v-if="run.log" @click="apps.openRunLog(app, run)">
                    {{ t('Logs') }}
                </button>
            </p>
        </article>
        <section v-if="apps.logOpen.value">
            <h3>{{ apps.logHeading.value }}</h3>
            <select v-model="log.selected.value" :aria-label="t('Logs')">
                <option
                    v-for="item in apps.logOptions.value"
                    :key="item.value"
                    :value="item.value"
                >
                    {{ item.label }}
                </option>
            </select>
            <pre class="max-h-60 overflow-auto">{{ log.text.value }}</pre>
            <p v-if="log.failed.value" role="alert">
                {{ t('Something went wrong.') }}
            </p>
            <button @click="log.download">{{ t('Download') }}</button
            ><button @click="apps.logOpen.value = false">
                {{ t('Close') }}
            </button>
        </section>
        <button
            :disabled="
                !details.active.value ||
                details.agentDown.value ||
                apps.busy.value ||
                !page.appOptions.length
            "
            @click="apps.openDialog"
        >
            {{ t('Install app') }}
        </button>
        <form v-if="apps.open.value" @submit.prevent="apps.submit">
            <select
                v-model="apps.form.app"
                :aria-label="t('Apps')"
                @change="apps.resetInputs"
            >
                <option
                    v-for="item in page.appOptions"
                    :key="item.slug"
                    :value="item.slug"
                >
                    {{ item.name }}
                </option>
            </select>
            <label v-for="field in apps.selected.value?.inputs" :key="field.key"
                >{{ apps.text(field.label, field.key)
                }}<select
                    v-if="field.type === 'enum'"
                    v-model="apps.form.inputs[field.key]"
                >
                    <option v-for="option in field.options" :key="option">
                        {{ option }}
                    </option></select
                ><input
                    v-else-if="field.type === 'boolean'"
                    v-model="apps.form.inputs[field.key]"
                    type="checkbox" /><input
                    v-else
                    v-model="apps.form.inputs[field.key]"
                    :type="
                        field.type === 'password'
                            ? 'password'
                            : ['integer', 'port'].includes(field.type)
                              ? 'number'
                              : 'text'
                    "
                    :required="field.required"
                    autocomplete="off" /></label
            ><button type="button" @click="apps.open.value = false">
                {{ t('Cancel') }}</button
            ><button :disabled="!apps.selected.value || apps.form.processing">
                {{ t('Install') }}</button
            >{{ apps.form.errors.app }}
        </form>
        <p v-for="item in page.entitlements" :key="item.uuid">
            {{ item.app }} · {{ t(rights.sourceLabels[item.source]) }}
        </p>
        <button
            v-if="
                page.entitlementOptions.length &&
                page.server.status !== 'terminated'
            "
            @click="rights.openDialog"
        >
            {{ t('Grant') }}
        </button>
        <form v-if="rights.open.value" @submit.prevent="rights.grant">
            <select v-model="rights.form.app" :aria-label="t('Apps')">
                <option
                    v-for="item in page.entitlementOptions"
                    :key="item.value"
                    :value="item.value"
                >
                    {{ item.label }}
                </option></select
            ><button>{{ t('Save') }}</button>{{ rights.form.errors.app }}
        </form>
    </section>
</template>
