import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { formatBytes } from '@/lib/format';
import type { DiskMoveOptions } from '@/types/admin';
import { diskMove as send } from '@/routes/admin/servers';
export type ServerDiskMoveProps = {
    server: string;
    options: DiskMoveOptions;
    disabled?: boolean;
};
export function useServerDiskMove(props: Readonly<ServerDiskMoveProps>) {
    const server = props.server;
    const blocked = () => props.server !== server || props.disabled;

    const open = ref(false);
    const form = useForm({ storage: null as number | null });

    const storageOptions = computed(() =>
        props.options.targets.map((storage) => ({
            value: storage.id,
            label: `${storage.name} (${storage.type}) · ${
                storage.free_bytes === null
                    ? trans('free room unknown')
                    : trans(':size free', {
                          size: formatBytes(storage.free_bytes),
                      })
            }${storage.fits ? '' : ` — ${trans('too little room')}`}`,
            disabled: !storage.fits,
        })),
    );

    const show = () => {
        form.reset();
        form.clearErrors();
        open.value = true;
    };

    const submit = () => {
        if (
            !open.value ||
            blocked() ||
            form.processing ||
            props.options.unavailable !== null ||
            !props.options.targets.some(
                (item) => item.id === form.storage && item.fits,
            )
        )
            return;
        form.submit(send(server), {
            preserveScroll: true,
            onSuccess: () => {
                open.value = false;
            },
        });
    };

    return { open, form, storageOptions, show, submit };
}
