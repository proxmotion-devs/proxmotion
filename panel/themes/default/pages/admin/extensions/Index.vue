<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import {
    screenLinks,
    useExtensions,
    useFormatters,
    useLocale,
    type ExtensionsProps,
} from '@proxmotion/theme-sdk';
import { computed, ref, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import ConfirmDialog from '@/components/admin/ConfirmDialog.vue';
import ExtensionFacts from '@/components/admin/ExtensionFacts.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Extensions', href: screenLinks.extensions() }],
    },
});
const props = defineProps<ExtensionsProps>();
const {
    search,
    category,
    categories,
    states,
    rows,
    form,
    review,
    refusal,
    installable,
    confirmPassword,
    selectRole,
    saveScope,
    choose,
    install,
    clear,
    offer,
    trust,
    pending,
    busy,
    refresh,
    withdrawing,
    askWithdraw,
    setTrust,
} = useExtensions(props);
const { t } = useLocale();
const { formatDateTime } = useFormatters();
const options = computed(() => [
    { value: '', label: t('All categories') },
    ...Object.entries(categories).map(([value, label]) => ({
        value,
        label: t(label),
    })),
]);
const availableCatalog = computed(() =>
    props.catalog.extensions.filter((item) => !item.installed),
);
const installedCatalog = computed(() =>
    props.catalog.extensions.filter(
        (item): item is typeof item & { installed: string } =>
            Boolean(item.installed),
    ),
);
const publishersAttention = computed(() =>
    props.publishers.some(({ trust: state }) =>
        ['withdrawn', 'revoked'].includes(state),
    ),
);
const fileOpen = ref(Boolean(refusal.value));
const publishersOpen = ref(publishersAttention.value);
const reviewPanel = ref<HTMLElement | null>(null);

watch(refusal, (value) => {
    if (value) fileOpen.value = true;
});
watch(publishersAttention, (value) => {
    if (value) publishersOpen.value = true;
});
watch(
    review,
    (value) => {
        if (value) {
            reviewPanel.value?.scrollIntoView?.({ block: 'start' });
            reviewPanel.value?.focus({ preventScroll: true });
        }
    },
    { flush: 'post' },
);

const onFileToggle = (event: Event) => {
    fileOpen.value = (event.target as HTMLDetailsElement).open;
};
const onPublishersToggle = (event: Event) => {
    publishersOpen.value = (event.target as HTMLDetailsElement).open;
};
</script>

