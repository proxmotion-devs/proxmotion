<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import {
    useModuleLinks,
    screenLinks,
    useLocale,
    useMaintenanceControl,
    usePanelSettings,
    type PanelSettingsProps,
} from '@proxmotion/theme-sdk';
import BrandingImage from '../../../components/admin/BrandingImage.vue';
const { t } = useLocale();
const props = defineProps<PanelSettingsProps>();
const {
    current,
    form,
    branding,
    submit,
    sendingTest,
    sendTestEmail,
    keyboardOptions,
    countedOptions,
    trafficActionOptions,
    suspendModeOptions,
    usageActionOptions,
    passwordCharacterOptions,
    passwordExampleText,
    panelBackupScheduleOptions,
    panelBackupTargetLabels,
    chatLabels,
    togglePanelBackupTarget,
} = usePanelSettings(props);
const ownersOnly = [
    'internet_time',
    'time_sources',
    'session_lifetime_minutes',
];
const locked = (key: string) =>
    !props.environment.can_connect && ownersOnly.includes(key);
type Field = keyof ReturnType<typeof form.data>;
const fields = computed(() =>
    props.fields.filter((key): key is Field => Object.hasOwn(form.data(), key)),
);
const options = computed<
    Partial<Record<Field, { value: string; label: string }[]>>
