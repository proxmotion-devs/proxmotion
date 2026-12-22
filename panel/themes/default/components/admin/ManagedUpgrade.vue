<script setup lang="ts">
import { Button } from '@/components/ui/button';
import Input from '@/components/ui/input/Input.vue';
import FormField from '@/components/admin/FormField.vue';
defineProps<{
    available: boolean;
    compose?: boolean;
    /** Why it cannot be installed from here (English key); null shows nothing. */
    hint?: string | null;
    target: string | null;
    form: {
        confirm_version: string;
        password: string;
        processing: boolean;
        errors: Partial<Record<string, string>>;
    };
    /** The state of `operation` (English key). */
    status?: string;
    operation?: {
        target: string;
        status: string;
        observation: { phase?: string; logs?: string[] } | null;
    } | null;
}>();
defineEmits<{ start: [] }>();
</script>
<template>
    <section
        v-if="available || compose || hint || operation"
        class="space-y-3 rounded-xl border p-5"
        data-test="managed-upgrade"
    >
        <template v-if="available">
            <p>
                {{
                    $t(
                        'The panel will be unavailable during the upgrade. Type the version and confirm your password.',
                    )
                }}
            </p>
            <form class="space-y-3" @submit.prevent="$emit('start')">
                <FormField
                    label="Target version"
                    :error="form.errors.confirm_version || form.errors.target"
                >
                    <Input
                        v-model="form.confirm_version"
                        :placeholder="target ?? ''"
                        autocomplete="off"
                    />
                </FormField>
                <FormField
                    label="Password"
                    :error="form.errors.password || form.errors.plan"
                >
                    <Input
                        v-model="form.password"
                        type="password"
                        autocomplete="current-password"
                    />
                </FormField>
                <Button
                    :disabled="
                        form.processing ||
                        form.confirm_version !== target ||
                        !form.password
                    "
                    type="submit"
                    >{{
                        $t('Install :version', { version: target ?? '' })
                    }}</Button
                >
            </form>
        </template>
        <p v-else-if="compose">
            {{
                $t(
                    'This panel runs in Docker, where upgrades cannot be started from this page yet. On the Docker host (Linux or Windows), set PROXMOTION_VERSION in .env to the new version, then run docker compose pull and docker compose up -d.',
                )
            }}
        </p>
        <p v-else-if="hint">{{ $t(hint, { version: target ?? '' }) }}</p>
        <div v-if="operation" role="status">
            <p>
                {{ operation.target }} ·
                {{ $t(status ?? operation.status) }}
            </p>
            <pre class="max-h-64 overflow-auto text-xs">{{
                operation.observation?.logs?.join('\n')
            }}</pre>
        </div>
    </section>
</template>
