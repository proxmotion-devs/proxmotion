<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useAppearance,
    useLocale,
    useThemeChoice,
    useThemeSettings,
    type AppearanceProps,
} from '@proxmotion/theme-sdk';
import ThemePreview from '../../components/ThemePreview.vue';
defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Appearance settings',
                href: screenLinks.appearanceSettings(),
            },
        ],
    },
});
const { locale, availableLocales, updateLocale, pending, error } = useLocale();
const { appearance, updateAppearance } = useAppearance();
const modes = { light: 'Light', dark: 'Dark', system: 'System' } as const;
const props = defineProps<AppearanceProps>();
const theme = useThemeChoice(props);
const settings = useThemeSettings(props);
const input = (event: Event) => event.target as HTMLInputElement;
const number = (event: Event) => {
    const value = input(event).valueAsNumber;
    return Number.isNaN(value) ? null : value;
};
</script>
<template>
    <section class="compass-panel space-y-4" data-compass="settings/Appearance">
        <Head title="Appearance settings" />
        <h1>{{ $t('Appearance settings') }}</h1>
        <button
            v-for="(label, mode) in modes"
            :key="mode"
            :aria-pressed="mode === appearance"
            @click="updateAppearance(mode)"
        >
            {{ $t(label) }}
        </button>
        <h2>{{ $t('Language') }}</h2>
        <button
            v-for="lang in availableLocales"
            :key="lang"
            :lang="lang"
            :disabled="pending"
            :aria-pressed="lang === locale"
            @click="updateLocale(lang)"
        >
            {{ lang === 'tr' ? 'Türkçe' : 'English' }}
        </button>
        <p role="alert" v-if="error">{{ error }}</p>
        <h2>{{ $t('Theme') }}</h2>
        <button
            :aria-pressed="theme.selected.value === null"
            :disabled="theme.pending.value || theme.locked.value"
            @click="theme.choose(null)"
        >
            {{ $t('Same as the panel') }}
        </button>
        <button
            v-for="item in theme.choices.value"
            :key="item.key"
            :aria-pressed="theme.selected.value === item.key"
            :disabled="theme.pending.value || theme.locked.value"
            @click="theme.choose(item.key)"
        >
            <span class="block w-28 overflow-hidden rounded">
                <ThemePreview :theme="item" />
            </span>
            {{ item.name }}
        </button>
        <form
            v-if="settings.groups.value.length"
            class="grid justify-items-start gap-3"
            @submit.prevent="settings.save()"
        >
            <h2>{{ $t('Theme settings') }}</h2>
            <template
                v-for="group in settings.groups.value"
                :key="group.label ?? ''"
            >
                <h3 v-if="group.label">{{ group.label }}</h3>
                <label
                    v-for="field in group.fields"
                    :key="field.key"
                    class="grid gap-1"
                >
                    {{ field.label }}
                    <select
                        v-if="field.options.length"
                        :value="settings.value(field.key)"
                        @change="settings.set(field.key, input($event).value)"
                    >
                        <option
                            v-for="option in field.options"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </select>
                    <input
                        v-else-if="field.type === 'boolean'"
                        type="checkbox"
                        :checked="settings.value(field.key) === true"
                        @change="settings.set(field.key, input($event).checked)"
                    />
                    <input
                        v-else-if="
                            field.type === 'number' || field.type === 'range'
                        "
                        :type="field.type"
                        :min="field.min ?? undefined"
                        :max="field.max ?? undefined"
                        :step="field.step ?? 'any'"
                        :value="settings.value(field.key)"
                        @input="settings.set(field.key, number($event))"
                    />
                    <input
                        v-else
                        :type="field.type"
                        :maxlength="field.maxLength"
                        :value="settings.value(field.key) ?? undefined"
                        @input="settings.set(field.key, input($event).value)"
                    />
                    <small v-if="field.unit"
                        >{{ settings.value(field.key) }} {{ field.unit }}</small
                    >
                    <small v-if="field.description">{{
                        field.description
                    }}</small>
                    <span v-if="settings.error(field.key)" role="alert">{{
                        settings.error(field.key)
                    }}</span>
                </label>
            </template>
            <p v-if="settings.formError.value" role="alert">
                {{ settings.formError.value }}
            </p>
            <button
                type="submit"
                :disabled="settings.pending.value || !settings.dirty.value"
            >
                {{ $t('Save') }}
            </button>
            <button
                v-if="settings.adjusted.value"
                type="button"
                :disabled="settings.pending.value"
                @click="settings.useDefaults()"
            >
                {{ $t("Use the theme's defaults") }}
            </button>
        </form>
        <Link v-if="manageThemes" :href="screenLinks.themes()">
            {{ $t('Manage panel themes') }}
        </Link>
    </section>
</template>
