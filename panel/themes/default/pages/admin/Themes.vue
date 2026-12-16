<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Check, Palette, Upload, RefreshCw, Trash2 } from '@lucide/vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { index } from '@/routes/admin/themes';
import { useThemes } from '@/screens/admin/Themes';
import type { Props } from '@/screens/admin/Themes';
defineOptions({
    layout: { breadcrumbs: [{ title: 'Themes', href: index() }] },
});
const props = defineProps<Props>();
const { form, inspect, input, inspecting, submit } = useThemes(props);
</script>
<template>
    <Head title="Themes" />
    <div class="flex flex-col gap-6 p-4 md:p-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                title="Themes"
                description="Choose the design everyone sees, including on the sign-in page."
            />
            <div class="flex flex-wrap gap-2">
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
                <input
                    ref="input"
                    class="hidden"
                    type="file"
                    accept=".proxtheme"
                    @change="inspect"
                />
                <Button :disabled="form.processing" @click="input?.click()"
                    ><Upload />{{ $t('Install theme') }}</Button
                >
            </div>
        </div>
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
            class="rounded-lg border p-4 text-sm"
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
            class="rounded-lg border p-4 text-sm"
        >
            {{
                $t(
                    'A Vite development server is running. It shows the theme it was started with (PANEL_THEME) until it stops; the selection here applies to built assets.',
                )
            }}
        </div>
        <div v-if="updates" class="rounded-lg border p-4 text-sm">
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
        <div
            v-if="inspection && inspecting"
            class="flex flex-wrap items-center gap-4 rounded-xl border p-5"
        >
            <img
                v-if="inspection.preview"
                :src="inspection.preview"
                alt=""
                class="w-48 rounded-lg"
            />
            <div class="flex-1">
                <h2 class="font-semibold">
                    {{ inspection.name }} · {{ inspection.key }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{ $t('Verified publisher') }} ·
                    {{ inspection.publisher }} ·
                    {{ Math.ceil(inspection.size / 1024) }} KiB
                </p>
                <p class="mt-2 text-sm">
                    {{
                        $t(
                            'Activated themes can access administrator data. Only install code you trust.',
                        )
                    }}
                </p>
            </div>
            <Button
                variant="outline"
                :disabled="form.processing"
                @click="
                    inspecting = false;
                    form.reset();
                    if (input) input.value = '';
                "
                >{{ $t('Cancel') }}</Button
            >
            <Button :disabled="form.processing" @click="submit('install')">{{
                $t('Confirm installation')
            }}</Button>
        </div>
        <div class="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
            <article
                v-for="theme in themes"
                :key="theme.key"
                class="flex flex-col overflow-hidden rounded-xl border bg-card shadow-sm"
                :class="{
                    'border-primary ring-1 ring-primary': active === theme.key,
                }"
            >
                <img
                    v-if="theme.preview"
                    :src="theme.preview"
                    :alt="theme.name"
                    class="aspect-video w-full object-cover"
                />
                <div
                    v-else-if="['default', 'harbor'].includes(theme.key)"
                    aria-hidden="true"
                    class="flex aspect-video items-end justify-center overflow-hidden bg-muted px-7 pt-7"
                    :class="{
                        'bg-teal-100 dark:bg-teal-950': theme.key === 'harbor',
                    }"
                >
                    <div
                        class="flex h-full w-full overflow-hidden rounded-t-lg border bg-background shadow-md"
                    >
                        <div
                            class="w-1/4 space-y-3 border-r p-3"
                            :class="
                                theme.key === 'harbor'
                                    ? 'bg-teal-900 text-white'
                                    : 'bg-sidebar'
                            "
                        >
                            <Palette class="size-4" />
                            <div
                                v-for="i in 5"
                                :key="i"
                                class="h-1.5 rounded bg-current opacity-25"
                            />
                        </div>
                        <div class="flex-1 space-y-3 p-4">
                            <div class="h-2 w-1/3 rounded bg-foreground/70" />
                            <div
                                v-if="theme.key === 'harbor'"
                                class="h-1/4 rounded bg-teal-700"
                            />
                            <div class="grid grid-cols-3 gap-2">
                                <div
                                    v-for="i in 3"
                                    :key="i"
                                    class="h-8 rounded border bg-muted"
                                />
                            </div>
                            <div class="h-16 rounded border p-2">
                                <div
                                    v-for="i in 3"
                                    :key="i"
                                    class="mb-2 h-1 rounded bg-muted"
                                />
                            </div>
                        </div>
                    </div>
                </div>
                <div
                    v-else
                    class="grid aspect-video place-items-center bg-muted text-muted-foreground"
                >
                    <Palette class="size-10" />
                </div>
                <div class="flex flex-1 flex-col gap-3 p-5">
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="font-semibold">{{ theme.name }}</h2>
                        <span
                            v-if="active === theme.key"
                            class="inline-flex items-center gap-1 rounded-full bg-primary/10 px-2 py-1 text-xs font-medium text-primary"
                            ><Check class="size-3" />{{ $t('Active') }}</span
                        >
                    </div>
                    <p class="text-sm break-all text-muted-foreground">
                        {{ theme.key
                        }}<template v-if="!theme.package && theme.version">
                            · v{{ theme.version }}</template
                        > <template v-if="theme.parent">
                            · {{ $t('Parent') }} {{ theme.parent }}</template
                        >
                        {{ theme.publisher }}
                    </p>
                    <p v-if="!theme.available" class="text-sm text-destructive">
                        {{
                            $t(
                                'Missing files, incompatible version or untrusted publisher.',
                            )
                        }}
                    </p>
                    <div class="mt-auto flex flex-wrap gap-2">
                        <Button
                            v-if="active !== theme.key"
                            :disabled="
                                form.processing || forced || !theme.available
                            "
                            @click="submit('activate', theme.key)"
                            >{{ $t('Activate') }}</Button
                        >
                        <Button
                            v-if="
                                theme.package &&
                                theme.key !== active &&
                                theme.key !== selected
                            "
                            variant="outline"
                            :disabled="form.processing"
                            @click="submit('remove', theme.key)"
                            ><Trash2 />{{ $t('Uninstall') }}</Button
                        >
                    </div>
                </div>
            </article>
        </div>
    </div>
</template>
