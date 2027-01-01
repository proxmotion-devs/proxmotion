<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useExtensions,
    useFormatters,
    type ExtensionsProps,
} from '@proxmotion/theme-sdk';
import { computed, ref, watch } from 'vue';
import ExtensionFacts from '../../../components/admin/ExtensionFacts.vue';
import StatusBadge from '../../../components/admin/StatusBadge.vue';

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
    refresh,
    withdrawing,
    askWithdraw,
    setTrust,
} = useExtensions(props);
const { formatDateTime } = useFormatters();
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
    <section data-compass="extensions/Index" class="compass-panel grid gap-4">
        <h1>{{ $t('Extensions') }}</h1>
        <p>
            {{
                $t(
                    'Extensions read devices next to the panel, such as server hardware, a NAS or a UPS. They run apart from the panel, without its data, and send a device only the requests listed here.',
                )
            }}
        </p>

        <p v-if="refusal" role="alert" class="wrap-anywhere text-destructive">
            {{ refusal }}
        </p>

        <section
            v-if="manage && review"
            ref="reviewPanel"
            tabindex="-1"
            class="grid min-w-0 gap-3 rounded-lg border p-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
            :aria-label="$t('Review package')"
            data-test="review"
        >
            <h2
                class="flex flex-wrap items-center gap-2 font-medium wrap-anywhere"
            >
                {{ review.details.name }} {{ review.details.version }} ·
                {{ review.details.publisher }}
                <StatusBadge v-bind="trust[review.trust]" />
            </h2>
            <p class="wrap-anywhere">{{ review.details.description }}</p>
            <ul v-if="review.objections.length" role="alert">
                <li v-for="item in review.objections" :key="item.key">
                    {{ $t(item.key, item.params) }}
                </li>
            </ul>
            <p v-else-if="!review.allowed" role="alert">
                {{
                    $t(
                        'Only an Owner may install the first extension of a publisher.',
                    )
                }}
            </p>
            <p v-else-if="review.trust === 'verified'" role="alert">
                {{
                    $t(
                        'Proxmotion verified whose key this is, but did not look at this package. Installing it trusts every package of this publisher.',
                    )
                }}
            </p>
            <p v-else-if="review.trust === 'unknown'" role="alert">
                {{
                    $t(
                        'This panel has nothing from this publisher yet. The name is only what the package says: compare the key below with the one the publisher shows on its own website.',
                    )
                }}
            </p>
            <div v-if="review.changes" class="grid gap-1">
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
            </div>
            <ExtensionFacts :details="review.details" />
            <label v-if="review.expands" class="flex items-start gap-2">
                <input
                    v-model="form.expansion"
                    type="checkbox"
                    data-test="agree-expansion"
                />
                {{
                    $t(
                        'I agree to what this version may do more than the installed one.',
                    )
                }}
            </label>
            <div class="flex flex-wrap gap-2">
                <button
                    type="button"
                    :disabled="!installable"
                    data-test="install"
                    @click="install"
                >
                    {{
                        $t(
                            ['verified', 'unknown'].includes(review.trust)
                                ? 'Trust publisher and install'
                                : review.changes
                                  ? 'Update'
                                  : 'Install',
                        )
                    }}
                </button>
                <button
                    type="button"
                    :disabled="form.processing"
                    @click="clear"
                >
                    {{ $t('Cancel') }}
                </button>
            </div>
        </section>

        <section
            class="grid min-w-0 gap-3"
            :aria-label="$t('Installed extensions')"
        >
            <h2 class="font-medium">{{ $t('Installed extensions') }}</h2>
            <p v-if="extensions.length === 0" role="status">
                {{ $t('No extension is installed.') }}
            </p>
            <template v-else>
                <div v-if="extensions.length > 5" class="flex flex-wrap gap-2">
                    <input
                        v-model="search"
                        type="search"
                        class="min-w-0 flex-1 basis-44 rounded-md border px-3 py-1.5"
                        :placeholder="$t('Search')"
                        :aria-label="$t('Search')"
                    />
                    <select v-model="category" :aria-label="$t('Category')">
                        <option value="">{{ $t('All categories') }}</option>
                        <option
                            v-for="(label, value) in categories"
                            :key="value"
                            :value="value"
                        >
                            {{ $t(label) }}
                        </option>
                    </select>
                </div>
                <p v-if="rows.length === 0" role="status">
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
                                <button
                                    v-if="manage"
                                    type="button"
                                    :disabled="form.processing"
                                    data-test="update"
                                    @click="
                                        offer(extension.key, extension.update)
                                    "
                                >
                                    {{ $t('Look at it') }}
                                </button>
                            </div>
                        </div>
                        <p
                            v-if="extension.problem"
                            role="alert"
                            class="text-sm wrap-anywhere"
                            :class="
                                ['damaged', 'untrusted'].includes(
                                    extension.state,
                                )
                                    ? 'text-status-danger-text'
                                    : 'text-status-warning-text'
                            "
                        >
                            {{
                                $t(
                                    extension.problem.key,
                                    extension.problem.params,
                                )
                            }}
                        </p>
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
                                class="w-fit cursor-pointer rounded-sm text-muted-foreground outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            >
                                {{ $t('Details') }}
                            </summary>
                            <div class="mt-3 grid min-w-0 gap-2">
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
                <button
                    v-if="manage"
                    type="button"
                    :disabled="pending !== null"
                    data-test="refresh-catalog"
                    @click="refresh"
                >
                    {{ $t('Check now') }}
                </button>
            </div>
            <p
                v-if="catalog.failed"
                role="alert"
                class="text-sm text-status-warning-text"
            >
                {{
                    $t(
                        'The last download of the catalog failed. The list before it is still used.',
                    )
                }}
            </p>
            <p v-if="catalog.extensions.length === 0" role="status">
                {{ $t('The catalog has no extension yet.') }}
            </p>
            <p v-else-if="availableCatalog.length === 0" role="status">
                {{ $t('Every extension in the catalog is installed already.') }}
            </p>
            <template v-else>
                <div class="divide-y rounded-lg border">
                    <article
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
                        <button
                            v-else-if="manage"
                            type="button"
                            :disabled="form.processing"
                            @click="offer(item.key, item.version)"
                        >
                            {{ $t('Look at it') }}
                        </button>
                    </article>
                </div>
                <details v-if="installedCatalog.length" class="min-w-0 text-sm">
                    <summary
                        class="w-fit cursor-pointer rounded-sm text-muted-foreground outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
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
            class="min-w-0 rounded-lg border p-4"
            :class="refusal ? 'border-status-warning-border' : ''"
            :open="fileOpen"
            @toggle="onFileToggle"
        >
            <summary
                class="cursor-pointer rounded-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
            >
                <h2 class="inline font-medium">
                    {{ $t('Install a package from a file') }}
                </h2>
            </summary>
            <div class="mt-3 grid min-w-0 gap-3">
                <p class="text-sm text-muted-foreground">
                    {{
                        $t(
                            'Choose a signed .proxext package. Nothing is installed before you have seen what it is.',
                        )
                    }}
                </p>
                <button
                    v-if="!confirmed"
                    type="button"
                    class="justify-self-start"
                    data-test="unlock"
                    @click="confirmPassword"
                >
                    {{ $t('Confirm password to continue') }}
                </button>
                <label v-else class="grid gap-1 justify-self-start">
                    {{ $t('Choose package') }}
                    <input
                        type="file"
                        accept=".proxext,.zip"
                        :disabled="form.processing"
                        data-test="package"
                        @change="choose"
                    />
                </label>
            </div>
        </details>

        <details
            v-if="publishers.length"
            class="min-w-0 rounded-lg border p-4"
            :class="publishersAttention ? 'border-status-warning-border' : ''"
            :open="publishersOpen"
            @toggle="onPublishersToggle"
        >
            <summary
                class="cursor-pointer rounded-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
            >
                <h2 class="inline font-medium">{{ $t('Publishers') }}</h2>
                <span class="ml-1 text-sm text-muted-foreground tabular-nums">
                    ({{ publishers.length }})
                </span>
            </summary>
            <div class="mt-3 grid min-w-0 gap-3">
                <p class="text-sm text-muted-foreground">
                    {{
                        $t(
                            'Only an Owner decides whose packages may run here. Without that trust the extensions of a publisher read nothing.',
                        )
                    }}
                </p>
                <div class="divide-y rounded-lg border">
                    <article
                        v-for="publisher in publishers"
                        :key="publisher.id"
                        class="grid min-w-0 gap-2 p-4"
                        data-test="publisher"
                    >
                        <h3
                            class="flex flex-wrap items-center gap-2 font-medium wrap-anywhere"
                        >
                            {{ publisher.name }}
                            <StatusBadge v-bind="trust[publisher.trust]" />
                            <StatusBadge
                                v-if="publisher.verified"
                                v-bind="trust.verified"
                            />
                        </h3>
                        <code
                            class="text-xs wrap-anywhere text-muted-foreground"
                            >{{ publisher.fingerprint }}</code
                        >
                        <p
                            v-if="publisher.extensions.length"
                            class="wrap-anywhere"
                        >
                            {{ publisher.extensions.join(', ') }}
                        </p>
                        <template v-if="owner && publisher.trust !== 'revoked'">
                            <button
                                v-if="publisher.trust === 'withdrawn'"
                                type="button"
                                class="justify-self-start"
                                :disabled="pending !== null"
                                @click="setTrust(publisher, true)"
                            >
                                {{ $t('Trust again') }}
                            </button>
                            <div
                                v-else-if="withdrawing?.id === publisher.id"
                                class="grid gap-2"
                            >
                                <p role="alert">
                                    {{
                                        $t(
                                            'Withdraw the trust in :name? Its extensions stop reading devices at once. Devices, settings and history are kept.',
                                            { name: publisher.name },
                                        )
                                    }}
                                </p>
                                <div class="flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        @click="setTrust(publisher, false)"
                                    >
                                        {{ $t('Withdraw trust') }}
                                    </button>
                                    <button
                                        type="button"
                                        @click="withdrawing = undefined"
                                    >
                                        {{ $t('Cancel') }}
                                    </button>
                                </div>
                            </div>
                            <button
                                v-else
                                type="button"
                                class="justify-self-start"
                                :disabled="pending !== null"
                                data-test="withdraw"
                                @click="askWithdraw(publisher)"
                            >
                                {{ $t('Withdraw trust') }}
                            </button>
                        </template>
                    </article>
                </div>
            </div>
        </details>
    </section>
</template>
