import { fields } from '../infrastructure';
import { destroy } from '@/routes/admin/apps';
import type { AppOsVersion } from '@/lib/appFilters';
import { router, useForm, usePage, usePoll } from '@inertiajs/vue3';
import { dump, load } from 'js-yaml';
import { computed, ref, watch, onScopeDispose } from 'vue';
import { useDateTime } from '@/composables/useDateTime';
import { editable, pruned } from '@/lib/recipes';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import type {
    RecipeAction,
    RecipeDefinition,
    RecipeInput,
    RecipeOutput,
} from '@/lib/recipes';
import {
    copy as copyRoute,
    diff as diffRoute,
    exportMethod as exportRoute,
    publish as publishRoute,
    revert as revertRoute,
    trial as trialRoute,
} from '@/routes/admin/apps';
import {
    discard,
    importMethod as importDraftRoute,
    save,
} from '@/routes/admin/apps/draft';
import { NETWORK_MODELS } from '@/types/admin';
import type { AppInput, AppInstallationStatus } from '@/types/admin';

/** A trial installation of the app on a test server (docs/adr/0018 §7). */
export type Trial = {
    uuid: string;
    server: { uuid: string; hostname: string };
    version: string;
    status: AppInstallationStatus;
    progress: number;
    step: string | null;
    error: string | null;
    /** The draft has not changed since this trial. */
    current: boolean;
    created_at: string | null;
    finished_at: string | null;
};

export type Snapshot = {
    version: string;
    definition: RecipeDefinition;
    files: Record<string, string>;
};
export type Props = {
    app: {
        slug: string;
        name: string;
        source: 'bundled' | 'custom';
        is_active: boolean;
        editable: boolean;
        installed: boolean;
        copied_from: { slug: string; name: string; version: string } | null;
        upstream_version: string | null;
        /** A bundled app an administrator edited in place. */
        modified: boolean;
        bundled_version: string | null;
        /** A bundled release newer than the one the edit started from. */
        bundled_newer: boolean;
    };
    draft: (Snapshot & { errors: string[] }) | null;
    published: Snapshot | null;
    versions: {
        version: string;
        status:
            | 'draft'
            | 'published'
            | 'archived'
            | 'pending_review'
            | 'rejected';
        published_by: string | null;
        published_at: string | null;
        created_at: string | null;
    }[];
    /** The operating system versions apps can be ticked for (docs/adr/0026). */
    osVersions: AppOsVersion[];
    /** The app's ticks and what its recipe suggests; saved at once, not with the draft. */
    systems: {
        slug: string;
        platform: string;
        suggested_ids: number[];
        os_version_ids: number[];
    };
    library: Record<string, string>;
    trials: Trial[];
    /** Active test servers, with the reason when the draft does not fit one. */
    testServers: { uuid: string; hostname: string; problem: string | null }[];
    /** Inputs of the saved draft; empty while it has errors. */
    trialInputs: AppInput[];
};

// Five tabs from describing the app to trying it (docs/adr/0018 §5); the
// YAML view opens from the right of the tab bar instead.
const tabs = [
    ['details', 'Details'],
    ['requirements', 'Requirements'],
    ['form', 'Customer form'],
    ['scripts', 'Scripts & actions'],
    ['versions', 'Try & history'],
] as const;
export type Tab = (typeof tabs)[number][0] | 'yaml';

