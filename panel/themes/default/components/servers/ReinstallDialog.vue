<script setup lang="ts">
import { RefreshCw } from '@lucide/vue';
import FormField from '@/components/admin/FormField.vue';
import HostnameConfirmField from '@/components/admin/HostnameConfirmField.vue';
import OsIcon from '@/components/admin/OsIcon.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import OrderedAppFields from '@/components/servers/OrderedAppFields.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import {
    useServerReinstall,
    type ServerReinstallProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerReinstallProps>();
const { open, templateOptions, osIcon, form, submit } =
    useServerReinstall(props);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button
                variant="outline"
                size="sm"
                class="text-destructive hover:bg-destructive/10 hover:text-destructive"
                :disabled="disabled || options.osTemplates.length === 0"
            >
                <RefreshCw class="h-4 w-4" />
                {{ $t('Reinstall') }}
            </Button>
        </DialogTrigger>
        <DialogContent class="max-h-[90dvh] overflow-y-auto">
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <DialogTitle>{{ $t('Reinstall the server?') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'All data on the server is deleted and the chosen operating system is installed. IP addresses and resources stay the same. A new root password is created.',
                        )
                    }}
                    {{
                        $t(
                            'Its snapshots are deleted and its apps removed; its backups are kept.',
                        )
                    }}
                </DialogDescription>

                <p
                    v-if="currentSystem"
                    class="text-sm"
                    data-test="reinstall-current-system"
                >
                    <span class="text-muted-foreground"
                        >{{ $t('Runs now') }}:</span
                    >
                    {{ currentSystem }}
                </p>

                <FormField
                    label="Operating system"
                    for="os_template"
                    :error="form.errors.os_template"
                >
                    <div class="flex items-center gap-2">
                        <OsIcon :icon="osIcon" class="size-7" />
                        <NativeSelect
                            id="os_template"
                            v-model="form.os_template"
                            class="flex-1"
                            :options="templateOptions"
                        />
                    </div>
                </FormField>

                <OrderedAppFields
                    v-model:app="form.app"
                    v-model:inputs="form.app_inputs"
                    :options="options.apps"
                    :os-template="form.os_template"
                    :errors="form.errors as Record<string, string>"
                />

                <FormField
                    label="SSH public keys"
                    for="ssh_keys"
                    :error="form.errors.ssh_keys"
                    hint="The server's current keys; the new system gets exactly these. One key per line."
                >
                    <textarea
                        id="ssh_keys"
                        v-model="form.ssh_keys"
                        rows="3"
                        class="w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-base shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 md:text-xs dark:bg-input/30"
                        placeholder="ssh-ed25519 AAAA… user@host"
                    />
                </FormField>

                <HostnameConfirmField
                    id="confirm_hostname"
                    v-model="form.confirm_hostname"
                    :hostname="hostname"
                    :error="form.errors.confirm_hostname"
                />

                <DialogFooter class="dialog-sticky-footer gap-2">
                    <DialogClose as-child>
                        <Button type="button" variant="secondary">{{
                            $t('Cancel')
                        }}</Button>
                    </DialogClose>
                    <Button
                        type="submit"
                        variant="destructive"
                        :disabled="
                            form.processing ||
                            form.os_template === null ||
                            form.confirm_hostname.trim().toLowerCase() !==
                                hostname.toLowerCase()
                        "
                    >
                        <Spinner v-if="form.processing" />
                        {{ $t('Reinstall') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
