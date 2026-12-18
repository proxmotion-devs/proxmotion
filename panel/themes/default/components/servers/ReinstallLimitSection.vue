<script setup lang="ts">
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import ReinstallLimitFields from '@/components/servers/ReinstallLimitFields.vue';
import { Button } from '@/components/ui/button';
import {
    useServerReinstallLimit,
    type ServerReinstallLimitProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerReinstallLimitProps>();
const {
    summary,
    sourceLabel,
    open,
    form,
    modeOptions,
    openDialog,
    submit,
    formatDateTime,
    reset,
    resetting,
} = useServerReinstallLimit(props);
</script>

<template>
    <section
        class="flex flex-col gap-3 rounded-xl border p-4"
        data-test="reinstall-limit"
    >
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h2 class="font-medium">{{ $t('Reinstall limit') }}</h2>
                <p class="text-xs text-muted-foreground">
                    {{ sourceLabel }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="limit.used"
                    variant="outline"
                    size="sm"
                    data-test="reinstall-limit-reset"
                    :disabled="resetting"
                    @click="reset"
                >
                    {{ $t('Reset count') }}
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    data-test="reinstall-limit-edit"
                    @click="openDialog"
                >
                    {{ $t('Change') }}
                </Button>
            </div>
        </div>

        <p class="text-sm" data-test="reinstall-limit-summary">
            {{ summary }}
            <template
                v-if="
                    limit.limit && limit.remaining === 0 && limit.available_at
                "
            >
                {{
                    $t('The next reinstall is possible after :time.', {
                        time: formatDateTime(limit.available_at),
                    })
                }}
            </template>
        </p>
        <p class="text-xs text-muted-foreground">
            {{
                $t(
                    'Only reinstalls through the billing system count, and failed ones do not. Administrators can always reinstall.',
                )
            }}
            <template v-if="limit.reset_at">
                {{
                    $t('Counted since :time.', {
                        time: formatDateTime(limit.reset_at),
                    })
                }}
            </template>
        </p>

        <FormDialog
            v-model:open="open"
            title="Reinstall limit"
            description="How often the billing system may reinstall this server."
            :processing="form.processing"
            @submit="submit"
        >
            <FormField
                label="Limit"
                for="reinstall_limit_mode"
                :error="form.errors.custom"
            >
                <NativeSelect
                    id="reinstall_limit_mode"
                    v-model="form.custom"
                    :options="modeOptions"
                />
            </FormField>
            <ReinstallLimitFields
                v-if="form.custom === 'server'"
                v-model:limit="form.reinstall_limit"
                v-model:days="form.reinstall_period_days"
                :errors="form.errors"
            />
        </FormDialog>
    </section>
</template>
