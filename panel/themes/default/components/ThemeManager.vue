<script setup lang="ts">
import ThemePreview from '@/components/ThemePreview.vue';
import { Check, RefreshCw, Trash2, Upload } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { useThemes, type ThemesProps as Props } from '@proxmotion/theme-sdk';

/**
 * The theme of the sign-in page and of everyone who chose none, and the
 * installed packages: only for administrators who may manage themes.
 */
const props = defineProps<Props>();
const { form, inspect, input, publisherKey, submit } = useThemes(props);
</script>

<template>
    <div class="flex flex-col gap-4" data-test="theme-manager">
        <div class="flex flex-wrap gap-2">
            <input
                ref="input"
                class="hidden"
                type="file"
                accept=".proxtheme,.zip"
                @change="inspect"
            />
            <Button
                variant="outline"
                :disabled="form.processing"
                @click="input?.click()"
                ><Upload />{{ $t('Install theme') }}</Button
            >
            <Button
                v-if="feed"
                variant="outline"
                :disabled="form.processing"
                @click="submit('updates')"
                ><RefreshCw />{{ $t('Check for updates') }}</Button
            >
            <Button
                v-if="selected !== 'default'"
                variant="outline"
                :disabled="form.processing"
                @click="submit('activate', 'default')"
                >{{ $t('Restore default') }}</Button
            >
        </div>
        <details class="text-sm">
            <summary>
                {{ $t('Install a package with a separate public key') }}
            </summary>
            <label class="mt-2 grid gap-1">
                {{ $t('Publisher public key') }}
                <input
                    v-model="publisherKey"
                    type="text"
                    autocomplete="off"
                    class="max-w-md rounded border bg-background p-2 font-mono"
                />
            </label>
        </details>
        <p
            v-for="message in form.errors"
            :key="message"
            role="alert"
            class="text-sm text-destructive"
        >
            {{ message }}
        </p>
        <div
            v-if="forced || active !== selected"
            role="status"
            class="rounded-lg border p-3 text-sm"
        >
            {{
                $t(
                    forced
                        ? 'The operator has forced the default theme.'
                        : 'The selected theme is unavailable. Using default.',
                )
            }}
            {{ selected }}
        </div>
        <div
            v-if="devServer"
            role="status"
            class="rounded-lg border p-3 text-sm"
        >
            {{
                $t(
                    'A Vite development server is running. It shows the theme it was started with (PANEL_THEME) until it stops; the selection here applies to built assets.',
                )
            }}
        </div>
        <div v-if="updates" class="rounded-lg border p-3 text-sm">
            <p>
                {{
                    $t(
                        updates.length
                            ? 'Upload the new package to update.'
                            : 'No theme updates available.',
                    )
                }}
            </p>
            <p v-for="update in updates" :key="update.name + update.version">
                {{ update.name }} · {{ update.version }} {{ update.notes }}
            </p>
        </div>
        <ul class="divide-y rounded-lg border">
            <li
                v-for="theme in themes"
                :key="theme.key"
                class="flex flex-wrap items-center gap-3 p-3"
            >
                <div v-if="theme.preview" class="w-24 overflow-hidden rounded">
                    <ThemePreview :theme="theme" />
                </div>
                <div class="min-w-0 flex-1 text-sm">
                    <p class="font-medium">{{ theme.name }}</p>
                    <p class="text-xs break-all text-muted-foreground">
                        {{ theme.key
                        }}<template v-if="!theme.package && theme.version">
                            · v{{ theme.version }}</template
                        ><template v-if="theme.parent">
                            · {{ $t('Parent') }} {{ theme.parent }}</template
                        ><template v-if="theme.publisher">
                            · {{ theme.publisher }}</template
                        >
                    </p>
                    <p v-if="!theme.available" class="text-xs text-destructive">
                        {{
                            $t(
                                'Missing files, incompatible version or untrusted publisher.',
                            )
                        }}
                    </p>
                </div>
                <span
                    v-if="active === theme.key"
                    class="inline-flex items-center gap-1 rounded-full bg-primary/10 px-2 py-1 text-xs font-medium text-primary"
                    ><Check class="size-3" />{{ $t('Active') }}</span
                >
                <Button
                    v-else
                    size="sm"
                    variant="outline"
                    :disabled="form.processing || forced || !theme.available"
                    @click="submit('activate', theme.key)"
                    >{{ $t('Activate') }}</Button
                >
                <Button
                    v-if="
                        theme.package &&
                        theme.key !== active &&
                        theme.key !== selected
                    "
                    size="sm"
                    variant="ghost"
                    :disabled="form.processing"
                    @click="submit('remove', theme.key)"
                    ><Trash2 />{{ $t('Uninstall') }}</Button
                >
            </li>
        </ul>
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
                <Button
                    variant="outline"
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
                </Button>
            </div>
        </section>
    </div>
</template>
