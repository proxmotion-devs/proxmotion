<script setup lang="ts">
import { useThemeSettings, type AppearanceProps } from '@proxmotion/theme-sdk';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';

/** What the theme in use lets its user adjust (docs/adr/0113). */
const props = defineProps<{ page: AppearanceProps }>();
const settings = useThemeSettings(props.page);
const id = (key: string) => `theme-setting-${key}`;
const checked = (event: Event) => (event.target as HTMLInputElement).checked;
const text = (event: Event) => (event.target as HTMLInputElement).value;
const number = (event: Event) => {
    const value = (event.target as HTMLInputElement).valueAsNumber;
    return Number.isNaN(value) ? null : value;
};
</script>

<template>
    <form
        v-if="settings.groups.value.length"
        class="space-y-6"
        data-test="theme-settings"
        @submit.prevent="settings.save()"
    >
        <Heading
            variant="small"
            title="Theme settings"
            description="Adjust the theme you use. Only you see these changes, and each theme keeps its own."
        />
        <fieldset
            v-for="group in settings.groups.value"
            :key="group.label ?? ''"
            class="space-y-4"
        >
            <legend v-if="group.label" class="text-sm font-medium">
                {{ group.label }}
            </legend>
            <template v-for="field in group.fields" :key="field.key">
                <label
                    v-if="field.type === 'boolean'"
                    class="flex items-start gap-2 text-sm"
                >
                    <input
                        type="checkbox"
                        class="mt-0.5 size-4 accent-primary"
                        :checked="settings.value(field.key) === true"
                        @change="settings.set(field.key, checked($event))"
                    />
                    <span>
                        <span class="font-medium">{{ field.label }}</span>
                        <span
                            v-if="field.description"
                            class="block text-xs text-muted-foreground"
                            >{{ field.description }}</span
                        >
                        <InputError :message="settings.error(field.key)" />
                    </span>
                </label>
                <FormField
                    v-else
                    :label="field.label"
                    :for="
                        field.type === 'segmented' ? undefined : id(field.key)
                    "
                    :hint="field.description ?? undefined"
                    :error="settings.error(field.key)"
                >
                    <div
                        v-if="field.type === 'segmented'"
                        role="radiogroup"
                        :aria-label="field.label"
                        class="flex flex-wrap gap-4"
                    >
                        <label
                            v-for="option in field.options"
                            :key="option.value"
                            class="flex items-center gap-2 text-sm"
                        >
                            <input
                                type="radio"
                                class="size-4 accent-primary"
                                :name="id(field.key)"
                                :value="option.value"
                                :checked="
                                    settings.value(field.key) === option.value
                                "
                                @change="settings.set(field.key, option.value)"
                            />
                            {{ option.label }}
                        </label>
                    </div>
                    <NativeSelect
                        v-else-if="field.type === 'select'"
                        :id="id(field.key)"
                        class="max-w-xs"
                        :options="field.options"
                        :model-value="String(settings.value(field.key) ?? '')"
                        @update:model-value="settings.set(field.key, $event)"
                    />
                    <div
                        v-else-if="field.type === 'range'"
                        class="flex max-w-xs items-center gap-3"
                    >
                        <input
                            :id="id(field.key)"
                            type="range"
                            class="w-full accent-primary"
                            :min="field.min ?? undefined"
                            :max="field.max ?? undefined"
                            :step="field.step ?? 'any'"
                            :value="settings.value(field.key)"
                            @input="settings.set(field.key, number($event))"
                        />
                        <output
                            :for="id(field.key)"
                            class="shrink-0 text-sm tabular-nums"
                            >{{ settings.value(field.key) }}
                            {{ field.unit }}</output
                        >
                    </div>
                    <div
                        v-else-if="field.type === 'color'"
                        class="flex items-center gap-3"
                    >
                        <input
                            :id="id(field.key)"
                            type="color"
                            class="h-9 w-14 rounded-md border bg-transparent p-1"
                            :value="settings.value(field.key) ?? '#808080'"
                            @input="settings.set(field.key, text($event))"
                        />
                        <span class="text-sm text-muted-foreground">{{
                            settings.value(field.key) ??
                            $t("The theme's own colour")
                        }}</span>
                    </div>
                    <Input
                        v-else-if="field.type === 'number'"
                        :id="id(field.key)"
                        type="number"
                        class="max-w-xs"
                        :min="field.min ?? undefined"
                        :max="field.max ?? undefined"
                        :step="field.step ?? 'any'"
                        :model-value="Number(settings.value(field.key))"
                        @input="settings.set(field.key, number($event))"
                    />
                    <Input
                        v-else
                        :id="id(field.key)"
                        class="max-w-xs"
                        :maxlength="field.maxLength"
                        :model-value="String(settings.value(field.key) ?? '')"
                        @input="settings.set(field.key, text($event))"
                    />
                </FormField>
            </template>
        </fieldset>
        <InputError :message="settings.formError.value" />
        <div class="flex flex-wrap gap-2">
            <Button
                type="submit"
                :disabled="settings.pending.value || !settings.dirty.value"
            >
                <Spinner v-if="settings.pending.value" />
                {{ $t('Save') }}
            </Button>
            <Button
                v-if="settings.adjusted.value"
                type="button"
                variant="outline"
                :disabled="settings.pending.value"
                @click="settings.useDefaults()"
            >
                {{ $t("Use the theme's defaults") }}
            </Button>
        </div>
    </form>
</template>
