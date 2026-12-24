<script setup lang="ts">
import {
    useLocale,
    useServerLimits,
    type ServerLimitsProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerLimitsProps>();
const { t } = useLocale();
const { rows, follow, pending, open, form, canReset, reset } =
    useServerLimits(props);
</script>
<template>
    <section class="grid gap-3" data-test="server-limits">
        <h2>{{ t('Rights and limits') }}</h2>
        <p>
            {{ t('Package') }}: {{ limits.package ?? t('Custom') }} ·
            {{ t('Billing system') }}: {{ limits.billing_system ?? '—' }}
            {{ limits.external_id }}
        </p>
        <button v-if="canReset" :disabled="disabled" @click="open = true">
            {{ t('Reset to the package') }}
        </button>
        <div v-if="open" role="alert">
            <p>
                {{
                    t(
                        "The server gets the package's CPU, memory, speeds, traffic, limits and slots again. Its IP addresses are kept, a smaller disk grows for good while a larger one stays, and no snapshot or backup is deleted. CPU and memory change at the next restart.",
                    )
                }}
            </p>
            <button :disabled="form.processing" @click="open = false">
                {{ t('Cancel') }}
            </button>
            <button :disabled="form.processing || disabled" @click="reset">
                {{ t('Reset to the package') }}
            </button>
        </div>
        <table>
            <thead>
                <tr>
                    <th>{{ t('Limit') }}</th>
                    <th>{{ t('This server') }}</th>
                    <th>{{ t('Package') }}</th>
                    <th>{{ t('Source') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in rows" :key="row.key">
                    <td>{{ row.label }}</td>
                    <td>{{ row.value }}</td>
                    <td>{{ row.packageValue }}</td>
                    <td>
                        {{ t(row.sourceLabel) }}
                        <button
                            v-if="row.canFollow"
                            :disabled="pending !== null"
                            @click="follow(row.key)"
                        >
                            {{ t('Follow the package') }}
                        </button>
                    </td>
                </tr>
            </tbody>
        </table>
    </section>
</template>
