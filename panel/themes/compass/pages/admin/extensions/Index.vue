<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useExtensions,
    useFormatters,
    type ExtensionsProps,
} from '@proxmotion/theme-sdk';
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

        <template v-if="manage">
            <h2>{{ $t('Install an extension') }}</h2>
            <p>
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
                    @change="choose"
                />
            </label>
            <div v-if="review" class="grid gap-3 border-t pt-4">
                <h3 class="wrap-anywhere">
                    {{ review.details.name }} {{ review.details.version }} ·
                    {{ review.details.publisher }}
                    <StatusBadge v-bind="trust[review.trust]" />
                </h3>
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
                </div>
                <ExtensionFacts :details="review.details" />
                <label v-if="review.expands" class="flex items-start gap-2">
                    <input v-model="form.expansion" type="checkbox" />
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
            </div>
        </template>

        <template v-if="catalog.enabled">
            <h2>{{ $t('Catalog') }}</h2>
            <p>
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
            <p v-if="catalog.failed" role="alert">
                {{
                    $t(
                        'The last download of the catalog failed. The list before it is still used.',
                    )
                }}
            </p>
            <button
                v-if="manage"
                type="button"
                class="justify-self-start"
                :disabled="pending !== null"
                @click="refresh"
            >
                {{ $t('Check now') }}
            </button>
            <p v-if="catalog.extensions.length === 0" role="status">
                {{ $t('The catalog has no extension yet.') }}
            </p>
            <article
                v-for="item in catalog.extensions"
                :key="item.key"
                class="grid gap-2 border-t pt-4"
                data-test="offer"
            >
                <h3 class="wrap-anywhere">
                    {{ item.name }} {{ item.version }}
                </h3>
                <p class="wrap-anywhere">
                    {{ item.publisher }} · {{ $t(categories[item.category]) }}
                </p>
                <p class="wrap-anywhere">{{ item.description }}</p>
                <p v-if="item.version === null">
                    {{ $t('Not for this version of the panel') }}
                </p>
                <p v-else-if="item.installed">
                    {{
                        $t('Version :version is installed', {
                            version: item.installed,
                        })
                    }}
                </p>
                <button
                    v-else-if="manage"
                    type="button"
                    class="justify-self-start"
                    :disabled="form.processing"
                    @click="offer(item.key, item.version)"
                >
                    {{ $t('Look at it') }}
                </button>
            </article>
        </template>

        <h2>{{ $t('Installed extensions') }}</h2>
        <p v-if="extensions.length === 0" role="status">
            {{ $t('No extension is installed.') }}
        </p>
        <template v-else>
            <div class="flex flex-wrap gap-2">
                <input
                    v-model="search"
                    type="search"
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
            <article
                v-for="extension in rows"
                :key="extension.key"
                class="grid gap-2 border-t pt-4"
            >
                <h3 class="flex flex-wrap items-center gap-2 wrap-anywhere">
                    <Link :href="screenLinks.extension(extension.key)">
                        {{ extension.name }} {{ extension.version }}
                    </Link>
                    <StatusBadge
                        :tone="states[extension.state].tone"
                        :label="states[extension.state].label"
                    />
                </h3>
                <p v-if="extension.problem" role="alert">
                    {{ $t(extension.problem.key, extension.problem.params) }}
                </p>
                <p v-if="extension.update" class="flex flex-wrap gap-2">
                    {{
                        $t('Version :version is available.', {
                            version: extension.update,
                        })
                    }}
                    <button
                        v-if="manage"
                        type="button"
                        :disabled="form.processing"
                        data-test="update"
                        @click="offer(extension.key, extension.update)"
                    >
                        {{ $t('Look at it') }}
                    </button>
                </p>
                <template v-if="extension.details">
                    <p class="wrap-anywhere">
                        {{ extension.details.publisher }} ·
                        {{ $t(categories[extension.details.category]) }}
                    </p>
                    <p class="wrap-anywhere">
                        {{ extension.details.description }}
                    </p>
                    <details>
                        <summary>{{ $t('Details') }}</summary>
                        <ExtensionFacts
                            class="mt-3"
                            :details="extension.details"
                        />
                    </details>
                </template>
                <p v-if="extension.installed_at" class="text-sm">
                    {{
                        $t('Installed :time', {
                            time: formatDateTime(extension.installed_at),
                        })
                    }}
                </p>
                <p v-if="extension.devices">
                    {{
                        $t('Devices: :count', {
                            count: String(extension.devices),
                        })
                    }}
                    <template v-if="extension.failing">
                        ·
                        {{
                            $t('not read: :count', {
                                count: String(extension.failing),
                            })
                        }}
                    </template>
                </p>
            </article>
        </template>

        <template v-if="publishers.length">
            <h2>{{ $t('Publishers') }}</h2>
            <p>
                {{
                    $t(
                        'Only an Owner decides whose packages may run here. Without that trust the extensions of a publisher read nothing.',
                    )
                }}
            </p>
            <article
                v-for="publisher in publishers"
                :key="publisher.id"
                class="grid gap-2 border-t pt-4"
                data-test="publisher"
            >
                <h3 class="flex flex-wrap items-center gap-2 wrap-anywhere">
                    {{ publisher.name }}
                    <StatusBadge v-bind="trust[publisher.trust]" />
                    <StatusBadge
                        v-if="publisher.verified"
                        v-bind="trust.verified"
                    />
                </h3>
                <code class="text-xs wrap-anywhere">{{
                    publisher.fingerprint
                }}</code>
                <p v-if="publisher.extensions.length">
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
        </template>
    </section>
</template>
