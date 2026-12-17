import { useForm } from '@inertiajs/vue3';
import { ref, computed } from 'vue';
import { getActiveLanguage } from 'laravel-vue-i18n';
import { formatDateTime } from '@/lib/format';
import { check } from '@/routes/admin/updates';

export const labels = {
    stable: 'Stable',
    rc: 'Release candidate',
    beta: 'Beta',
} as const;
type Channel = keyof typeof labels;
type Release = {
    version: string;
    channel: Channel;
    url: string;
    notes: string;
};
export type Props = {
    current: string;
    channel: Channel | null;
    configured: boolean;
    automatic: boolean;
    compose: boolean;
    checked: string | null;
    failed: string | null;
    channels: Partial<
        Record<Channel, { entries: Release[]; available: boolean }>
    >;
    history: { version: string; seen: string }[];
};

export function useUpdates(props: Props) {
    const selected = ref<Channel>(props.channel ?? 'stable');
    const docker = ref(props.compose);
    const result = computed(() => props.channels[selected.value]);
    const latest = computed(() => result.value?.entries[0]);
    const form = useForm({});
    const command = computed(() => {
        const prefix = docker.value
            ? 'bash install.sh upgrade --compose'
            : 'sudo proxmotion upgrade';
        return prefix + ' --' + selected.value;
    });
    const commands = computed(() => {
        const checkOnly = command.value + ' --check';
        return result.value?.available && !props.failed
            ? [checkOnly, command.value]
            : [checkOnly];
    });
    const date = (value: string) =>
        formatDateTime(value, getActiveLanguage() || 'en');
    function refresh() {
        if (form.processing) return;
        form.post(check().url, { preserveScroll: true });
    }
    return {
        labels,
        commands,
        selected,
        docker,
        result,
        latest,
        command,
        form,
        date,
        refresh,
    };
}
