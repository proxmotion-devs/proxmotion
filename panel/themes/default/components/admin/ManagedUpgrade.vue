<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import FormField from '@/components/admin/FormField.vue';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import UpgradeCommands from '@/components/admin/UpgradeCommands.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import Input from '@/components/ui/input/Input.vue';
import { Spinner } from '@/components/ui/spinner';
import {
    screenLinks,
    type PreflightCheck,
    type UpdatesProps,
    type UpdateState,
} from '@proxmotion/theme-sdk';

const props = defineProps<{
    state: UpdateState;
    target: string | null;
    hint: string | null;
    blockers: PreflightCheck[];
    setupSteps: string[];
    canBackup?: boolean;
    form: {
        password: string;
        processing: boolean;
        errors: Partial<Record<string, string>>;
        clearErrors: () => void;
    };
    status: string;
    operation: UpdatesProps['hostUpgrade'];
    upgrading: boolean;
}>();
defineEmits<{ start: [] }>();

const open = ref(false);
const requestError = computed(() => {
    const errors = props.form.errors;
    return (
        errors.plan || errors.target || errors.confirm_version || errors.channel
    );
});
watch(
    [() => props.target, () => props.state],
    ([target, state], [previous]) => {
        // Deferred checks can reload after a rejected password.
        if (target !== previous || (state !== 'ready' && state !== 'checking'))
            open.value = false;
    },
);
watch(open, (visible) => {
    if (!visible) {
        props.form.password = '';
        props.form.clearErrors();
    }
});
</script>

<template>
    <div
        v-if="upgrading || target"
        class="space-y-3 text-sm"
        data-test="managed-upgrade"
    >
        <div v-if="upgrading && operation" role="status" class="space-y-2">
            <div class="flex items-center gap-2">
                <span class="font-mono">{{ operation.target }}</span>
                <StatusBadge
                    :tone="
                        operation.status === 'queued' ? 'neutral' : 'progress'
                    "
                    :label="status"
                />
            </div>
            <pre
                class="max-h-64 overflow-auto rounded-md bg-muted p-3 text-xs"
                >{{ operation.observation?.logs?.join('\n') }}</pre>
        </div>
        <template v-else-if="state === 'setup' || state === 'unsigned'">
            <p v-if="state === 'setup'" class="font-medium">
                {{ $t('One-click updates are not set up on this server yet.') }}
            </p>
            <p v-if="hint" class="wrap-anywhere text-muted-foreground">
                {{ $t(hint, { version: target ?? '' }) }}
            </p>
            <UpgradeCommands
                v-if="state === 'setup'"
                :lines="setupSteps"
                setup
            />
        </template>
        <template v-else-if="target">
            <Dialog v-model:open="open">
                <DialogTrigger as-child>
                    <Button
                        size="lg"
                        class="w-full sm:w-auto"
                        :disabled="state !== 'ready' || form.processing"
                        :aria-describedby="
                            state === 'blocked' && blockers.length
                                ? 'upgrade-blockers'
                                : undefined
                        "
                    >
                        <Spinner v-if="state === 'checking'" />
                        {{
                            state === 'checking'
                                ? $t('Checking…')
                                : $t('Update to :version', { version: target })
                        }}
                    </Button>
                </DialogTrigger>
                <DialogContent class="max-h-[90dvh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>
                            {{ $t('Update to :version', { version: target }) }}
                        </DialogTitle>
                        <DialogDescription>
                            {{
                                $t(
                                    'The panel will be unavailable during the upgrade.',
                                )
                            }}
                        </DialogDescription>
                    </DialogHeader>
                    <form class="grid gap-6" @submit.prevent="$emit('start')">
                        <FormField
                            for="upgrade-password"
                            label="Password"
                            :error="form.errors.password"
                        >
                            <Input
                                id="upgrade-password"
                                v-model="form.password"
                                type="password"
                                autocomplete="current-password"
                                required
                            />
                        </FormField>
                        <Notice v-if="requestError" tone="danger" role="alert">
                            {{ requestError }}
                        </Notice>
                        <DialogFooter class="gap-2">
                            <DialogClose as-child>
                                <Button type="button" variant="secondary">
                                    {{ $t('Cancel') }}
                                </Button>
                            </DialogClose>
                            <Button
                                type="submit"
                                :disabled="
                                    form.processing ||
                                    !form.password ||
                                    state !== 'ready'
                                "
                            >
                                <Spinner v-if="form.processing" />
                                {{
                                    $t('Update to :version', {
                                        version: target,
                                    })
                                }}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
            <Notice
                v-if="state === 'blocked' && blockers.length"
                id="upgrade-blockers"
                role="alert"
            >
                <ul class="space-y-2">
                    <li v-for="item in blockers" :key="item.key">
                        <strong>{{ $t(item.label) }}</strong>
                        <p>{{ $t(item.message, item.replace) }}</p>
                        <Link
                            v-if="item.key === 'backup' && canBackup"
                            :href="screenLinks.panelBackups()"
                            class="underline underline-offset-4"
                        >
                            {{ $t('Open panel backups') }}
                        </Link>
                    </li>
                </ul>
            </Notice>
        </template>
    </div>
</template>
