<script setup lang="ts">
import { useOsIconPicker, type OsIconPickerProps } from '@proxmotion/theme-sdk';
import OsIcon from './OsIcon.vue';

const props = defineProps<OsIconPickerProps>();
const { preview, uploaded, choose, chooseFile, sourceOptions } =
    useOsIconPicker(props);
</script>

<template>
    <fieldset class="grid gap-3">
        <legend>{{ $t('Icon') }}</legend>
        <div class="flex flex-wrap items-center gap-3">
            <OsIcon :icon="preview" />
            <label v-for="o in sourceOptions" :key="String(o.value)"
                ><input
                    type="radio"
                    :checked="form.icon_source === o.value"
                    @change="choose(o.value)"
                />{{ $t(o.label) }}</label
            >
        </div>
        <label v-if="form.icon_source === 'preset'"
            >{{ $t('Built-in')
            }}<select v-model="form.icon_value">
                <option v-for="p in presets" :key="p.value" :value="p.value">
                    {{ p.label }}
                </option>
            </select></label
        >
        <template v-else-if="form.icon_source === 'upload'">
            <label
                >{{ $t('Picture')
                }}<input
                    type="file"
                    accept=".svg,.png,.webp,image/svg+xml,image/png,image/webp"
                    @change="chooseFile"
            /></label>
            <p>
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
            <label
                >{{ $t('Web address')
                }}<input
                    v-model="form.icon_value"
                    type="url"
                    placeholder="https://cdn.example.com/debian.svg"
            /></label>
            <p>
                {{
                    $t(
                        'HTTPS only. Every browser that shows the icon loads it from there, customers included, so that site sees their addresses. Uploading avoids this.',
                    )
                }}
            </p>
        </template>
    </fieldset>
</template>
