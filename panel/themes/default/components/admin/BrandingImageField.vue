<script setup lang="ts">
import { ImageUp, Trash2 } from '@lucide/vue';
import { Button } from '@/components/ui/button';

import {
    useBrandingImage,
    type BrandingImageProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<BrandingImageProps>();
const { input, processing, error, upload, remove } = useBrandingImage(props);
</script>

<template>
    <div class="flex items-start gap-4" :data-test="`branding-${image}`">
        <div
            class="flex size-16 shrink-0 items-center justify-center rounded-md border"
            :class="dark ? 'bg-neutral-950' : 'bg-white'"
        >
            <img
                v-if="url"
                :src="url"
                :alt="$t(label)"
                class="size-12 object-contain"
            />
            <span v-else class="text-xs text-muted-foreground">—</span>
        </div>
        <div class="grid flex-1 gap-2">
            <div>
                <p class="text-sm font-medium">{{ $t(label) }}</p>
                <p class="text-xs text-muted-foreground">{{ $t(hint) }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <input
                    ref="input"
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    class="hidden"
                    :data-test="`branding-${image}-file`"
                    @change="upload"
                />
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="processing"
                    @click="input?.click()"
                >
                    <ImageUp class="h-4 w-4" />
                    {{ url ? $t('Replace') : $t('Upload') }}
                </Button>
                <Button
                    v-if="url"
                    type="button"
                    size="sm"
                    variant="ghost"
                    :disabled="processing"
                    :data-test="`branding-${image}-remove`"
                    @click="remove"
                >
                    <Trash2 class="h-4 w-4" />
                    {{ $t('Remove') }}
                </Button>
            </div>
            <p v-if="error" class="text-sm text-destructive" role="alert">
                {{ error }}
            </p>
        </div>
    </div>
</template>