>(() => ({
    console_keyboard: keyboardOptions.map((option) => ({
        value: option.value,
        label: t(option.label),
    })),
    traffic_counted: countedOptions.value,
    traffic_action: trafficActionOptions.value,
    suspend_mode: suspendModeOptions.value,
    usage_action: usageActionOptions.value,
    password_characters: passwordCharacterOptions.value,
    panel_backup_schedule: panelBackupScheduleOptions.value,
}));
const images = ['logo', 'logo_dark', 'favicon'] as const;
const {
    state,
    active,
    canManage,
    zone,
    explanation,
    form: maintenance,
    start,
} = useMaintenanceControl();
function confirmStart() {
    if (
        window.confirm(
            t('Start customer maintenance?') + '\n\n' + explanation.value,
        )
    )
        start();
}
const moduleLinks = useModuleLinks();
</script>
<template>
    <section>
        <nav
            v-if="moduleLinks.length"
            :aria-label="$t('Modules')"
            class="flex flex-wrap gap-2"
        >
            <Link
                v-for="link in moduleLinks"
                :key="link.href"
                :href="link.href"
                class="rounded-md border px-3 py-2 text-sm font-medium wrap-anywhere hover:bg-muted"
                >{{ link.title }}</Link
            >
        </nav>
        <h1>{{ $t(current.title) }}</h1>
        <section
            v-if="category === 'general' && (canManage || active)"
            class="compass-tools"
        >
            <h2>{{ $t('Customer maintenance') }}</h2>
            <p>
                {{
                    $t('Pause customer operations across all billing systems.')
                }}
            </p>
            <p
                v-if="active"
                class="[overflow-wrap:anywhere] whitespace-pre-wrap"
            >
                {{ state?.message ?? $t('Customer maintenance is active') }}
            </p>
            <form v-else class="grid gap-3" @submit.prevent="confirmStart">
                <label
                    >{{ $t('Message for customers (optional)') }}
                    <textarea
                        v-model="maintenance.message"
                        maxlength="500"
                        rows="3"
                        class="block w-full border p-2"
                    />
                </label>
                <p v-if="maintenance.errors.message" role="alert">
                    {{ maintenance.errors.message }}
                </p>
                <label
                    >{{ $t('End time (optional)') }}
                    <input
                        v-model="maintenance.until"
                        type="datetime-local"
                        class="block max-w-full border p-2"
                    />
                </label>
                <p>
                    {{
                        $t(
                            'Panel time zone is :zone. Leave blank to end manually.',
                            { zone },
                        )
                    }}
                </p>
                <p v-if="maintenance.errors.until" role="alert">
                    {{ maintenance.errors.until }}
                </p>
                <button type="submit" :disabled="maintenance.processing">
                    {{ $t('Start maintenance') }}
                </button>
            </form>
        </section>
        <dl v-if="category === 'security'">
            <template v-for="(value, key) in environment" :key="key"
                ><dt>{{ key }}</dt>
                <dd>{{ value }}</dd></template
            >
        </dl>
        <section v-if="category === 'branding'">
            <BrandingImage
                v-for="image in images"
                :key="image"
                :image="image"
                :label="
                    $t(
                        image === 'logo'
                            ? 'Logo'
                            : image === 'logo_dark'
                              ? 'Logo in dark mode'
                              : 'Favicon',
                    )
                "
                hint=""
                :url="branding[`${image}_url`]"
            />
        </section>
        <section v-if="fields.includes('panel_backup_email')">
            <h2>{{ $t('Panel backups by email') }}</h2>
            <p>
                {{
                    $t(
                        'Send the encrypted database and files after each verified manual or scheduled backup. Leave the address empty to turn this off.',
                    )
                }}
            </p>
            <p>
                {{
                    $t(
                        'Base64 adds about a third. Larger archives get one notice without an attachment.',
                    )
                }}
            </p>
            <p role="alert" v-if="!environment.panel_backup_mailer">
                {{
                    $t(
                        'Backup email requires SMTP or sendmail. With the log mailer no mail leaves the panel.',
                    )
                }}
            </p>
            <p role="alert" v-if="!environment.panel_backup_key">
                {{
                    $t(
                        'Backup email requires a valid PROXMOTION_BACKUP_KEY. Only encrypted archives can be sent.',
                    )
                }}
            </p>
        </section>
        <form v-if="fields.length" @submit.prevent="submit">
            <label v-for="key in fields" :key="key"
                >{{
                    key === 'panel_backup_email'
                        ? $t('Backup recipient')
                        : key === 'panel_backup_email_max_mb'
                          ? $t('Maximum archive size (MiB)')
                          : key === 'component_checks'
                            ? $t(
                                  'Check for known vulnerabilities every 15 minutes and on demand. Send package names, ecosystems and versions to OSV.',
                              )
                            : key.replaceAll('_', ' ')
                }}
                <select v-if="options[key]" v-model="form[key]">
                    <option
                        v-for="item in options[key]"
                        :key="item.value"
                        :value="item.value"
                    >
                        {{ item.label }}
                    </option>
                </select>
                <input
                    v-else-if="key === 'panel_backup_email'"
                    type="email"
                    v-model="form.panel_backup_email"
                    maxlength="254"
                    autocomplete="off"
                />
                <input
                    v-else-if="key === 'panel_backup_email_max_mb'"
                    type="number"
                    v-model.number="form.panel_backup_email_max_mb"
                    min="1"
                    max="50"
                    required
                />
                <span v-else-if="key === 'panel_backup_targets'">
                    <label
                        v-for="(label, target) in panelBackupTargetLabels"
                        :key="target"
                        ><input
                            type="checkbox"
                            :checked="
                                form.panel_backup_targets.includes(target)
                            "
                            :disabled="
                                !environment.panel_backup_targets.includes(
                                    target,
                                )
                            "
                            @change="
                                togglePanelBackupTarget(
                                    target,
                                    ($event.target as HTMLInputElement).checked,
                                )
                            "
                        />{{ $t(label) }}</label
                    >
                </span>
                <input
                    v-else-if="typeof form[key] === 'boolean'"
                    type="checkbox"
                    :disabled="locked(key)"
                    v-model="form[key]"
                />
                <textarea
                    v-else-if="
                        key === 'panel_networks' ||
                        key === 'time_sources' ||
                        key === 'protected_networks' ||
                        key === 'notification_recipients'
                    "
                    v-model="form[key]"
                    :disabled="locked(key)"
                />
                <input
                    v-else
                    :disabled="locked(key)"
                    v-model="form[key]"
                    :type="
                        typeof settings[key] === 'number' ? 'number' : 'text'
                    "
                />
                <span role="alert" v-if="form.errors[key]">{{
                    form.errors[key]
                }}</span></label
            >
            <output v-if="fields.includes('password_length')">{{
                passwordExampleText
            }}</output>
            <button :disabled="form.processing">{{ $t('Save') }}</button>
        </form>
        <p v-if="environment.can_connect && category === 'notifications'">
            <Link :href="screenLinks.connection('mail')">{{
                $t('Mail server')
            }}</Link>
            <Link
                v-for="(label, chat) in chatLabels"
                :key="chat"
                :href="screenLinks.connection(chat)"
                >{{ label }}
            </Link>
        </p>
        <p v-if="environment.can_connect && category === 'backups'">
            <Link
                v-for="(label, target) in panelBackupTargetLabels"
                :key="target"
                :href="screenLinks.connection(target)"
                >{{ $t(label) }}
            </Link>
        </p>
        <button
            v-if="category === 'notifications'"
            :disabled="sendingTest"
            @click="sendTestEmail"
        >
            {{ $t('Send a test email') }}
        </button>
    </section>
</template>
