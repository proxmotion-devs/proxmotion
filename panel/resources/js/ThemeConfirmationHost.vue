<script setup lang="ts">
import { computed, provide, shallowRef } from 'vue';
import ConfirmDialog from '@/components/admin/ConfirmDialog.vue';
import { themeConfirmation, type Pending } from '@/screens/admin/Themes';

const pending = shallowRef<Pending>();
provide(themeConfirmation, pending);
const open = computed({
    get: () => !!pending.value,
    set: (value) => {
        if (!value) pending.value?.dismiss();
    },
});
const inspection = computed(() => pending.value?.inspection);
</script>
<template>
    <slot />
    <ConfirmDialog
        v-model:open="open"
        :title="pending?.title ?? ''"
        :description="pending?.description ?? ''"
        :confirm-label="pending?.title ?? ''"
        :destructive="pending?.action === 'remove'"
        @confirm="pending?.accept()"
    >
        <div v-if="inspection" class="space-y-2 text-sm break-all">
            <img
                v-if="inspection.preview"
                :src="inspection.preview"
                alt=""
                class="max-h-36 rounded-lg"
            />
            <strong
                >{{ inspection.name }} ·
                {{ Math.ceil(inspection.size / 1024) }} KiB</strong
            >
            <p v-if="inspection.appearance">
                {{ $t('Appearance theme') }}
            </p>
            <div v-else-if="inspection.newPublisherFingerprint">
                <p>
                    {{ $t('New theme publisher') }} · {{ inspection.publisher }}
                </p>
                <p>
                    {{
                        $t(
                            'Compare this SHA-256 fingerprint with one published through a separate trusted channel before you approve.',
                        )
                    }}
                </p>
                <code class="text-xs">{{
                    inspection.newPublisherFingerprint
                }}</code>
            </div>
            <p v-else>
                {{
                    inspection.official
                        ? $t('Official Proxmotion theme')
                        : $t('Verified publisher')
                }}
                · {{ inspection.publisher }}
            </p>
            <code class="text-xs">{{ inspection.digest }}</code>
            <p v-if="inspection.replaces" class="font-medium text-destructive">
                {{
                    $t(
                        'This replaces the incompatible build. If selected, it will be reset to Default. Activate the new build separately.',
                    )
                }}
            </p>
        </div>
    </ConfirmDialog>
</template>
