import { useHttp } from '@inertiajs/vue3';
import { computed, onScopeDispose, readonly, ref, watch, type Ref } from 'vue';
import { useShownOnce } from '@/lib/versionReload';
import {
    password,
    console as consolePage,
    recoveryConsole,
} from '@/routes/admin/servers';
import type { Props as Vm } from './Show';
import type { Props as Container } from './ShowContainer';

/** A shown password hides itself again. */
const HIDE_AFTER_MS = 60_000;

export function useServerAccess(
    props: Readonly<Vm | Container>,
    tab: Readonly<Ref<string>>,
) {
    const request = useHttp();
    const revealedPassword = ref<string | null>(null);
    useShownOnce(() => revealedPassword.value !== null);
    const passwordFailed = ref(false);
    const revealing = ref(false);
    const eligible = () =>
        tab.value === 'overview' &&
        props.server.has_password &&
        ('containerTemplates' in props
            ? props.server.status === 'active'
            : props.server.status !== 'terminated');
    const canOpen = computed(() => {
        if (props.server.status !== 'active') return false;
        if ('containerTemplates' in props)
            return (
                props.live?.vm === 'present' &&
                props.live.power === 'running' &&
                !props.server.busy &&
                !props.tasks.some(
                    (task) =>
                        task.status === 'queued' || task.status === 'running',
                )
            );
        return (
            props.server.guest_type !== 'lxc' &&
            (props.vm?.state ?? 'present') === 'present'
        );
    });
    const consoleUrl = computed(() =>
        canOpen.value ? consolePage.url(props.server.uuid) : null,
    );
    const recoveryUrl = computed(() =>
        canOpen.value && 'containerTemplates' in props
            ? recoveryConsole.url(props.server.uuid)
            : null,
    );
    let generation = 0;
    let hideTimer: ReturnType<typeof setTimeout> | undefined;
    function hidePassword() {
        clearTimeout(hideTimer);
        generation++;
        revealedPassword.value = null;
        passwordFailed.value = false;
        revealing.value = false;
    }
    watch(
        [
            () => props.server.uuid,
            () => props.server.status,
            eligible,
            () => {
                const task = props.tasks.find((item) =>
                    ['create', 'reinstall', 'reset_password'].includes(
                        item.type,
                    ),
                );
                return task && task.uuid + ':' + task.status;
            },
        ],
        hidePassword,
        { flush: 'sync' },
    );
    onScopeDispose(hidePassword);
    async function revealPassword() {
        if (!eligible() || revealing.value || request.processing) return;
        const id = ++generation;
        revealing.value = true;
        passwordFailed.value = false;
        try {
            const result = (await request.submit(
                password(props.server.uuid),
            )) as { password: string | null };
            if (id === generation) {
                revealedPassword.value = result.password;
                if (result.password)
                    hideTimer = setTimeout(hidePassword, HIDE_AFTER_MS);
                passwordFailed.value = !result.password;
            }
        } catch {
            if (id === generation) passwordFailed.value = true;
        } finally {
            if (id === generation) revealing.value = false;
        }
    }
    return {
        consoleUrl,
        recoveryUrl,
        revealedPassword: readonly(revealedPassword),
        passwordFailed: readonly(passwordFailed),
        revealing: readonly(revealing),
        revealPassword,
        hidePassword,
    };
}