export function useEdit(props: Readonly<Props>) {
    const page = usePage<{ errors: Record<string, string> }>();
    const { formatDateTime } = useDateTime();

    const readonly = computed(() => !props.app.editable);
    const source = (): Snapshot | null => props.draft ?? props.published;

    const definition = ref<RecipeDefinition>(
        editable((source()?.definition ?? {}) as RecipeDefinition),
    );
    const files = ref<Record<string, string>>({ ...source()?.files });
    const formatTwo = computed(() => (definition.value.format ?? 1) === 2);

    // Reload the forms from the server after a save, publish, discard or revert.
    const reset = () => {
        definition.value = editable(
            (source()?.definition ?? {}) as RecipeDefinition,
        );
        files.value = { ...source()?.files };
        yamlText.value = dump(pruned(definition.value), { lineWidth: 120 });
        yamlError.value = null;
        saved.value = current();
    };
    const tab = ref<Tab>(formatTwo.value ? 'details' : 'yaml');
    // The tab the YAML view goes back to.
    const formTab = ref<Exclude<Tab, 'yaml'>>('details');

    // YAML view: the whole definition as text, read back when leaving the tab.
    const yamlText = ref(dump(pruned(definition.value), { lineWidth: 120 }));
    const yamlError = ref<string | null>(null);

    // Unsaved edits: the YAML view's text, or the forms' definition, and the
    // files, against what was loaded or last saved.
    const current = () => ({
        yaml:
            tab.value === 'yaml'
                ? yamlText.value
                : dump(pruned(definition.value), { lineWidth: 120 }),
        files: JSON.stringify(files.value),
    });
    const saved = ref({
        yaml: yamlText.value,
        files: JSON.stringify(files.value),
    });
    const dirty = computed(() => {
        if (readonly.value) {
            return false;
        }

        const now = current();

        return now.yaml !== saved.value.yaml || now.files !== saved.value.files;
    });
    useUnsavedChanges(() => dirty.value);

    const readYaml = (): boolean => {
        try {
            const parsed = load(yamlText.value);

            if (
                parsed === null ||
                typeof parsed !== 'object' ||
                Array.isArray(parsed)
            ) {
                yamlError.value = 'recipe.yaml must be a mapping.';

                return false;
            }

            definition.value = editable(parsed as RecipeDefinition);
            yamlError.value = null;

            return true;
        } catch (error) {
            yamlError.value =
                error instanceof Error ? error.message : String(error);

            return false;
        }
    };

    const switchTab = (next: Tab) => {
        if (tab.value === 'yaml' && !readonly.value && !readYaml()) {
            return;
        }

        if (next === 'yaml') {
            yamlText.value = dump(pruned(definition.value), { lineWidth: 120 });
        } else {
            formTab.value = next;
        }

        tab.value = next;
    };

    // Files
    const fileNames = computed(() => Object.keys(files.value).sort());
    const windows = computed(
        () => definition.value.requires?.platform === 'windows',
    );
    const installScript = definition.value.lifecycle?.install?.script;
    const selectedFile = ref<string | null>(
        installScript !== undefined && fileNames.value.includes(installScript)
            ? installScript
            : (fileNames.value[0] ?? null),
    );
    const newFile = ref('');
    const fileOptions = computed(() =>
        fileNames.value.map((name) => ({ value: name, label: name })),
    );
    const uninstallOptions = computed(() => [
        { value: '', label: '—' },
        ...fileOptions.value,
    ]);

    const addFile = () => {
        const name = newFile.value.trim();

        if (name === '' || name in files.value) {
            return;
        }

        files.value = {
            ...files.value,
            [name]: name.endsWith('.ps1')
                ? '$ErrorActionPreference = \'Stop\'\nSet-StrictMode -Version 3.0\n. "$env:PROXMOTION_APP_DIR\\proxmotion.ps1"\n'
                : '#!/bin/bash\nset -euo pipefail\n# shellcheck source=/dev/null\n. "$PROXMOTION_APP_DIR/proxmotion.sh"\n',
        };
        selectedFile.value = name;
        newFile.value = '';
    };

    const removeFile = (name: string) => {
        const next = { ...files.value };
        delete next[name];
        files.value = next;
        selectedFile.value = fileNames.value[0] ?? null;
    };

    const selectedContent = computed({
        get: () =>
            selectedFile.value === null
                ? ''
                : (files.value[selectedFile.value] ??
                  props.library[selectedFile.value.replace('_lib/', '')] ??
                  ''),
        set: (value: string) => {
            if (
                selectedFile.value !== null &&
                selectedFile.value in files.value
            ) {
                files.value[selectedFile.value] = value;
            }
        },
    });

    const uninstallScript = computed({
        get: () => definition.value.lifecycle.uninstall?.script ?? '',
        set: (value: string) => {
            definition.value.lifecycle.uninstall =
                value === ''
                    ? undefined
                    : {
                          script: value,
                          timeout_minutes:
                              definition.value.lifecycle.uninstall
                                  ?.timeout_minutes ?? 5,
                      };
        },
    });

    const toggleInclude = (name: string, value: boolean | 'indeterminate') => {
        const includes = definition.value.includes ?? [];
        definition.value.includes =
            value === true
                ? [...includes, name]
                : includes.filter((existing) => existing !== name);
    };

    // Requirements: network models the panel supports so far. NAT VPS comes
    // with Phase 9; a recipe's `nat` stays as it is but is not offered here.
    const networkModels = NETWORK_MODELS.filter(
        (model) => model.value !== 'nat',
    );

    // Memory and disk presets in GB (stored in MiB).
    const memoryPresets = [0.5, 1, 2, 4, 8];
    const diskPresets = [5, 10, 20, 30, 50, 100];

    const toggleList = (
        list: string[] | undefined,
        item: string,
        value: boolean | 'indeterminate',
    ): string[] =>
        value === true
            ? [...(list ?? []), item]
            : (list ?? []).filter((existing) => existing !== item);

    // Actions
    const addAction = () => {
        definition.value.actions = [
            ...(definition.value.actions ?? []),
            {
                key: '',
                label: { en: '', tr: '' },
                script: fileNames.value[0] ?? '',
                inputs: [],
                outputs: [],
                timeout_minutes: 5,
            },
        ];
    };

    const removeAction = (position: number) => {
        definition.value.actions = (definition.value.actions ?? []).filter(
            (_, index) => index !== position,
        );
    };

    const actionFields = (action: RecipeAction, kind: 'inputs' | 'outputs') =>
        (action[kind] ??= []) as (RecipeInput | RecipeOutput)[];

    // Saving, publishing, copying
    const saving = ref(false);

    const saveDraft = () => {
        if (saving.value || readonly.value) return;
        if (tab.value === 'yaml' && !readYaml()) {
            return;
        }

        router.put(
            save(props.app.slug),
            {
                // The panel reads recipe.yaml as YAML text, like the YAML view.
                yaml: dump(pruned(definition.value), { lineWidth: 120 }),
                files: files.value,
            },
            {
                preserveScroll: true,
                onStart: () => (saving.value = true),
                onFinish: () => (saving.value = false),
                onSuccess: reset,
            },
        );
    };

    const confirmingRevert = ref(false);
    const revertToBundled = () =>
        router.post(
            revertRoute(props.app.slug),
            {},
            { preserveScroll: true, onSuccess: reset },
        );

    const confirmingDiscard = ref(false);
    const discardDraft = () =>
        router.delete(discard(props.app.slug), {
            preserveScroll: true,
            onSuccess: reset,
        });

    const publishOpen = ref(false);
    const publishForm = useForm({
        bump: 'patch' as 'patch' | 'minor' | 'major',
    });
    const bumps = [
        { value: 'patch' as const, label: 'Patch (fixes)' },
        { value: 'minor' as const, label: 'Minor (new features)' },
        { value: 'major' as const, label: 'Major (breaking changes)' },
    ];

    const submitPublish = () =>
        !readonly.value &&
        props.draft &&
        !props.draft.errors.length &&
        !publishForm.processing &&
        publishForm.submit(publishRoute(props.app.slug), {
            preserveScroll: true,
            onSuccess: () => {
                publishOpen.value = false;
                reset();
            },
        });

    const copyOpen = ref(false);
    const copyForm = useForm({ slug: '', name: '' });

    const openCopy = () => {
        copyForm.clearErrors();
        copyForm.slug = `${props.app.slug}-custom`;
        copyForm.name = `${props.app.name} (custom)`;
        copyOpen.value = true;
    };

    const submitCopy = () =>
        !copyForm.processing &&
        copyForm.submit(copyRoute(props.app.slug), {
            onSuccess: () => (copyOpen.value = false),
        });

    // Trial runs of the saved draft on test servers (docs/adr/0018 §7).
    const trialStatusLabels: Record<AppInstallationStatus, string> = {
        queued: 'Queued',
        installing: 'Installing',
        installed: 'Installed',
        failed: 'Failed',
        uninstalling: 'Uninstalling',
        uninstall_failed: 'Uninstall failed',
        upgrading: 'Upgrading',
        upgrade_failed: 'Upgrade failed',
        removed: 'Removed',
    };
    const trialStatusTone = (status: AppInstallationStatus) =>
        status === 'installed'
            ? 'success'
            : ['failed', 'uninstall_failed', 'upgrade_failed'].includes(status)
              ? 'danger'
              : ['installing', 'uninstalling', 'upgrading'].includes(status)
                ? 'progress'
                : 'neutral';

    // The saved draft was installed without errors by a trial.
    const draftTried = computed(() =>
        props.trials.some(
            (trial) => trial.current && trial.status === 'installed',
        ),
    );

    const trialOpen = ref(false);
    const trialForm = useForm<{
        server: string | null;
        inputs: Record<string, string | number | boolean>;
    }>({ server: null, inputs: {} });

    const serverOptions = computed(() =>
        props.testServers.map((server) => ({
            value: server.uuid,
            label: server.problem
                ? `${server.hostname} (${server.problem})`
                : server.hostname,
            disabled: server.problem !== null,
        })),
    );

    const defaultTrialInputs = () =>
        Object.fromEntries(
            props.trialInputs
                .filter((input) => input.default !== null)
                .map((input) => [
                    input.key,
                    input.default as string | number | boolean,
                ]),
        );

    const openTrial = () => {
        trialForm.clearErrors();
        trialForm.server =
            props.testServers.find((server) => server.problem === null)?.uuid ??
            null;
        trialForm.inputs = defaultTrialInputs();
        trialOpen.value = true;
    };

    const submitTrial = () =>
        !readonly.value &&
        props.draft &&
        !props.draft.errors.length &&
        props.testServers.some(
            (s) => s.uuid === trialForm.server && !s.problem,
        ) &&
        !trialForm.processing &&
        trialForm.submit(trialRoute(props.app.slug), {
            preserveScroll: true,
            onSuccess: () => (trialOpen.value = false),
        });

    // Follow running trials.
    const { start: startPolling, stop: stopPolling } = usePoll(
        3000,
        { only: ['trials'] },
        { autoStart: false },
    );
    const trialsBusy = computed(() =>
        props.trials.some((trial) =>
            ['queued', 'installing', 'uninstalling', 'upgrading'].includes(
                trial.status,
            ),
        ),
    );

    watch(trialsBusy, (value) => (value ? startPolling() : stopPolling()), {
        immediate: true,
    });

    // History
    const versionOptions = computed(() =>
        props.versions.map((version) => ({
            value: version.status === 'draft' ? 'draft' : version.version,
            label:
                version.status === 'draft'
                    ? `${version.version} (draft)`
                    : version.version,
        })),
    );
    const diffFrom = ref<string | null>(versionOptions.value[1]?.value ?? null);
    const diffTo = ref<string | null>(versionOptions.value[0]?.value ?? null);
    const diffText = ref<string | null>(null);

    let generation = 0;
    const diffFailed = ref(false);
    function clearDiff() {
        generation++;
        diffText.value = null;
        diffFailed.value = false;
    }
    watch([diffFrom, diffTo, () => props.app.slug], clearDiff, {
        flush: 'sync',
    });
    watch(
        () => props.app.slug,
        () => {
            trialOpen.value = false;
        },
        { flush: 'sync' },
    );
    watch(
        () => trialForm.server,
        () => {
            if (trialOpen.value) {
                trialForm.inputs = defaultTrialInputs();
                trialForm.clearErrors();
            }
        },
        { flush: 'sync' },
    );
    function clearInputs() {
        trialForm.inputs = {};
        trialForm.clearErrors();
    }
    watch(
        trialOpen,
        (value) => {
            if (!value) clearInputs();
        },
        { flush: 'sync' },
    );
    onScopeDispose(() => {
        clearDiff();
        clearInputs();
    });
    const loadDiff = async () => {
        clearDiff();
        const current = generation;
        if (diffFrom.value === null || diffTo.value === null) {
            return;
        }

        try {
            const response = await fetch(
                diffRoute.url(props.app.slug, {
                    query: { from: diffFrom.value, to: diffTo.value },
                }),
                { headers: { Accept: 'application/json' } },
            );

            if (!response.ok) throw new Error();
            const body = (await response.json()) as { diff: string };
            if (current === generation) diffText.value = body.diff;
        } catch {
            if (current === generation) diffFailed.value = true;
        }
    };

    // Zip of a version's recipe directory (docs/adr/0018 §5): 'draft' or a version number.
    const exportUrl = (version: string) =>
        exportRoute.url(props.app.slug, { query: { version } });

    // Replace the draft with an uploaded recipe zip.
    const importInput = ref<HTMLInputElement | null>(null);

    const importDraft = (event: Event) => {
        const input = event.target as HTMLInputElement;
        const archive = input.files?.item(0) ?? null;
        input.value = '';

        if (archive === null) {
            return;
        }

        // Asked in the panel's dialog; the import runs once it is confirmed.
        pendingArchive.value = archive;
    };

    const pendingArchive = ref<File | null>(null);
    const confirmingImport = computed({
        get: () => pendingArchive.value !== null,
        set: (open: boolean) => {
            if (!open) {
                pendingArchive.value = null;
            }
        },
    });
    const importing = ref(false);
    const runImport = () => {
        const archive = pendingArchive.value;

        if (archive === null || importing.value) {
            return;
        }

        importing.value = true;
        router.post(
            importDraftRoute(props.app.slug),
            { archive },
            {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: () => {
                    pendingArchive.value = null;
                    reset();
                },
                onFinish: () => {
                    importing.value = false;
                },
            },
        );
    };

    // Draft and published are deliberate states, not health: neutral, like archived.
    const statusTone = {
        draft: 'neutral',
        published: 'neutral',
        archived: 'neutral',
        pending_review: 'warning',
        rejected: 'danger',
    } as const;
    const statusLabels = {
        draft: 'Draft',
        published: 'Published',
        archived: 'Archived',
        pending_review: 'Pending review',
        rejected: 'Rejected',
    } as const;
    return {
        errors: computed(() => page.props.errors),
        removeRecipe: (finish: () => void) => {
            if (props.app.installed || props.app.source !== 'custom')
                return finish();
            router.visit(destroy(props.app.slug), {
                preserveScroll: true,
                onFinish: finish,
            });
        },
        formatDateTime,
        readonly,
        definition,
        formatTwo,
        tabs,
        tab,
        formTab,
        yamlText,
        yamlError,
        switchTab,
        fileNames,
        windows,
        selectedFile,
        newFile,
        fileOptions,
        uninstallOptions,
        addFile,
        removeFile,
        selectedContent,
        uninstallScript,
        toggleInclude,
        networkModels,
        memoryPresets,
        diskPresets,
        toggleList,
        addAction,
        removeAction,
        actionFields,
        saving,
        saveDraft,
        confirmingRevert,
        revertToBundled,
        confirmingDiscard,
        discardDraft,
        publishOpen,
        publishForm: fields(publishForm, ['bump']),
        bumps,
        submitPublish,
        copyOpen,
        copyForm: fields(copyForm, ['slug', 'name']),
        openCopy,
        submitCopy,
        trialStatusLabels,
        trialStatusTone,
        draftTried,
        trialOpen,
        trialForm: fields(trialForm, ['inputs', 'server']),
        serverOptions,
        openTrial,
        submitTrial,
        versionOptions,
        diffFrom,
        diffTo,
        diffFailed,
        diffText,
        loadDiff,
        exportUrl,
        importInput,
        importDraft,
        pendingArchive,
        confirmingImport,
        importing,
        runImport,
        statusTone,
        statusLabels,
    };
}
