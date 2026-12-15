<script setup lang="ts">
import { useAdminAlerts, ALERT_LABELS, useLocale } from '@proxmotion/theme-sdk';
const {
    active,
    dismissed,
    activeCount,
    critical,
    pending,
    errors,
    dismiss,
    restore,
} = useAdminAlerts();
const { t } = useLocale();
</script>
<template>
    <details class="compass-alerts relative text-sm" data-compass="alerts">
        <summary :class="{ 'text-destructive': critical }">
            {{ t('Alerts') }} · {{ activeCount }}
        </summary>
        <div class="compass-popover">
            <p v-if="!activeCount">{{ t('Nothing needs attention') }}</p>
            <div
                v-for="item in [...active, ...dismissed]"
                :key="item.key"
                class="border-b py-2"
            >
                <component
                    :is="item.href ? 'a' : 'span'"
                    :href="item.href ?? undefined"
                    :class="{ 'text-muted-foreground': item.dismissed }"
                >
                    {{
                        t(ALERT_LABELS[item.key] ?? item.key, {
                            percent: String(item.value ?? ''),
                        })
                    }}
                    <strong v-if="item.key !== 'ip-pool'">{{
                        item.count
                    }}</strong>
                </component>
                <button
                    type="button"
                    class="underline"
                    :disabled="pending.has(item.key)"
                    @click="item.dismissed ? restore(item) : dismiss(item)"
                >
                    {{ t(item.dismissed ? 'Show again' : 'Ignore') }}
                </button>
                <p v-if="errors.has(item.key)" role="alert">
                    {{ errors.get(item.key) }}
                </p>
            </div>
        </div>
    </details>
</template>
