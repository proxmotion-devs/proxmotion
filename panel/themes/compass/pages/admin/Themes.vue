<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { useThemes, type ThemesProps } from '@proxmotion/theme-sdk';
const props = defineProps<ThemesProps>();
const { form, inspect, input, inspecting, submit, cancel } = useThemes(props);
</script>
<template>
    <Head :title="$t('Themes')" />
    <section>
        <h1>{{ $t('Themes') }}</h1>
        <div
            v-if="devServer"
            role="status"
            class="rounded-lg border p-4 text-sm"
        >
            {{
                $t(
                    'A Vite development server is running. It shows the theme it was started with (PANEL_THEME) until it stops; the selection here applies to built assets.',
                )
            }}
        </div>
        <button
            v-if="feed"
            :disabled="form.processing"
            @click="submit('updates')"
        >
            {{ $t('Check for updates') }}
        </button>
        <p v-for="update in updates" :key="update.name">
            {{ update.name }} {{ update.version }} {{ update.notes }}
        </p>
        <p v-if="forced">
            {{ $t('The operator has forced the default theme.') }}
        </p>
        <button
            v-if="selected !== 'default'"
            :disabled="form.processing"
            @click="submit('activate', 'default')"
        >
            {{ $t('Restore default') }}
        </button>
        <article v-for="theme in themes" :key="theme.key">
            <h2>{{ theme.name }} {{ theme.version }}</h2>
            <strong v-if="active === theme.key">{{ $t('Active') }}</strong
            ><button
                v-else
                :disabled="forced || !theme.available || form.processing"
                @click="submit('activate', theme.key)"
            >
                {{ $t('Activate') }}
            </button>
            <button
                v-if="
                    theme.package &&
                    theme.key !== active &&
                    theme.key !== selected
                "
                :disabled="form.processing"
                @click="submit('remove', theme.key)"
            >
                {{ $t('Uninstall') }}
            </button>
        </article>
        <label
            >{{ $t('Install theme')
            }}<input
                ref="input"
                type="file"
                accept=".proxtheme,.zip"
                :disabled="form.processing"
                @change="inspect"
        /></label>
        <section v-if="inspection && inspecting">
            <h2>{{ inspection.name }} · {{ inspection.publisher }}</h2>
            <code>{{ inspection.digest }}</code>
            <p>
                {{
                    $t(
                        'Activated themes can access administrator data. Only install code you trust.',
                    )
                }}
            </p>
            <button :disabled="form.processing" @click="submit('install')">
                {{ $t('Install theme') }}</button
            ><button :disabled="form.processing" @click="cancel">
                {{ $t('Cancel') }}
            </button>
        </section>
        <p role="alert" v-for="(error, key) in form.errors" :key="key">
            {{ error }}
        </p>
    </section>
</template>
