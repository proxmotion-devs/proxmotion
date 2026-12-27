<script setup lang="ts">
import ThemePreview from './ThemePreview.vue';
import { useThemes, type ThemesProps } from '@proxmotion/theme-sdk';
const props = defineProps<ThemesProps>();
const { form, inspect, input, publisherKey, submit } = useThemes(props);
</script>
<template>
    <section>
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
            <h3>{{ theme.name }} {{ theme.version }}</h3>
            <div v-if="theme.preview" class="w-24 overflow-hidden rounded">
                <ThemePreview :theme="theme" />
            </div>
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
        <details>
            <summary>
                {{ $t('Install a package with a separate public key') }}
            </summary>
            <label>
                {{ $t('Publisher public key') }}
                <input v-model="publisherKey" type="text" autocomplete="off" />
            </label>
        </details>
        <label
            >{{ $t('Install theme')
            }}<input
                ref="input"
                type="file"
                accept=".proxtheme,.zip"
                :disabled="form.processing"
                @change="inspect"
        /></label>
        <p role="alert" v-for="(error, key) in form.errors" :key="key">
            {{ error }}
        </p>
        <section v-if="publishers?.length" class="space-y-3">
            <h2 class="text-lg font-semibold">{{ $t('Theme publishers') }}</h2>
            <div
                v-for="publisher in publishers"
                :key="publisher.id"
                class="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-3"
            >
                <div class="min-w-0">
                    <p>{{ publisher.id }}</p>
                    <code class="text-xs break-all"
                        >SHA-256 {{ publisher.fingerprint }}</code
                    >
                </div>
                <button
                    :disabled="form.processing"
                    @click="
                        submit(
                            publisher.enabled
                                ? 'revoke-publisher'
                                : 'restore-publisher',
                            publisher.id,
                        )
                    "
                >
                    {{
                        $t(
                            publisher.enabled
                                ? 'Revoke publisher trust'
                                : 'Restore publisher trust',
                        )
                    }}
                </button>
            </div>
        </section>
    </section>
</template>
