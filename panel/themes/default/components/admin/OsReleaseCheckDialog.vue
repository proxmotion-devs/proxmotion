<script setup lang="ts">
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { Link } from '@inertiajs/vue3';
import {
    useOsReleaseCheck,
    type OsReleaseCheckDialogProps,
    catalogLinks,
} from '@proxmotion/theme-sdk';

/**
 * Compares an OS template with /etc/os-release of a running server built
 * from it (docs/adr/0024 §8, 0026): what the server reports next to the
 * template's system and version. Nothing is saved.
 */
const props = defineProps<OsReleaseCheckDialogProps>();

const open = defineModel<boolean>('open', { required: true });

const { server, servers, result, error, noServer, loading, pick, reported } =
    useOsReleaseCheck(props, open);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-2xl" data-test="os-release-check">
            <DialogHeader>
                <DialogTitle>
                    {{
                        $t('Check :name against a server', {
                            name: template.name,
                        })
                    }}
                </DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Reads /etc/os-release of a running server built from this template through its guest agent. Nothing is saved until you save the template.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <div v-if="servers.length > 1" class="grid gap-1">
                <label for="os-release-server" class="text-sm font-medium">{{
                    $t('Server')
                }}</label>
                <NativeSelect
                    id="os-release-server"
                    :model-value="server"
                    :options="servers"
                    :disabled="loading"
                    @update:model-value="pick"
                />
            </div>

            <div
                v-if="loading"
                class="flex items-center gap-2 text-sm text-muted-foreground"
            >
                <Spinner />
                {{ $t('Reading /etc/os-release…') }}
            </div>
            <Notice v-else-if="error" data-test="os-release-error">
                {{ error }}
                <Link
                    v-if="noServer"
                    :href="catalogLinks.createServer(template.uuid)"
                    class="mt-2 block font-medium underline"
                    data-test="os-release-create-server"
                >
                    {{ $t('Create a server from this template') }}
                </Link>
            </Notice>
            <template v-else-if="result">
                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                    <dt class="text-muted-foreground">{{ $t('Template') }}</dt>
                    <dd class="font-medium">{{ result.template_system }}</dd>
                    <dt class="text-muted-foreground">{{ $t('Server') }}</dt>
                    <dd class="font-medium">{{ result.server_system }}</dd>
                </dl>
                <span class="font-mono text-xs text-muted-foreground">{{
                    reported
                }}</span>
                <Notice
                    tone="success"
                    v-if="result.version_matches === true"
                    data-test="os-release-match"
                >
                    {{ $t('The version matches the server.') }}
                </Notice>
                <Notice
                    v-else-if="result.version_matches === false"
                    data-test="os-release-mismatch"
                >
                    {{
                        $t(
                            'The server reports another version. Check that the template is of the version you picked.',
                        )
                    }}
                </Notice>
            </template>

            <DialogFooter>
                <Button variant="outline" @click="open = false">{{
                    $t('Close')
                }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
