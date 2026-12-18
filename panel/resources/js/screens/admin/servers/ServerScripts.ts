import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { run } from '@/routes/admin/servers/scripts';
import type { GuestScriptRun } from '@/types/admin';
export type ServerScriptsProps = {
    serverUuid: string;
    hostname: string;
    scripts: { uuid: string; name: string }[];
    runs: GuestScriptRun[];
    /** Not active, busy, the VM is not where the panel recorded it, or its guest agent cannot answer. */
    disabled: boolean;
};
export function useServerScripts(props: Readonly<ServerScriptsProps>) {
    const server = props.serverUuid;
    const chosen = ref<string | null>(props.scripts[0]?.uuid ?? null);
    const options = computed(() =>
        props.scripts.map((script) => ({
            value: script.uuid,
            label: script.name,
        })),
    );
    const chosenName = computed(
        () =>
            props.scripts.find((script) => script.uuid === chosen.value)
                ?.name ?? '',
    );

    const open = ref(false);
    const processing = ref(false);

    const confirm = () => {
        if (
            !open.value ||
            props.disabled ||
            processing.value ||
            props.serverUuid !== server ||
            chosen.value === null ||
            !props.scripts.some((s) => s.uuid === chosen.value)
        ) {
            return;
        }

        processing.value = true;
        router.visit(run([props.serverUuid, chosen.value]), {
            preserveScroll: true,

            onFinish: () => {
                processing.value = false;
                open.value = false;
            },
        });
    };

    return { chosen, options, chosenName, open, processing, confirm };
}
