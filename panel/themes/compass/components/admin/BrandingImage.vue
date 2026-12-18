<script setup lang="ts">
import {
    useBrandingImage,
    type BrandingImageProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<BrandingImageProps>();
const { processing, error, upload, remove } = useBrandingImage(props);
</script>
<template>
    <section>
        <label
            >{{ label
            }}<input type="file" :disabled="processing" @change="upload"
        /></label>
        <img v-if="url" :src="url" :alt="label" /><button
            v-if="url"
            :disabled="processing"
            @click="remove"
        >
            {{ $t('Delete') }}
        </button>
        <p v-if="error" role="alert">{{ error }}</p>
    </section>
</template>
