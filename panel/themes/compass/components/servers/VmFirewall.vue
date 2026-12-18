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
import { useServerFirewall } from '@proxmotion/theme-sdk';
const { form, policies, save, rulesetForm, modes, applyRuleset } =
    useServerFirewall({
        server,
        get firewall() {
            return props.page.firewall;
        },
        get disabled() {
            return props.details.vmBlocked.value;
        },
    });
</script>
<template>
    <section class="space-y-3">
        <h2>{{ t('Firewall') }}</h2>
        <form @submit.prevent="save">
            <select v-model="form.default_policy" :aria-label="t('Firewall')">
                <option
                    v-for="item in policies"
                    :key="item.value"
                    :value="item.value"
                >
                    {{ item.label }}
                </option>
            </select>
            <p v-for="(rule, i) in form.rules" :key="i">
                {{ rule.action }} · {{ rule.protocol }}
            </p>
            <button
                :disabled="
                    !form.isDirty || details.vmBlocked.value || form.processing
                "
            >
                {{ t('Save') }}
            </button>
        </form>
        <form
            v-if="page.firewall.rulesets.length"
            @submit.prevent="applyRuleset"
        >
            <select v-model="rulesetForm.ruleset" :aria-label="t('Rule set')">
                <option
                    v-for="item in page.firewall.rulesets"
                    :key="item.value"
                    :value="item.value"
                >
                    {{ item.label }}
                </option>
            </select>
            <select v-model="rulesetForm.mode" :aria-label="t('Mode')">
                <option
                    v-for="item in modes"
                    :key="item.value"
                    :value="item.value"
                >
                    {{ item.label }}
                </option>
            </select>
            <button
                :disabled="details.vmBlocked.value || rulesetForm.processing"
            >
                {{ t('Apply') }}
            </button>
        </form>
        <p role="alert">
            {{
                Object.values({ ...form.errors, ...rulesetForm.errors }).join(
                    ' ',
                )
            }}
        </p>
    </section>
</template>
