<script setup lang="ts">
import { SlidersHorizontal } from '@lucide/vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import LimitFields from '@/components/servers/LimitFields.vue';
import SlotFields from '@/components/servers/SlotFields.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import {
    useServerResources,
    type ServerResourcesProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerResourcesProps>();
const {
    open,
    form,
    packageOptions,
    choosePackage,
    smallerDisk,
    openDialog,
    submit,
} = useServerResources(props);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button
                variant="outline"
                size="sm"
                :disabled="disabled"
                @click.prevent="openDialog"
            >
                <SlidersHorizontal class="h-4 w-4" />
                {{ $t('Change resources') }}
            </Button>
        </DialogTrigger>
        <DialogContent class="max-h-[90dvh] overflow-y-auto">
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <DialogTitle>{{ $t('Change resources') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'CPU and memory of a running server take effect when it is restarted. The disk can only grow. With fewer IP addresses, the newest additional ones are released.',
                        )
                    }}
                </DialogDescription>

                <FormField
                    label="Package"
                    for="package"
                    :error="form.errors.package"
                >
                    <NativeSelect
                        id="package"
                        :model-value="form.package"
                        :options="packageOptions"
                        @update:model-value="choosePackage"
                    />
                </FormField>

                <div class="grid gap-4 sm:grid-cols-3">
                    <FormField
                        label="vCPU"
                        for="cpu_cores"
                        :error="form.errors.cpu_cores"
                    >
                        <Input
                            id="cpu_cores"
                            v-model.number="form.cpu_cores"
                            type="number"
                            min="1"
                        />
                    </FormField>
                    <FormField
                        label="Memory (MiB)"
                        for="memory_mib"
                        :error="form.errors.memory_mib"
                    >
                        <Input
                            id="memory_mib"
                            v-model.number="form.memory_mib"
                            type="number"
                            min="128"
                        />
                    </FormField>
                    <FormField
                        label="Disk (GiB)"
                        for="disk_gib"
                        :error="form.errors.disk_gib"
                    >
                        <Input
                            id="disk_gib"
                            v-model.number="form.disk_gib"
                            type="number"
                            min="1"
                        />
                    </FormField>
                    <FormField
                        label="IPv4 addresses"
                        for="ipv4_count"
                        :error="form.errors.ipv4_count"
                    >
                        <Input
                            id="ipv4_count"
                            v-model.number="form.ipv4_count"
                            type="number"
                            min="0"
                        />
                    </FormField>
                    <FormField
                        label="IPv6 addresses"
                        for="ipv6_count"
                        :error="form.errors.ipv6_count"
                    >
                        <Input
                            id="ipv6_count"
                            v-model.number="form.ipv6_count"
                            type="number"
                            min="0"
                        />
                    </FormField>
                    <FormField
                        label="Port speed (Mbps)"
                        for="port_speed_mbps"
                        :error="form.errors.port_speed_mbps"
                        hint="Empty: unlimited."
                    >
                        <Input
                            id="port_speed_mbps"
                            v-model.number="form.port_speed_mbps"
                            type="number"
                            min="1"
                        />
                    </FormField>
                    <FormField
                        label="Traffic (GB)"
                        for="traffic_gb"
                        :error="form.errors.traffic_gb"
                        hint="Empty: unlimited."
                    >
                        <Input
                            id="traffic_gb"
                            v-model.number="form.traffic_gb"
                            type="number"
                            min="1"
                        />
                    </FormField>
                </div>

                <LimitFields
                    v-model:cpu-limit="form.cpu_limit"
                    v-model:cpu-units="form.cpu_units"
                    v-model:disk-mb-s="form.disk_mb_s"
                    v-model:disk-iops="form.disk_iops"
                    :errors="form.errors"
                />

                <SlotFields
                    v-model:snapshots="form.snapshot_slots"
                    v-model:backups="form.backup_slots"
                    :errors="form.errors"
                />

                <p v-if="smallerDisk" class="text-sm text-status-warning-text">
                    {{
                        $t(
                            'Disks cannot shrink: the disk keeps its current size.',
                        )
                    }}
                </p>

                <label class="flex items-start gap-2 text-sm">
                    <Checkbox
                        :model-value="form.reboot"
                        @update:model-value="
                            (checked) => (form.reboot = checked === true)
                        "
                    />
                    <span>{{
                        $t('Restart the server now if CPU or memory change')
                    }}</span>
                </label>

                <DialogFooter class="dialog-sticky-footer gap-2">
                    <DialogClose as-child>
                        <Button type="button" variant="secondary">{{
                            $t('Cancel')
                        }}</Button>
                    </DialogClose>
                    <Button type="submit" :disabled="form.processing">
                        <Spinner v-if="form.processing" />
                        {{ $t('Apply') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
