<script setup lang="ts">
import { ArrowRightLeft } from '@lucide/vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import PowerStateBadge from '@/components/servers/PowerStateBadge.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import {
    useNodeEvacuation,
    type NodeEvacuationProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<NodeEvacuationProps>();

const {
    form,
    open,
    results,
    targetOptions,
    storageOptions,
    routedChosen,
    toggle,
    start,
    submit,
    canSubmit,
} = useNodeEvacuation(props);
</script>

<template>
    <div class="flex flex-col gap-3" data-test="node-evacuation">
        <div>
            <Button
                variant="outline"
                size="sm"
                :disabled="servers.length === 0 || targets.length === 0"
                data-test="node-evacuation-open"
                @click="start"
            >
                <ArrowRightLeft class="size-4" aria-hidden="true" />
                {{ $t('Move servers to another node') }}
            </Button>
        </div>

        <ul
            v-if="results.length > 0"
            class="flex flex-col gap-1 rounded-xl border p-3 text-sm"
            data-test="node-evacuation-results"
        >
            <li
                v-for="result in results"
                :key="result.uuid"
                class="flex flex-wrap gap-2"
            >
                <span class="font-medium">{{
                    result.hostname ?? result.uuid
                }}</span>
                <span
                    :class="
                        result.move === null
                            ? 'text-status-danger-text'
                            : 'text-muted-foreground'
                    "
                >
                    {{ result.move === null ? result.reason : $t('Queued') }}
                </span>
            </li>
        </ul>
    </div>

    <FormDialog
        v-model:open="open"
        title="Move servers to another node"
        description="Each chosen server moves to the node and storage below, live while it runs, as Move on its own page would. Use this before updating or restarting this node."
        submit-label="Move"
        wide
        :processing="form.processing"
        :submit-disabled="!canSubmit"
        @submit="submit"
    >
        <FormField
            label="Target node"
            for="evacuation_node"
            :error="form.errors.target_node"
        >
            <NativeSelect
                id="evacuation_node"
                v-model="form.target_node"
                :options="targetOptions"
                placeholder="Choose a node"
            />
        </FormField>
        <FormField
            label="Storage"
            for="evacuation_storage"
            hint="The storage the disks go to. Automatically: the one placement would pick for each server."
            :error="form.errors.storage"
        >
            <NativeSelect
                id="evacuation_storage"
                v-model="form.storage"
                :options="storageOptions"
            />
        </FormField>

        <div class="flex flex-col gap-2">
            <p class="text-sm font-medium">{{ $t('Servers') }}</p>
            <p v-if="form.errors.servers" class="text-sm text-destructive">
                {{ form.errors.servers }}
            </p>
            <ul class="flex max-h-72 flex-col gap-1 overflow-y-auto">
                <li v-for="server in servers" :key="server.uuid">
                    <Label
                        class="flex items-start gap-2 font-normal"
                        :class="{ 'opacity-60': server.refusal !== null }"
                    >
                        <Checkbox
                            :model-value="form.servers.includes(server.uuid)"
                            :disabled="server.refusal !== null"
                            :data-test="`evacuation-server-${server.uuid}`"
                            @update:model-value="
                                toggle(server.uuid, $event === true)
                            "
                        />
                        <span class="flex flex-col">
                            <span>
                                {{ server.hostname }}
                                <span
                                    class="font-mono text-xs text-muted-foreground"
                                    >VM {{ server.vmid }}</span
                                >
                            </span>
                            <PowerStateBadge :power="server.power" />
                            <span
                                v-if="server.refusal"
                                class="text-xs text-muted-foreground"
                                >{{ server.refusal }}</span
                            >
                        </span>
                    </Label>
                </li>
            </ul>
        </div>

        <Label v-if="routedChosen" class="flex items-start gap-2 font-normal">
            <Checkbox v-model="form.routed_confirmed" />
            {{
                $t(
                    'The provider routes the routed addresses of these servers to the new node.',
                )
            }}
        </Label>
        <Label
            v-if="!node.is_maintenance"
            class="flex items-start gap-2 font-normal"
        >
            <Checkbox v-model="form.maintenance" />
            {{
                $t(
                    'Put this node into maintenance first, so no new server is placed on it.',
                )
            }}
        </Label>
        <Notice v-if="form.errors.maintenance" tone="danger">
            {{ form.errors.maintenance }}
        </Notice>
    </FormDialog>
</template>
