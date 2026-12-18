import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import type { OsReleaseResult } from '@/lib/osTemplates';
import { osRelease } from '@/routes/admin/os-templates';
import type { OsTemplate } from '@/types/admin';
import { onScopeDispose, type Ref } from 'vue';
export type OsReleaseCheckDialogProps = {
    template: OsTemplate;
};
export function useOsReleaseCheck(
    props: Readonly<OsReleaseCheckDialogProps>,
    open: Ref<boolean>,
) {
    const server = ref<string | null>(null);
    const servers = ref<{ value: string; label: string }[]>([]);
    const result = ref<OsReleaseResult | null>(null);
    const error = ref<string | null>(null);
    // No running server uses the template yet: the dialog offers to create one.
    const noServer = ref(false);
    const loading = ref(false);
    // Answers for an earlier request are dropped.
    let generation = 0;

    const load = async (wanted: string | null) => {
        const current = ++generation;
        loading.value = true;
        error.value = null;
        noServer.value = false;
        result.value = null;

        try {
            const response = await fetch(
                osRelease.url(props.template.uuid, {
                    query: wanted === null ? {} : { server: wanted },
                }),
                { headers: { Accept: 'application/json' } },
            );
            const body = await response.json().catch(() => ({}));

            if (current !== generation) {
                return;
            }

            servers.value = body.servers ?? servers.value;
            server.value = body.server ?? wanted;

            if (response.ok) {
                result.value = body as OsReleaseResult;
            } else {
                error.value =
                    body.message ?? trans('The server could not be checked.');
                noServer.value = body.no_server === true;
            }
        } catch {
            if (current === generation) {
                error.value = trans('The server could not be checked.');
            }
        } finally {
            if (current === generation) {
                loading.value = false;
            }
        }
    };

    onScopeDispose(() => {
        generation++;
        result.value = null;
    });
    watch(
        [open, () => (open.value ? props.template.uuid : null)],
        ([value]) => {
            generation++;
            result.value = null;
            server.value = null;
            if (value) {
                servers.value = [];
                void load(null);
            }
        },
        { immediate: true },
    );

    const pick = (value: string | null) => {
        if (value !== null && value !== server.value) {
            void load(value);
        }
    };

    const reported = computed(() => {
        const release = result.value?.os_release;

        if (!release) {
            return '';
        }

        return [
            `ID=${release.id}`,
            release.id_like.length
                ? `ID_LIKE="${release.id_like.join(' ')}"`
                : '',
            release.version_id ? `VERSION_ID=${release.version_id}` : '',
        ]
            .filter(Boolean)
            .join(' · ');
    });

    return {
        server,
        servers,
        result,
        error,
        noServer,
        loading,
        pick,
        reported,
    };
}
