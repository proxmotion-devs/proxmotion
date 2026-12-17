<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ref, toRef } from 'vue';
import {
    type FirewallRulesetsProps,
    useFirewallRulesets,
    networkRemoval,
    useLocale,
    networkLinks,
    useFirewallRuleEditor,
    type FirewallRuleValues,
} from '@proxmotion/theme-sdk';
defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Firewall rule sets',
                href: networkLinks.firewallRulesets(),
            },
        ],
    },
});
defineProps<FirewallRulesetsProps>();

const removing = ref(false);
function confirmRemoval(name: string, submit: (finish: () => void) => void) {
    if (removing.value || !window.confirm(translate('Delete :name?', { name })))
        return;
    removing.value = true;
    submit(() => {
        removing.value = false;
    });
}
const { t: translate } = useLocale();
const remove = networkRemoval;
const {
    dialogOpen,
    form,
    policies,
    opensRemoteAccess,
    openForm,
    submit,
    summary,
} = useFirewallRulesets();
const {
    actions,
    protocols,
    withPort,
    update,
    text,
    add,
    move,
    remove: dropRule,
    rowErrors,
} = useFirewallRuleEditor(toRef(form, 'rules'), {
    get errors() {
        return form.errors;
    },
});
function change(index: number, key: 'action' | 'protocol', event: Event) {
    const value = (event.target as HTMLSelectElement).value;
    if (key === 'action')
        update(index, { action: value as FirewallRuleValues['action'] });
    else update(index, { protocol: value as FirewallRuleValues['protocol'] });
}
</script>
<template>
    <Head :title="$t('Firewall rule sets')" />
    <section
        class="compass-panel grid gap-4"
        data-compass="firewall-rulesets/Index"
    >
        <h1>{{ $t('Firewall rule sets') }}</h1>
        <button @click="openForm(null)">{{ $t('Add rule set') }}</button>
        <article v-for="set in rulesets" :key="set.uuid">
            <h2>{{ set.name }}</h2>
            <p>
                {{
                    $t(
                        set.default_policy === 'drop'
                            ? 'Blocks by default'
                            : 'Allows by default',
                    )
                }}
                · {{ summary(set.rules) }} · {{ $t('Packages') }}
                {{ set.packages_count }}
            </p>
            <p v-if="!set.opens_remote_access">
                {{ $t('Lets neither SSH nor RDP in') }}
            </p>
            <button @click="openForm(set)">{{ $t('Edit') }}</button>
            <button
                :disabled="removing"
                @click="
                    confirmRemoval(set.name, (done) =>
                        remove.ruleset(set.uuid, done),
                    )
                "
            >
                {{ $t('Delete') }}
            </button>
        </article>
        <form v-if="dialogOpen" class="grid gap-3" @submit.prevent="submit">
            <label
                >{{ $t('Name')
                }}<input v-model="form.name" type="text" required /></label
            ><label
                >{{ $t('Description')
                }}<input v-model="form.description" type="text" /></label
            ><label
                >{{ $t('Traffic no rule matches')
                }}<select v-model="form.default_policy">
                    <option
                        v-for="o in policies"
                        :key="o.value"
                        :value="o.value"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            ><label
                ><input v-model="form.is_active" type="checkbox" />{{
                    $t('Active (offered to customers)')
                }}</label
            >
            <p role="alert" v-if="!opensRemoteAccess">
                {{
                    $t(
                        'These rules let neither SSH (22) nor RDP (3389) in: customers can then reach their servers only through the console.',
                    )
                }}
            </p>
            <fieldset
                v-for="(rule, i) in form.rules"
                :key="i"
                class="grid gap-2 border p-2"
            >
                <legend>{{ i + 1 }}</legend>
                <label
                    >{{ $t('Action')
                    }}<select
                        :value="rule.action"
                        @change="change(i, 'action', $event)"
                    >
                        <option
                            v-for="a in actions"
                            :key="a.value"
                            :value="a.value"
                        >
                            {{ a.label }}
                        </option>
                    </select></label
                >
                <label
                    >{{ $t('Protocol')
                    }}<select
                        :value="rule.protocol"
                        @change="change(i, 'protocol', $event)"
                    >
                        <option
                            v-for="p in protocols"
                            :key="p.value"
                            :value="p.value"
                        >
                            {{ p.label }}
                        </option>
                    </select></label
                >
                <label v-if="withPort(rule)"
                    >{{ $t('Port')
                    }}<input
                        :value="rule.port ?? ''"
                        @input="
                            update(i, {
                                port: text(
                                    ($event.target as HTMLInputElement).value,
                                ),
                            })
                        " /></label
                ><label
                    >{{ $t('Source')
                    }}<input
                        :value="rule.source ?? ''"
                        @input="
                            update(i, {
                                source: text(
                                    ($event.target as HTMLInputElement).value,
                                ),
                            })
                        " /></label
                ><label
                    >{{ $t('Comment')
                    }}<input
                        :value="rule.comment ?? ''"
                        @input="
                            update(i, {
                                comment: text(
                                    ($event.target as HTMLInputElement).value,
                                ),
                            })
                        "
                /></label>
                <p v-for="message in rowErrors(i)" :key="message" role="alert">
                    {{ message }}
                </p>
                <button type="button" :disabled="!i" @click="move(i, -1)">
                    {{ $t('Move up') }}
                </button>
                <button
                    type="button"
                    :disabled="i === form.rules.length - 1"
                    @click="move(i, 1)"
                >
                    {{ $t('Move down') }}
                </button>
                <button type="button" @click="dropRule(i)">
                    {{ $t('Delete') }}
                </button>
            </fieldset>
            <button
                type="button"
                @click="add"
                :disabled="form.rules.length >= 50"
            >
                {{ $t('Add rule') }}
            </button>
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
