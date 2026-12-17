<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import {
    useAppSystems,
    type AppSystemsPickerProps,
} from '@proxmotion/theme-sdk';

/**
 * The operating system versions an app is offered on (docs/adr/0026). The
 * one place they are chosen: a tick is saved at once, nothing waits for
 * publishing. What the recipe says it runs on is marked as suggested.
 */
const props = defineProps<AppSystemsPickerProps>();

const {
    ticked,
    saving,
    error,
    groups,
    fits,
    untickedSuggestions,
    tick,
    tickSuggested,
} = useAppSystems(props);
</script>

<template>
    <div class="grid gap-3" data-test="app-systems">
        <p
            v-if="osVersions.length === 0"
            class="rounded-lg border border-dashed p-3 text-sm text-muted-foreground"
        >
            {{
                $t(
                    'No operating systems yet. Add them on the OS templates page first.',
                )
            }}
        </p>
        <template v-else>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs text-muted-foreground">
                    {{
                        $t(
                            'The app is offered only on the versions you tick. A tick is saved at once.',
                        )
                    }}
                </p>
                <Button
                    v-if="untickedSuggestions.length"
                    type="button"
                    variant="outline"
                    size="sm"
                    :disabled="saving"
                    data-test="tick-suggested"
                    @click="tickSuggested"
                >
                    {{ $t('Tick the suggested ones') }}
                </Button>
            </div>
            <div class="flex flex-col gap-3">
                <div v-for="group in groups" :key="group.system">
                    <div class="mb-1 text-sm font-medium">
                        {{ group.system }}
                    </div>
                    <div class="flex flex-wrap gap-x-4 gap-y-1">
                        <Label
                            v-for="version in group.versions"
                            :key="version.id"
                            class="flex items-center gap-2 font-normal"
                            :class="{ 'opacity-50': !fits(version) }"
                        >
                            <Checkbox
                                :model-value="ticked.includes(version.id)"
                                :disabled="
                                    saving ||
                                    (!fits(version) &&
                                        !ticked.includes(version.id))
                                "
                                :data-test="`os-version-${version.id}`"
                                @update:model-value="
                                    (value) => tick(version.id, value)
                                "
                            />
                            {{ version.version }}
                            <span
                                v-if="app.suggested_ids.includes(version.id)"
                                class="text-xs text-status-success-foreground"
                                >{{ $t('suggested') }}</span
                            >
                        </Label>
                    </div>
                </div>
            </div>
        </template>
        <p v-if="error" class="text-sm text-status-danger-text">
            {{ error }}
        </p>
    </div>
</template>
