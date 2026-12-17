<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    useBillingSystems,
    type BillingSystemsProps,
} from '@proxmotion/theme-sdk';
import WebhookEditor from '../../../components/admin/WebhookEditor.vue';
const props = defineProps<BillingSystemsProps>();
const {
    newToken,
    dismissToken,
    systemDialogOpen,
    systemForm,
    openSystemForm,
    submitSystem,
    tokenDialogOpen,
    tokenForm,
    openTokenForm,
    submitToken,
    revoking,
    revokeProcessing,
    revoke,
    webhookDialogOpen,
    webhookSystem,
    openWebhookForm,
    showWebhook,
    statusOf,
} = useBillingSystems(props);
</script>
<template>
    <section>
        <h1>{{ $t('Billing systems') }}</h1>
        <button @click="openSystemForm(null)">
            {{ $t('Add billing system') }}
        </button>
        <form v-if="systemDialogOpen" @submit.prevent="submitSystem">
            <label
                >{{ $t('Name')
                }}<input required v-model="systemForm.name" /></label
            >{{ systemForm.errors.name
            }}<button :disabled="systemForm.processing">{{ $t('Save') }}</button
            ><button type="button" @click="systemDialogOpen = false">
                {{ $t('Cancel') }}
            </button>
        </form>
        <article v-for="system in billingSystems" :key="system.uuid">
            <h2>{{ system.name }}</h2>
            <button @click="openSystemForm(system)">
                {{ $t('Rename billing system') }}
            </button>
            <p v-if="newToken?.billing_system === system.uuid">
                <code>{{ newToken.secret }}</code
                ><button @click="dismissToken">{{ $t('Close') }}</button>
            </p>
            <p v-for="token in system.tokens" :key="token.uuid">
                {{ token.name }} · {{ token.prefix }} ·
                {{ $t(statusOf(token).label) }} · {{ token.scopes.join(', ') }}
                <button v-if="!token.revoked" @click="revoking = token">
                    {{ $t('Revoke') }}
                </button>
            </p>
            <button @click="openTokenForm(system)">
                {{ $t('Create token') }}
            </button>
            <Link
                v-for="hook in system.webhooks"
                :key="hook.uuid"
                :href="showWebhook(hook.uuid)"
                >{{ hook.url }}</Link
            >
            <button @click="openWebhookForm(system)">
                {{ $t('Add webhook') }}
            </button>
        </article>
        <form v-if="tokenDialogOpen" @submit.prevent="submitToken">
            <label
                >{{ $t('Name') }}<input required v-model="tokenForm.name"
            /></label>
            <label v-for="scope in scopes" :key="scope.value"
                ><input
                    type="checkbox"
                    v-model="tokenForm.scopes"
                    :value="scope.value"
                />{{ $t(scope.label) }}</label
            >
            <label
                >{{ $t('Allowed addresses')
                }}<textarea v-model="tokenForm.allowed_ips" /></label
            ><label
                >{{ $t('Expires on')
                }}<input type="date" v-model="tokenForm.expires_at"
            /></label>
            <p v-for="error in tokenForm.errors" :key="error" role="alert">
                {{ error }}
            </p>
            <button :disabled="tokenForm.processing">
                {{ $t('Create token') }}</button
            ><button type="button" @click="tokenDialogOpen = false">
                {{ $t('Cancel') }}
            </button>
        </form>
        <section v-if="revoking">
            {{ $t('Revoke :name?', { name: revoking.name })
            }}<button :disabled="revokeProcessing" @click="revoke">
                {{ $t('Revoke') }}</button
            ><button @click="revoking = null">{{ $t('Cancel') }}</button>
        </section>
        <WebhookEditor
            v-if="webhookSystem"
            :key="webhookSystem.uuid"
            v-model:open="webhookDialogOpen"
            :system="webhookSystem.uuid"
            :events="webhookEvents"
            :endpoint="null"
        />
    </section>
</template>
