<script setup lang="ts">
import {
    useFormatters,
    usePoolCommand,
    type PoolCommandProps,
} from '@proxmotion/theme-sdk';
import Notice from '@/components/admin/Notice.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';

const props = defineProps<PoolCommandProps>();
const {
    choice,
    selected,
    disks,
    differentSizes,
    command,
    kinds,
    raidLevels,
    compressions,
} = usePoolCommand(props);
const { formatBytes } = useFormatters();
</script>

<template>
    <Dialog>
        <DialogTrigger as-child>
            <Button>{{ $t('How to add a pool') }}</Button>
        </DialogTrigger>
        <DialogContent class="max-h-[90vh] overflow-y-auto">
            <DialogTitle>{{ $t('How to add a pool') }}</DialogTitle>
            <DialogDescription>
                {{
                    $t(
                        'Run the command as root on the selected node. The panel sends nothing.',
                    )
                }}
            </DialogDescription>
            <label class="grid gap-1 text-sm">
                {{ $t('Node') }}
                <select
                    v-model="choice.node"
                    class="native-select rounded-md border p-2"
                >
                    <option disabled value="">{{ $t('Choose a node') }}</option>
                    <option v-for="n in nodes" :key="n.uuid" :value="n.uuid">
                        {{ n.cluster }} · {{ n.name }}
                    </option>
                </select>
            </label>
            <label class="grid gap-1 text-sm">
                {{ $t('Type') }}
                <select
                    v-model="choice.kind"
                    class="native-select rounded-md border p-2"
                >
                    <option
                        v-for="(label, key) in kinds"
                        :key="key"
                        :value="key"
                    >
                        {{ $t(label) }}
                    </option>
                </select>
            </label>
            <template v-if="choice.kind === 'zfs'">
                <div class="grid grid-cols-3 gap-2 text-sm">
                    <label class="grid gap-1">
                        {{ $t('RAID level') }}
                        <select
                            v-model="choice.raidlevel"
                            class="native-select rounded-md border p-2"
                        >
                            <option v-for="level in raidLevels" :key="level">
                                {{ level }}
                            </option>
                        </select>
                    </label>
                    <label class="grid gap-1">
                        {{ $t('ashift') }}
                        <select
                            v-model="choice.ashift"
                            class="native-select rounded-md border p-2"
                        >
                            <option v-for="n in 8" :key="n" :value="n + 8">
                                {{ n + 8 }}
                            </option>
                        </select>
                    </label>
                    <label class="grid gap-1">
                        {{ $t('Compression') }}
                        <select
                            v-model="choice.compression"
                            class="native-select rounded-md border p-2"
                        >
                            <option v-for="c in compressions" :key="c">
                                {{ c }}
                            </option>
                        </select>
                    </label>
                </div>
                <p class="text-xs">
                    {{
                        $t(
                            'Choose one disk for single. Minimums are 2 for mirror, 3 for raidz, 4 for raidz2 and 5 for raidz3. For raid10 choose an even number of disks, at least 4.',
                        )
                    }}
                </p>
            </template>
            <p v-if="selected?.disks.length === 0" role="status">
                {{ $t('Proxmox reports no unused disks on this node.') }}
            </p>
            <fieldset
                v-else-if="choice.kind === 'zfs' && selected"
                class="grid gap-1 text-sm"
            >
                <legend>{{ $t('Unused disks') }}</legend>
                <label
                    v-for="d in selected.disks"
                    :key="d.id"
                    class="flex items-center gap-2"
                >
                    <input
                        v-model="choice.disks"
                        type="checkbox"
                        :value="d.id"
                    />
                    {{ d.devpath }} · {{ d.model ?? $t('Not reported') }}
                </label>
            </fieldset>
            <label v-else class="grid gap-1 text-sm">
                {{ $t('Disk') }}
                <select
                    v-model="choice.disk"
                    :disabled="!selected"
                    class="native-select rounded-md border p-2"
                >
                    <option disabled :value="null">
                        {{ $t('Choose a disk') }}
                    </option>
                    <option
                        v-for="d in selected?.disks"
                        :key="d.id"
                        :value="d.id"
                    >
                        {{ d.devpath }} · {{ d.model ?? $t('Not reported') }}
                    </option>
                </select>
            </label>
            <div
                v-for="disk in disks"
                :key="disk.id"
                class="rounded-md border p-3 text-sm wrap-anywhere"
            >
                <strong>{{ disk.devpath }}</strong>
                <p>
                    {{ $t('Model') }} · {{ disk.model ?? $t('Not reported') }}
                </p>
                <p>
                    {{ $t('Serial number') }} ·
                    {{ disk.serial ?? $t('Not reported') }}
                </p>
                <p>
                    {{ $t('Size') }} ·
                    {{
                        disk.size_bytes === null
                            ? $t('Not reported')
                            : formatBytes(disk.size_bytes)
                    }}
                </p>
            </div>
            <p v-if="differentSizes" role="alert" class="text-sm font-medium">
                {{ $t('The selected disks have different sizes.') }}
            </p>
            <label
                v-if="choice.kind === 'directory'"
                class="grid gap-1 text-sm"
            >
                {{ $t('File system') }}
                <select
                    v-model="choice.filesystem"
                    class="native-select rounded-md border p-2"
                >
                    <option value="ext4">ext4</option>
                    <option value="xfs">xfs</option>
                </select>
            </label>
            <label class="grid gap-1 text-sm">
                {{ $t('Name') }}
                <Input
                    v-model="choice.name"
                    maxlength="100"
                    autocomplete="off"
                />
                <span class="text-xs">
                    {{
                        $t(
                            'Use 2 to 100 characters. Start with a letter. Use letters, digits, dots, hyphens or underscores.',
                        )
                    }}
                </span>
            </label>
            <p v-if="choice.kind === 'zfs'" class="text-xs">
                {{
                    $t(
                        'ZFS names cannot start with mirror, raidz, draid or spare. The name log is reserved.',
                    )
                }}
            </p>
            <p v-if="disks.length && choice.name && !command" role="status">
                {{ $t('Check the node, disk selection and pool name.') }}
            </p>
            <template v-if="command">
                <Notice tone="danger">
                    {{
                        $t(
                            'Everything on every selected disk will be lost. Check each device and serial number on the node before running the command.',
                        )
                    }}
                </Notice>
                <pre
                    class="rounded-md border p-3 text-sm wrap-anywhere whitespace-pre-wrap select-all"
                ><code>{{ command }}</code></pre>
            </template>
        </DialogContent>
    </Dialog>
</template>
