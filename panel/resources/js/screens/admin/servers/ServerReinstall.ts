import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import type { OrderedAppOption } from '@/types/admin';
import { reinstall as send } from '@/routes/admin/servers';
import type { OsIcon } from '@/lib/osIcons';
import { confirmsHostname } from '@/lib/hostname';
export type ServerReinstallProps = {
    server: string;
    hostname: string;
    options: {
        osTemplates: { value: string; label: string; icon?: OsIcon }[];
        /** The template the server runs now, when it is still offered. */
        current?: string | null;
        apps: OrderedAppOption[];
    };
    /** The name of the system the server runs now, shown above the choice. */
    currentSystem?: string | null;
    /** The server's current public keys, one per line. */
    sshKeys?: string;
    disabled?: boolean;
};
export function useServerReinstall(props: Readonly<ServerReinstallProps>) {
    const server = props.server;
    const blocked = () => props.server !== server || props.disabled;

    const open = ref(false);

    // The system it runs now unless someone picks another: never silently the first one listed.
    const initialTemplate = () =>
        props.options.current ?? props.options.osTemplates[0]?.value ?? null;

    const templateOptions = computed(() =>
        props.options.osTemplates.map((option) =>
            option.value === props.options.current
                ? {
                      ...option,
                      label: trans(':name (current)', { name: option.label }),
                  }
                : option,
        ),
    );

    const form = useForm({
        os_template: initialTemplate(),
        ssh_keys: props.sshKeys ?? '',
        confirm_hostname: '',
        app: '',
        app_inputs: {} as Record<string, string | number | boolean>,
    });

    // Each time it opens, the keys the server has now (they may have changed
    // since) and its current system again.
    watch(open, (value) => {
        if (!value) {
            form.reset('confirm_hostname', 'app', 'app_inputs');
            form.ssh_keys = '';
        }
        if (value) {
            form.clearErrors();
            form.ssh_keys = props.sshKeys ?? '';
            form.os_template = initialTemplate();
        }
    });

    const submit = () => {
        if (
            !open.value ||
            blocked() ||
            form.processing ||
            !confirmsHostname(form.confirm_hostname, props.hostname) ||
            !props.options.osTemplates.some(
                (item) => item.value === form.os_template,
            )
        )
            return;
        form.submit(send(server), {
            preserveScroll: true,
            onSuccess: () => {
                open.value = false;
                form.reset('confirm_hostname', 'app', 'app_inputs');
            },
        });
    };

    const osIcon = computed(
        () =>
            props.options.osTemplates.find(
                (option) => option.value === form.os_template,
            )?.icon ?? null,
    );

    return { open, templateOptions, osIcon, form, submit };
}
