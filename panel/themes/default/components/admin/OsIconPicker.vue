<script setup lang="ts">
import { useId } from 'vue';
import OsIcon from '@/components/admin/OsIcon.vue';
import { Input } from '@/components/ui/input';
import { useOsIconPicker, type OsIconPickerProps } from '@proxmotion/theme-sdk';

/** Chooses the icon of a system or OS template (docs/adr/0114). */
const props = defineProps<OsIconPickerProps>();
const { preview, uploaded, choose, chooseFile, error, sourceOptions } =
    useOsIconPicker(props);
const id = useId();
</script>

<template>
    <fieldset class="flex flex-col gap-3" data-test="os-icon-picker">
        <legend class="mb-2 text-sm font-medium">{{ $t('Icon') }}</legend>
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <OsIcon :icon="preview" class="size-9" />
            <label
                v-for="option in sourceOptions"
                :key="String(option.value)"
                class="flex items-center gap-1.5 text-sm"
            >
                <input
                    type="radio"
                    :name="id"
                    class="accent-primary"
                    :checked="form.icon_source === option.value"
                    :data-test="`icon-source-${option.value ?? 'default'}`"
                    @change="choose(option.value)"
                />
                {{ $t(option.label) }}
            </label>
        </div>

        <div
            v-if="form.icon_source === 'preset'"
            class="flex flex-wrap gap-1.5"
            role="group"
            :aria-label="$t('Built-in')"
        >
            <button
                v-for="preset in presets"
                :key="preset.value"
                type="button"
                class="rounded-md border p-1.5 outline-none hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-pressed:border-primary aria-pressed:bg-accent"
                :aria-pressed="form.icon_value === preset.value"
                :aria-label="preset.label"
                :title="preset.label"
                :data-test="`icon-preset-${preset.value}`"
                @click="form.icon_value = preset.value"
            >
                <img :src="preset.url" alt="" class="size-7" />
            </button>
        </div>
        <template v-else-if="form.icon_source === 'upload'">
            <Input
                type="file"
                accept=".svg,.png,.webp,image/svg+xml,image/png,image/webp"
                :aria-label="$t('Picture')"
                :aria-describedby="`${id}-hint`"
                data-test="icon-file"
                @change="chooseFile"
            />
            <p :id="`${id}-hint`" class="text-xs text-muted-foreground">
                {{
                    $t(
                        'SVG, PNG or WebP, at most 512 KB. Scripts and links in an SVG are removed.',
                    )
                }}
                <template v-if="uploaded">
                    {{ $t('Without a new file the uploaded icon stays.') }}
                </template>
            </p>
        </template>
        <template v-else-if="form.icon_source === 'url'">
            <Input
                type="url"
                :model-value="form.icon_value ?? ''"
                :aria-label="$t('Web address')"
                :aria-describedby="`${id}-hint`"
                placeholder="https://cdn.example.com/debian.svg"
                data-test="icon-url"
                @update:model-value="form.icon_value = String($event)"
            />
            <p :id="`${id}-hint`" class="text-xs text-muted-foreground">
                {{
                    $t(
                        'HTTPS only. Every browser that shows the icon loads it from there, customers included, so that site sees their addresses. Uploading avoids this.',
                    )
                }}
            </p>
        </template>
        <p v-if="error" role="alert" class="text-sm text-destructive">
            {{ error }}
        </p>
    </fieldset>
</template>