<template>
    <Head :title="$t('Extensions')" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Extensions"
            description="Extensions read devices next to the panel, such as server hardware, a NAS or a UPS. They run apart from the panel, without its data, and send a device only the requests listed here."
        />

        <Notice v-if="refusal" tone="danger" role="alert">
            {{ refusal }}
        </Notice>

        <section
            v-if="manage && review"
            ref="reviewPanel"
            tabindex="-1"
            class="grid min-w-0 gap-4 rounded-lg border p-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
            :aria-label="$t('Review package')"
            data-test="review"
        >
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="font-medium wrap-anywhere">
                        {{ review.details.name }}
                        {{ review.details.version }}
                    </h2>
                    <StatusBadge v-bind="trust[review.trust]" />
                </div>
                <p class="text-sm wrap-anywhere text-muted-foreground">
                    {{ review.details.publisher }} ·
                    {{ $t(categories[review.details.category]) }}
                </p>
                <p class="mt-2 text-sm wrap-anywhere">
                    {{ review.details.description }}
                </p>
            </div>
            <Notice v-if="review.objections.length" tone="danger">
                <ul class="grid gap-1">
                    <li v-for="item in review.objections" :key="item.key">
                        {{ $t(item.key, item.params) }}
                    </li>
                </ul>
            </Notice>
            <Notice v-else-if="!review.allowed" tone="danger">
                {{
                    $t(
                        'Only an Owner may install the first extension of a publisher.',
                    )
                }}
            </Notice>
            <Notice v-else-if="review.trust === 'verified'">
                {{
                    $t(
                        'Proxmotion verified whose key this is, but did not look at this package. Installing it trusts every package of this publisher.',
                    )
                }}
            </Notice>
            <Notice v-else-if="review.trust === 'unknown'">
                {{
                    $t(
                        'This panel has nothing from this publisher yet. The name is only what the package says: compare the key below with the one the publisher shows on its own website.',
                    )
                }}
            </Notice>
            <Notice v-if="review.changes">
                <p>
                    {{
                        $t(
                            'It replaces version :version. The devices, their settings and their history are kept.',
                            { version: review.changes.from },
                        )
                    }}
                </p>
                <p v-if="review.changes.connection">
                    {{
                        $t(
                            'It connects or signs in to the devices in another way. Before: :from. Now: :to.',
                            review.changes.connection,
                        )
                    }}
                </p>
                <p v-if="review.changes.unencrypted">
                    {{
                        $t(
                            'It uses no encryption. The saved sign-ins are deleted and the devices are not read until you enter them again.',
                        )
                    }}
                </p>
                <template v-if="review.changes.requests.length">
                    <p>{{ $t('New requests it may send:') }}</p>
                    <ul>
                        <li
                            v-for="request in review.changes.requests"
                            :key="request"
                            class="wrap-anywhere"
                        >
                            <code class="text-xs">{{ request }}</code>
                        </li>
                    </ul>
                </template>
                <template v-if="review.changes.permissions?.length">
                    <p>
                        {{ $t('What it may read from the panel now as well:') }}
                    </p>
                    <ul>
                        <li
                            v-for="item in review.changes.permissions"
                            :key="item"
                        >
                            {{ $t(item) }}
                        </li>
                    </ul>
                </template>
            </Notice>
            <ExtensionFacts :details="review.details" />
            <label v-if="review.expands" class="flex items-start gap-2 text-sm">
                <Checkbox
                    v-model="form.expansion"
                    data-test="agree-expansion"
                />
                {{
                    $t(
                        'I agree to what this version may do more than the installed one.',
                    )
                }}
            </label>
            <div class="flex flex-wrap gap-2">
                <Button
                    type="button"
                    :disabled="!installable"
                    data-test="install"
                    @click="install"
                >
                    <Spinner v-if="form.processing" />
                    {{
                        $t(
                            ['verified', 'unknown'].includes(review.trust)
                                ? 'Trust publisher and install'
                                : review.changes
                                  ? 'Update'
                                  : 'Install',
                        )
                    }}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="form.processing"
                    @click="clear"
                >
                    {{ $t('Cancel') }}
                </Button>
            </div>
        </section>

        <section
            class="grid min-w-0 gap-3"
            :aria-label="$t('Installed extensions')"
        >
            <h2 class="font-medium">{{ $t('Installed extensions') }}</h2>
            <p
                v-if="extensions.length === 0"
                role="status"
                class="rounded-lg border p-4 text-sm text-muted-foreground"
            >
                {{ $t('No extension is installed.') }}
            </p>
            <template v-else>
                <div v-if="extensions.length > 5" class="flex flex-wrap gap-2">
                    <Input
                        v-model="search"
                        type="search"
                        class="w-full sm:max-w-xs"
                        :placeholder="$t('Search')"
                        :aria-label="$t('Search')"
                    />
                    <NativeSelect
                        v-model="category"
                        class="w-full sm:w-auto"
                        :options="options"
                        :aria-label="$t('Category')"
                    />
                </div>
                <p v-if="rows.length === 0" role="status" class="text-sm">
                    {{ $t('No extension matches.') }}
                </p>
                <ul v-else class="divide-y rounded-lg border">
                    <li
                        v-for="extension in rows"
                        :key="extension.key"
                        class="grid min-w-0 gap-2 px-4 py-3"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2"
                        >
                            <div
                                class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1"
                            >
                                <h3 class="font-medium wrap-anywhere">
                                    <Link
                                        :href="
                                            screenLinks.extension(extension.key)
                                        "
                                        class="rounded-sm underline-offset-4 outline-none hover:underline focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                    >
                                        {{ extension.name }}
                                        {{ extension.version }}
                                    </Link>
                                </h3>
                                <StatusBadge
                                    :tone="states[extension.state].tone"
                                    :label="states[extension.state].label"
                                />
                                <span
                                    class="text-sm text-muted-foreground tabular-nums"
                                >
                                    {{
                                        $t('Devices: :count', {
                                            count: String(extension.devices),
                                        })
                                    }}
                                    <span
                                        v-if="extension.failing"
                                        class="text-status-danger-text"
                                    >
                                        ·
                                        {{
                                            $t('not read: :count', {
                                                count: String(
                                                    extension.failing,
                                                ),
                                            })
                                        }}
                                    </span>
                                </span>
                            </div>
                            <Link
                                class="rounded-md border px-3 py-2 text-sm font-medium hover:bg-muted disabled:opacity-50"
                                :href="screenLinks.extension(extension.key)"
                                >{{ $t('Open extension')
                                }}<span class="sr-only">
                                    {{ extension.name }}</span
                                ></Link
                            >
                            <div
                                v-if="extension.update"
                                class="flex flex-wrap items-center gap-2 text-sm"
                            >
                                <span class="text-muted-foreground">
                                    {{
                                        $t('Version :version is available.', {
                                            version: extension.update,
                                        })
                                    }}
                                </span>
                                <Button
                                    v-if="manage"
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    :disabled="form.processing"
                                    data-test="update"
                                    @click="
                                        offer(extension.key, extension.update)
                                    "
                                >
                                    <Spinner
                                        v-if="
                                            form.processing &&
                                            form.listed ===
                                                `${extension.key}@${extension.update}`
                                        "
                                    />
                                    {{ $t('Look at it') }}
                                </Button>
                            </div>
                        </div>
                        <Notice
                            v-if="extension.problem"
                            :tone="
                                ['damaged', 'untrusted'].includes(
                                    extension.state,
                                )
                                    ? 'danger'
                                    : 'warning'
                            "
                        >
                            {{
                                $t(
                                    extension.problem.key,
                                    extension.problem.params,
                                )
                            }}
                        </Notice>
                        <details
                            v-if="owner && moduleAccess && extension.automation"
                            class="min-w-0 text-sm"
                        >
                            <summary class="cursor-pointer font-medium">
                                {{ $t('Module access') }}
                            </summary>
                            <form
                                class="mt-3 grid gap-3"
                                @submit.prevent="
                                    saveScope(extension.key, $event)
                                "
                            >
                                <template v-if="extension.automation">
                                    <label
                                        v-if="extension.automation.onConfigure"
                                        ><input
                                            type="checkbox"
                                            name="configure"
                                        />
                                        {{
                                            $t(
                                                'Queue this setup route once after saving',
                                            )
                                        }}
                                        ({{
                                            extension.automation.onConfigure
                                        }})</label
                                    >
                                    <label
                                        ><input
                                            type="checkbox"
                                            name="restrict"
                                            :checked="
                                                extension.automation.roles !=
                                                null
                                            "
                                        />
                                        {{
                                            $t(
                                                'Only selected roles may use this module, including Owners',
                                            )
                                        }}</label
                                    >
                                    <label
                                        v-for="role in moduleAccess.roles"
                                        :key="role.id"
                                        ><input
                                            type="checkbox"
                                            name="roles"
                                            @change="selectRole"
                                            :value="role.id"
                                            :checked="
                                                extension.automation.roles?.includes(
                                                    role.id,
                                                )
                                            "
                                        />
                                        {{ role.name }}</label
                                    >
                                    <label
                                        v-if="
                                            extension.automation.reports?.length
                                        "
                                        ><input
                                            type="checkbox"
                                            name="billing"
                                            :checked="
                                                extension.automation.billing
                                            "
                                        />
                                        {{
                                            $t(
                                                'Allow billing reports for this version on selected nodes',
                                            )
                                        }}
                                        ({{
                                            extension.automation.reports.join(
                                                ', ',
                                            )
                                        }})</label
                                    >
                                    <input
                                        type="hidden"
                                        name="digest"
                                        :value="extension.automation.digest"
                                    />
                                    <p
                                        v-if="
                                            extension.automation.schedule ||
                                            extension.automation.feeds.length
                                        "
                                        class="text-muted-foreground"
                                    >
                                        {{
                                            $t(
                                                'Saving applies to this version. Updates reset feed and schedule approvals.',
                                            )
                                        }}
                                    </p>
                                    <label
                                        v-if="extension.automation.schedule"
                                        class="flex items-center gap-2"
                                    >
                                        <input
                                            type="checkbox"
                                            name="schedule"
                                            :checked="
                                                extension.automation.enabled
                                            "
                                        />
                                        {{
                                            $t(
                                                'Run :route hourly under my account',
                                                {
                                                    route: extension.automation
                                                        .schedule,
                                                },
                                            )
                                        }}
                                    </label>
                                    <label
                                        v-for="url in extension.automation
                                            .feeds"
                                        :key="url"
                                        class="flex items-center gap-2 break-all"
                                    >
                                        <input
                                            type="checkbox"
                                            name="feeds"
                                            :value="url"
                                            :checked="
                                                extension.automation.allowed.includes(
                                                    url,
                                                )
                                            "
                                        />
                                        {{ $t('Read JSON from :url', { url }) }}
                                    </label>
                                </template>
                                <p class="text-muted-foreground">
                                    {{
                                        $t(
                                            'Only selected nodes and their servers are visible. An empty selection blocks inventory access, even for Owners.',
                                        )
                                    }}
                                </p>
                                <div
                                    class="grid max-h-56 gap-2 overflow-y-auto"
                                    :key="
                                        JSON.stringify(
                                            moduleAccess.selected[
                                                extension.key
                                            ],
                                        )
                                    "
                                >
                                    <label
                                        v-for="node in moduleAccess.nodes"
                                        :key="node.id"
                                        class="flex items-center gap-2"
                                    >
                                        <input
                                            type="checkbox"
                                            name="nodes"
                                            :checked="
                                                moduleAccess.selected[
                                                    extension.key
                                                ]?.includes(node.id)
                                            "
                                            :value="node.id"
                                        />
                                        {{ node.name }}
                                    </label>
                                </div>
                                <button
                                    type="submit"
                                    class="w-fit rounded-md border px-3 py-2 font-medium"
                                    :disabled="pending !== null"
                                >
                                    {{ $t('Save module access') }}
                                </button>
                            </form>
                        </details>
                        <details
                            v-if="extension.details || extension.installed_at"
                            class="min-w-0 text-sm"
                        >
                            <summary
                                class="w-fit cursor-pointer rounded-sm text-muted-foreground outline-none hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            >
                                {{ $t('Details') }}
                            </summary>
                            <div class="mt-3 grid min-w-0 gap-3">
                                <template v-if="extension.details">
                                    <p
                                        class="wrap-anywhere text-muted-foreground"
                                    >
                                        {{ extension.details.publisher }} ·
                                        {{
                                            $t(
                                                categories[
                                                    extension.details.category
                                                ],
                                            )
                                        }}
                                    </p>
                                    <p class="wrap-anywhere">
                                        {{ extension.details.description }}
                                    </p>
                                    <ExtensionFacts
                                        :details="extension.details"
                                    />
                                </template>
                                <p
                                    v-if="extension.installed_at"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{
                                        extension.installed_by
                                            ? $t('Installed :time by :name', {
                                                  time: formatDateTime(
                                                      extension.installed_at,
                                                  ),
                                                  name: extension.installed_by,
                                              })
                                            : $t('Installed :time', {
                                                  time: formatDateTime(
                                                      extension.installed_at,
                                                  ),
                                              })
                                    }}
                                </p>
                            </div>
                        </details>
                    </li>
                </ul>
            </template>
        </section>

        <section
            v-if="catalog.enabled"
            class="grid min-w-0 gap-3"
            :aria-label="$t('Catalog')"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <h2 class="font-medium">{{ $t('Catalog') }}</h2>
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t(
                                'Extensions whose packages Proxmotion looked at and approved.',
                            )
                        }}
                        <template v-if="catalog.checked_at">
                            {{
                                $t('Checked :time', {
                                    time: formatDateTime(catalog.checked_at),
                                })
                            }}
                        </template>
                    </p>
                </div>
                <Button
                    v-if="manage"
                    type="button"
                    variant="outline"
                    :disabled="pending !== null"
                    data-test="refresh-catalog"
                    @click="refresh"
                >
                    <Spinner v-if="busy('catalog')" />
                    {{ $t('Check now') }}
                </Button>
            </div>
            <Notice v-if="catalog.failed" tone="warning">
                {{
                    $t(
                        'The last download of the catalog failed. The list before it is still used.',
                    )
                }}
            </Notice>
            <p
                v-if="catalog.extensions.length === 0"
                role="status"
                class="rounded-lg border p-4 text-sm text-muted-foreground"
            >
                {{ $t('The catalog has no extension yet.') }}
            </p>
            <p
                v-else-if="availableCatalog.length === 0"
                role="status"
                class="rounded-lg border p-4 text-sm text-muted-foreground"
            >
                {{ $t('Every extension in the catalog is installed already.') }}
            </p>
            <template v-else>
                <ul class="divide-y rounded-lg border">
                    <li
                        v-for="item in availableCatalog"
                        :key="item.key"
                        class="flex flex-wrap items-start justify-between gap-3 p-4"
                        data-test="offer"
                    >
                        <div class="min-w-0 flex-1 basis-48">
                            <h3 class="font-medium wrap-anywhere">
                                {{ item.name }} {{ item.version }}
                            </h3>
                            <p
                                class="text-sm wrap-anywhere text-muted-foreground"
                            >
                                {{ item.publisher }} ·
                                {{ $t(categories[item.category]) }}
                            </p>
                            <p class="mt-1 text-sm wrap-anywhere">
                                {{ item.description }}
                            </p>
                        </div>
                        <p
                            v-if="item.version === null"
                            class="text-sm text-muted-foreground"
                        >
                            {{ $t('Not for this version of the panel') }}
                        </p>
                        <Button
                            v-else-if="manage"
                            type="button"
                            variant="outline"
                            :disabled="form.processing"
                            @click="offer(item.key, item.version)"
                        >
                            <Spinner
                                v-if="
                                    form.processing &&
                                    form.listed ===
                                        `${item.key}@${item.version}`
                                "
                            />
                            {{ $t('Look at it') }}
                        </Button>
                    </li>
                </ul>
                <details v-if="installedCatalog.length" class="min-w-0 text-sm">
                    <summary
                        class="w-fit cursor-pointer rounded-sm text-muted-foreground outline-none hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    >
                        {{
                            $t('Installed already (:count)', {
                                count: String(installedCatalog.length),
                            })
                        }}
                    </summary>
                    <ul class="mt-2 divide-y rounded-lg border">
                        <li
                            v-for="item in installedCatalog"
                            :key="item.key"
                            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-2.5"
                        >
                            <span class="min-w-0 font-medium wrap-anywhere">
                                {{ item.name }}
                            </span>
                            <span class="text-muted-foreground">
                                {{
                                    $t('Version :version is installed', {
                                        version: item.installed,
                                    })
                                }}
                            </span>
                        </li>
                    </ul>
                </details>
            </template>
        </section>

        <details
            v-if="manage"
            class="group min-w-0 rounded-lg border p-4"
            :class="refusal ? 'border-status-warning-border' : ''"
            :open="fileOpen"
            @toggle="onFileToggle"
        >
            <summary
                class="flex cursor-pointer list-none items-center justify-between gap-3 rounded-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 [&::-webkit-details-marker]:hidden"
            >
                <h2 class="font-medium">
                    {{ $t('Install a package from a file') }}
                </h2>
                <ChevronDown
                    class="size-4 shrink-0 text-muted-foreground transition-transform group-open:rotate-180"
                    aria-hidden="true"
                />
            </summary>
            <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                <p
                    class="min-w-0 flex-1 basis-56 text-sm text-muted-foreground"
                >
                    {{
                        $t(
                            'Choose a signed .proxext package. Nothing is installed before you have seen what it is.',
                        )
                    }}
                </p>
                <Button
                    v-if="!confirmed"
                    type="button"
                    data-test="unlock"
                    @click="confirmPassword"
                >
                    {{ $t('Confirm password to continue') }}
                </Button>
                <Button v-else as-child :disabled="form.processing">
                    <label class="cursor-pointer">
                        <Spinner v-if="form.processing" />
                        {{ $t('Choose package') }}
                        <input
                            type="file"
                            accept=".proxext,.zip"
                            class="sr-only"
                            :disabled="form.processing"
                            data-test="package"
                            @change="choose"
                        />
                    </label>
                </Button>
            </div>
        </details>

        <details
            v-if="publishers.length"
            class="group min-w-0 rounded-lg border p-4"
            :class="publishersAttention ? 'border-status-warning-border' : ''"
            :open="publishersOpen"
            @toggle="onPublishersToggle"
        >
            <summary
                class="flex cursor-pointer list-none items-center justify-between gap-3 rounded-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 [&::-webkit-details-marker]:hidden"
            >
                <div class="flex min-w-0 flex-wrap items-center gap-2">
                    <h2 class="font-medium">{{ $t('Publishers') }}</h2>
                    <span class="text-sm text-muted-foreground tabular-nums">
                        ({{ publishers.length }})
                    </span>
                </div>
                <ChevronDown
                    class="size-4 shrink-0 text-muted-foreground transition-transform group-open:rotate-180"
                    aria-hidden="true"
                />
            </summary>
            <div class="mt-3 grid min-w-0 gap-3">
                <p class="text-sm text-muted-foreground">
                    {{
                        $t(
                            'Only an Owner decides whose packages may run here. Without that trust the extensions of a publisher read nothing.',
                        )
                    }}
                </p>
                <ul class="divide-y rounded-lg border">
                    <li
                        v-for="publisher in publishers"
                        :key="publisher.id"
                        class="flex flex-wrap items-start justify-between gap-3 p-4"
                        data-test="publisher"
                    >
                        <div class="min-w-0 flex-1 basis-48 text-sm">
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="font-medium wrap-anywhere">
                                    {{ publisher.name }}
                                </h3>
                                <StatusBadge v-bind="trust[publisher.trust]" />
                                <StatusBadge
                                    v-if="publisher.verified"
                                    v-bind="trust.verified"
                                />
                            </div>
                            <code
                                class="block text-xs wrap-anywhere text-muted-foreground"
                                >{{ publisher.fingerprint }}</code
                            >
                            <p
                                v-if="publisher.extensions.length"
                                class="wrap-anywhere"
                            >
                                {{ publisher.extensions.join(', ') }}
                            </p>
                        </div>
                        <template v-if="owner && publisher.trust !== 'revoked'">
                            <Button
                                v-if="publisher.trust === 'withdrawn'"
                                type="button"
                                variant="outline"
                                :disabled="pending !== null"
                                @click="setTrust(publisher, true)"
                            >
                                <Spinner
                                    v-if="busy(`publisher-${publisher.id}`)"
                                />
                                {{ $t('Trust again') }}
                            </Button>
                            <Button
                                v-else
                                type="button"
                                variant="outline"
                                class="text-destructive hover:text-destructive"
                                :disabled="pending !== null"
                                data-test="withdraw"
                                @click="askWithdraw(publisher)"
                            >
                                <Spinner
                                    v-if="busy(`publisher-${publisher.id}`)"
                                />
                                {{ $t('Withdraw trust') }}
                            </Button>
                        </template>
                    </li>
                </ul>
            </div>
        </details>

        <ConfirmDialog
            v-if="withdrawing"
            :open="true"
            title="Withdraw trust"
            :description="
                $t(
                    'Withdraw the trust in :name? Its extensions stop reading devices at once. Devices, settings and history are kept.',
                    { name: withdrawing.name },
                )
            "
            confirm-label="Withdraw trust"
            destructive
            @update:open="withdrawing = undefined"
            @confirm="setTrust(withdrawing, false)"
        />
    </div>
</template>
