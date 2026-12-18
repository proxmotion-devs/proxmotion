<script setup lang="ts">
import { ArrowRightLeft } from '@lucide/vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import HostnameConfirmField from '@/components/admin/HostnameConfirmField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { useServerMove, type ServerMoveProps } from '@proxmotion/theme-sdk';
const props = defineProps<ServerMoveProps>();
const {
    open,
    form,
    targetOptions,
    nodeOptions,
    groupOptions,
    selectedNode,
    kind,
    needsHostname,
    kindNotes,
    storageHint,
    storageOptions,
    poolOptions,
    openDialog,
    submit,
    refusalId,
    errors,
} = useServerMove(props);
</script>

<template>
    <Button
        variant="outline"
        size="sm"
        :disabled="disabled || options.refusal !== null"
        :aria-describedby="options.refusal !== null ? refusalId : undefined"
        data-test="server-move"
        @click="openDialog"
    >
        <ArrowRightLeft class="h-4 w-4" />
        {{ $t('Move') }}
    </Button>
    <p
        v-if="options.refusal !== null"
        :id="refusalId"
        class="basis-full text-xs text-muted-foreground"
        data-test="server-move-refusal"
    >
        {{ options.refusal }}
    </p>

    <FormDialog
        v-model:open="open"
        title="Move server"
        description="Moves the server to another node. With moves to other clusters turned on, also to another cluster or location."
        submit-label="Move"
        :processing="form.processing"
        @submit="submit"
    >
        <Notice v-if="errors.move" tone="danger" data-test="move-error">
            {{ errors.move }}
        </Notice>

        <p
            v-if="!options.cross_cluster"
            class="text-sm text-muted-foreground"
            data-test="cross-cluster-off"
        >
            {{
                $t(
                    'Moves to other clusters and locations are turned off. Administrators can allow them under Panel settings.',
                )
            }}
        </p>

        <FormField label="Move to" for="move_target">
            <NativeSelect
                id="move_target"
                v-model="form.target"
                :options="targetOptions"
            />
        </FormField>

        <template v-if="form.target === 'node'">
            <FormField label="Node" for="move_node" :error="errors.node">
                <NativeSelect
                    id="move_node"
                    v-model="form.node"
                    :options="nodeOptions"
                    placeholder="Choose a node"
                    data-test="move-node"
                />
            </FormField>
            <FormField
                v-if="selectedNode"
                label="Storage"
                for="move_storage"
                :hint="storageHint"
                :error="errors.storage"
            >
                <NativeSelect
                    id="move_storage"
                    v-model="form.storage"
                    :options="storageOptions"
                />
            </FormField>
        </template>

        <FormField
            v-else
            label="Placement group"
            for="move_group"
            :error="errors.placement_group"
        >
            <NativeSelect
                id="move_group"
                v-model="form.placement_group"
                :options="groupOptions"
                placeholder="Choose a placement group"
            />
        </FormField>

        <p
            v-if="kind"
            class="rounded-md border bg-muted/40 p-3 text-sm"
            data-test="move-kind"
        >
            {{ $t(kindNotes[kind]) }}
        </p>

        <FormField
            v-if="kind === 'location'"
            label="IPv4 pool for the new addresses"
            for="move_pool"
            :error="errors.ipv4_pool"
        >
            <NativeSelect
                id="move_pool"
                v-model="form.ipv4_pool"
                :options="poolOptions"
            />
        </FormField>

        <label
            v-if="options.routed"
            class="flex items-start gap-2 text-sm"
            data-test="move-routed"
        >
            <Checkbox
                :model-value="form.routed_confirmed"
                @update:model-value="
                    (checked) => (form.routed_confirmed = checked === true)
                "
            />
            <span>{{
                $t(
                    'The provider routes the addresses of this server to the new node (the panel cannot move a route).',
                )
            }}</span>
        </label>

        <HostnameConfirmField
            v-if="needsHostname"
            id="move_confirm_hostname"
            v-model="form.confirm_hostname"
            :hostname="hostname"
            :error="errors.confirm_hostname"
        />
    </FormDialog>
</template>
