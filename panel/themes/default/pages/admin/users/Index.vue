<script setup lang="ts">
import SearchFocus from '@/components/admin/SearchFocus.vue';
import { Head } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { Copy, KeyRound, Pencil, Plus, Trash2 } from '@lucide/vue';
import AdminTabs from '@/components/admin/AdminTabs.vue';
import ConfirmDialog from '@/components/admin/ConfirmDialog.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';

import {
    groupPermissions,
    screenLinks,
    useAccessEditor,
    useAccountActions,
    useAdministrators,
    useFormatters,
    useRoleEditor,
    type AdministratorsProps as Props,
    type PermissionOverride,
    type ScopeEffect,
    type ScopeType,
} from '@proxmotion/theme-sdk';
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Administrators', href: screenLinks.administrators() },
        ],
    },
});

const props = defineProps<Props>();
const { dialogOpen, form, openForm, submit } = useAdministrators();
const access = useAccessEditor(() => props.scopeTree ?? []);
const accounts = useAccountActions();
const roleEditor = useRoleEditor();
const { formatDateTime } = useFormatters();

const tab = ref<'users' | 'roles'>('users');
const tabs = [
    { value: 'users', label: 'Administrators' },
    { value: 'roles', label: 'Roles' },
];

const groups = computed(() => groupPermissions(props.permissions ?? []));
const roleOptions = computed(() => [
    { value: '', label: trans('No role') },
    ...(props.roles ?? []).map((role) => ({
        value: role.uuid,
        label: role.name,
        disabled: !role.assignable && role.uuid !== access.editing.value?.role,
    })),
]);
const overrideOptions = [
    { value: 'role', label: trans('From the role') },
    { value: 'allow', label: trans('Allow') },
    { value: 'deny', label: trans('Deny') },
];

const scopeOptions = [
    { value: 'none', label: trans('Not chosen') },
    { value: 'include', label: trans('Include') },
    { value: 'exclude', label: trans('Exclude') },
];
const scopeSearch = ref('');
const matches = (name: string) =>
    name.toLowerCase().includes(scopeSearch.value.trim().toLowerCase());
// A location or cluster stays listed while it or something under it matches.
const scopeTree = computed(() =>
    (props.scopeTree ?? [])
        .map((location) => ({
            ...location,
            clusters: location.clusters
                .map((cluster) => ({
                    ...cluster,
                    nodes:
                        matches(cluster.name) || matches(location.name)
                            ? cluster.nodes
                            : cluster.nodes.filter((node) =>
                                  matches(node.name),
                              ),
                }))
                .filter(
                    (cluster) =>
                        matches(location.name) ||
                        matches(cluster.name) ||
                        cluster.nodes.length > 0,
                ),
        }))
        .filter(
            (location) =>
                matches(location.name) || location.clusters.length > 0,
        ),
);
const setScope = (type: ScopeType, id: number, value: string | null) =>
    access.setScope(type, id, (value ?? 'none') as ScopeEffect | 'none');

const accessRole = computed({
    get: () => access.form.role ?? '',
    set: (value: string) => (access.form.role = value === '' ? null : value),
});

const deleteOpen = computed({
    get: () => roleEditor.deleting.value !== null,
    set: (value: boolean) => {
        if (!value) roleEditor.deleting.value = null;
    },
});

const confirmText = computed(() => {
    const current = accounts.confirming.value;
    if (!current) return { title: '', description: '', label: '' };
    const name = current.user.name;
    return {
        disable: {
            title: 'Disable administrator',
            description: trans(
                ':name can no longer sign in, and every open session ends.',
                { name },
            ),
            label: 'Disable',
        },
        'two-factor': {
            title: 'Reset two-factor authentication',
            description: trans(
                ':name has to set up two-factor authentication again at the next sign-in. Every open session ends.',
                { name },
            ),
            label: 'Reset',
        },
        sessions: {
            title: 'End all sessions',
            description: trans(
                'Every browser where :name is signed in is signed out.',
                { name },
            ),
            label: 'End sessions',
        },
    }[current.kind];
});
</script>

<template>
    <SearchFocus />
    <Head title="Administrators" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Administrators"
                description="Staff accounts of the panel, their roles and their permissions. Customers use your billing system."
            />
            <Button v-if="tab === 'users' && canManage" @click="openForm">
                <Plus class="h-4 w-4" />
                {{ $t('Add administrator') }}
            </Button>
            <Button
                v-if="tab === 'roles' && canManageRoles"
                data-test="new-role"
                @click="roleEditor.start(null)"
            >
                <Plus class="h-4 w-4" />
                {{ $t('New role') }}
            </Button>
        </div>

        <div class="border-b">
            <AdminTabs
                :tabs="tabs"
                :model-value="tab"
                label="Administrators sections"
                id-prefix="administrators-tab"
                panel-id="administrators-panel"
                @select="(value) => (tab = value as 'users' | 'roles')"
            />
        </div>

        <div
            id="administrators-panel"
            role="tabpanel"
            :aria-labelledby="`administrators-tab-${tab}`"
        >
            <div
                v-if="tab === 'users'"
                class="overflow-x-auto rounded-xl border"
            >
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Name') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Role') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('State') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Two-factor authentication') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Last sign-in') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Created') }}
                            </th>
                            <th v-if="canManage" class="px-4 py-3">
                                <span class="sr-only">{{ $t('Actions') }}</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="user in users"
                            :key="user.uuid"
                            :data-search-key="user.uuid"
                            class="border-t align-top"
                        >
                            <td class="px-4 py-3">
                                <div class="font-medium">
                                    {{ user.name }}
                                    <span
                                        v-if="user.is_self"
                                        class="text-xs font-normal text-muted-foreground"
                                    >
                                        ({{ $t('you') }})
                                    </span>
                                </div>
                                <div class="text-muted-foreground">
                                    {{ user.email }}
                                </div>
                            </td>
                            <td class="px-4 py-3">
                                <div>{{ user.role_name ?? $t('No role') }}</div>
                                <div
                                    v-if="user.allow.length || user.deny.length"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{
                                        $t('+:allow allowed, −:deny denied', {
                                            allow: String(user.allow.length),
                                            deny: String(user.deny.length),
                                        })
                                    }}
                                </div>
                                <div
                                    v-if="!user.is_owner && !user.scope_all"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{ $t('Limited infrastructure scope') }}
                                </div>
                            </td>
                            <td class="px-4 py-3">
                                <StatusBadge
                                    :tone="user.disabled ? 'danger' : 'success'"
                                    :label="
                                        user.disabled ? 'Disabled' : 'Active'
                                    "
                                />
                            </td>
                            <td class="px-4 py-3">
                                <StatusBadge
                                    :tone="
                                        user.two_factor ? 'success' : 'warning'
                                    "
                                    :label="
                                        user.two_factor
                                            ? 'Enabled'
                                            : 'Not set up'
                                    "
                                />
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <template v-if="user.last_login_at">
                                    <div>
                                        {{ formatDateTime(user.last_login_at) }}
                                    </div>
                                    <div
                                        class="font-mono text-xs text-muted-foreground"
                                    >
                                        {{ user.last_login_ip }}
                                    </div>
                                </template>
                                <span v-else class="text-muted-foreground">{{
                                    $t('Never')
                                }}</span>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <div v-if="user.created_at">
                                    {{ formatDateTime(user.created_at) }}
                                </div>
                                <div
                                    v-if="user.created_by"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{
                                        $t('by :name', {
                                            name: user.created_by,
                                        })
                                    }}
                                </div>
                            </td>
                            <td v-if="canManage" class="px-4 py-3">
                                <div
                                    v-if="user.editable"
                                    class="flex flex-wrap justify-end gap-1"
                                >
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        data-test="edit-access"
                                        @click="access.edit(user)"
                                    >
                                        <Pencil class="h-3.5 w-3.5" />
                                        {{ $t('Access') }}
                                    </Button>
                                    <Button
                                        v-if="user.disabled"
                                        size="sm"
                                        variant="outline"
                                        :disabled="
                                            accounts.pending.value !== null
                                        "
                                        @click="accounts.enable(user)"
                                    >
                                        <Spinner
                                            v-if="
                                                accounts.pending.value ===
                                                `enable:${user.uuid}`
                                            "
                                        />
                                        {{ $t('Enable') }}
                                    </Button>
                                    <Button
                                        v-else
                                        size="sm"
                                        variant="outline"
                                        :disabled="
                                            accounts.pending.value !== null
                                        "
                                        @click="accounts.ask(user, 'disable')"
                                    >
                                        {{ $t('Disable') }}
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        :disabled="
                                            accounts.pending.value !== null
                                        "
                                        @click="
                                            accounts.ask(user, 'two-factor')
                                        "
                                    >
                                        <KeyRound class="h-3.5 w-3.5" />
                                        {{ $t('Reset 2FA') }}
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        :disabled="
                                            accounts.pending.value !== null
                                        "
                                        @click="accounts.ask(user, 'sessions')"
                                    >
                                        {{ $t('End sessions') }}
                                    </Button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-else class="grid gap-3">
                <div
                    v-for="role in roles ?? []"
                    :key="role.uuid"
                    class="flex flex-wrap items-start justify-between gap-3 rounded-xl border p-4"
                >
                    <div class="min-w-0">
                        <div
                            class="flex flex-wrap items-center gap-2 font-medium"
                        >
                            {{ role.name }}
                            <StatusBadge
                                v-if="role.is_owner"
                                tone="neutral"
                                label="Every permission"
                            />
                            <StatusBadge
                                v-else-if="role.is_system"
                                tone="neutral"
                                label="Built in"
                            />
                        </div>
                        <p
                            v-if="role.description"
                            class="text-sm text-muted-foreground"
                        >
                            {{ role.description }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{
                                $t(
                                    ':permissions permissions, :users administrators',
                                    {
                                        permissions: String(
                                            role.permissions.length,
                                        ),
                                        users: String(role.users_count),
                                    },
                                )
                            }}
                        </p>
                    </div>
                    <div
                        v-if="canManageRoles && !role.is_owner"
                        class="flex flex-wrap gap-1"
                    >
                        <Button
                            size="sm"
                            variant="outline"
                            data-test="edit-role"
                            @click="roleEditor.start(role)"
                        >
                            <Pencil class="h-3.5 w-3.5" />
                            {{ $t('Edit') }}
                        </Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            @click="roleEditor.start(role, true)"
                        >
                            <Copy class="h-3.5 w-3.5" />
                            {{ $t('Copy') }}
                        </Button>
                        <Button
                            v-if="role.users_count === 0"
                            size="sm"
                            variant="ghost"
                            data-test="delete-role"
                            @click="roleEditor.deleting.value = role"
                        >
                            <Trash2 class="h-3.5 w-3.5" />
                            {{ $t('Delete') }}
                        </Button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <FormDialog
        v-model:open="dialogOpen"
        title="Add administrator"
        :processing="form.processing"
        @submit="submit"
    >
        <FormField label="Name" for="name" :error="form.errors.name">
            <Input id="name" v-model="form.name" required autocomplete="off" />
        </FormField>
        <FormField label="Email address" for="email" :error="form.errors.email">
            <Input
                id="email"
                v-model="form.email"
                type="email"
                required
                autocomplete="off"
            />
        </FormField>
        <FormField
            label="Password"
            for="password"
            :error="form.errors.password"
            hint="They must set up two-factor authentication when they first sign in. They start without a role and see nothing until you give them access."
        >
            <Input
                id="password"
                v-model="form.password"
                type="password"
                required
                autocomplete="new-password"
            />
        </FormField>
    </FormDialog>

    <FormDialog
        v-model:open="access.open.value"
        title="Access"
        :description="access.editing.value?.name"
        :processing="access.form.processing"
        wide
        @submit="access.submit"
    >
        <FormField
            label="Role"
            for="access-role"
            :error="access.form.errors.role"
        >
            <NativeSelect
                id="access-role"
                v-model="accessRole"
                :options="roleOptions"
            />
        </FormField>
        <label class="flex items-start gap-2 text-sm">
            <Checkbox
                :model-value="access.form.scope_all"
                @update:model-value="access.form.scope_all = $event === true"
            />
            <span>
                {{ $t('Sees all infrastructure') }}
                <span class="block text-xs text-muted-foreground">{{
                    $t(
                        'Permissions marked global (settings, catalogue, billing, administrators) take effect only with this.',
                    )
                }}</span>
            </span>
        </label>
        <section
            v-if="!access.form.scope_all"
            class="grid gap-3 rounded-md border p-3"
            :aria-label="$t('Infrastructure scope')"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-sm font-medium">
                    {{ $t('Infrastructure scope') }}
                </h3>
                <div class="flex flex-wrap gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="access.includeAll"
                    >
                        {{ $t('Include all locations') }}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="access.clearScope"
                    >
                        {{ $t('Clear') }}
                    </Button>
                </div>
            </div>
            <p class="text-xs text-muted-foreground">
                {{
                    $t(
                        'Include a location or cluster to cover what is added to it later too. An exclusion always wins. Records outside the scope look like missing ones.',
                    )
                }}
            </p>
            <Input
                v-model="scopeSearch"
                type="search"
                :placeholder="$t('Search locations, clusters and nodes')"
                :aria-label="$t('Search locations, clusters and nodes')"
            />
            <p
                class="text-sm"
                :class="
                    access.preview.value.nodes === 0
                        ? 'text-status-warning-text'
                        : 'text-muted-foreground'
                "
                aria-live="polite"
            >
                {{
                    access.preview.value.nodes === 0 &&
                    access.preview.value.locations === 0
                        ? $t('This administrator sees no infrastructure.')
                        : $t(
                              'Sees :nodes nodes in :clusters clusters and :locations locations.',
                              {
                                  nodes: String(access.preview.value.nodes),
                                  clusters: String(
                                      access.preview.value.clusters,
                                  ),
                                  locations: String(
                                      access.preview.value.locations,
                                  ),
                              },
                          )
                }}
            </p>
            <Notice v-if="access.form.errors.scope" tone="danger">
                {{ access.form.errors.scope }}
            </Notice>
            <p
                v-if="scopeTree.length === 0"
                class="text-sm text-muted-foreground"
            >
                {{ $t('Nothing matches.') }}
            </p>
            <ul class="grid max-h-80 gap-1 overflow-y-auto text-sm">
                <li v-for="location in scopeTree" :key="location.id">
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <span class="min-w-0 font-medium break-words">
                            {{ location.name }}
                        </span>
                        <NativeSelect
                            class="w-32"
                            :aria-label="location.name"
                            :model-value="
                                access.scopeOf('location', location.id)
                            "
                            :options="scopeOptions"
                            @update:model-value="
                                setScope('location', location.id, $event)
                            "
                        />
                    </div>
                    <ul class="mt-1 grid gap-1 border-l ps-3 sm:ps-4">
                        <li
                            v-for="cluster in location.clusters"
                            :key="cluster.id"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <span class="min-w-0 break-words">
                                    {{ cluster.name }}
                                </span>
                                <NativeSelect
                                    class="w-32"
                                    :aria-label="cluster.name"
                                    :model-value="
                                        access.scopeOf('cluster', cluster.id)
                                    "
                                    :options="scopeOptions"
                                    @update:model-value="
                                        setScope('cluster', cluster.id, $event)
                                    "
                                />
                            </div>
                            <ul class="mt-1 grid gap-1 border-l ps-3 sm:ps-4">
                                <li
                                    v-for="node in cluster.nodes"
                                    :key="node.id"
                                    class="flex flex-wrap items-center justify-between gap-2 text-muted-foreground"
                                >
                                    <span class="min-w-0 break-words">
                                        {{ node.name }}
                                    </span>
                                    <NativeSelect
                                        class="w-32"
                                        :aria-label="node.name"
                                        :model-value="
                                            access.scopeOf('node', node.id)
                                        "
                                        :options="scopeOptions"
                                        @update:model-value="
                                            setScope('node', node.id, $event)
                                        "
                                    />
                                </li>
                            </ul>
                        </li>
                    </ul>
                </li>
            </ul>
        </section>
        <Notice
            v-if="access.form.errors.allow || access.form.errors.deny"
            tone="danger"
        >
            {{ access.form.errors.allow ?? access.form.errors.deny }}
        </Notice>
        <div class="grid gap-4">
            <p class="text-sm text-muted-foreground">
                {{
                    $t(
                        'Overrides change single permissions of the role. A deny always wins.',
                    )
                }}
            </p>
            <fieldset
                v-for="group in groups"
                :key="group.title"
                class="grid gap-2"
            >
                <legend class="mb-1 text-sm font-medium">
                    {{ $t(group.title) }}
                </legend>
                <div
                    v-for="permission in group.items"
                    :key="permission.value"
                    class="flex flex-wrap items-center justify-between gap-2 text-sm"
                >
                    <span class="min-w-0">
                        {{ $t(permission.label) }}
                        <span
                            v-if="permission.global"
                            class="text-xs text-muted-foreground"
                        >
                            · {{ $t('global') }}
                        </span>
                    </span>
                    <NativeSelect
                        class="w-36"
                        :aria-label="$t(permission.label)"
                        :model-value="access.overrideOf(permission.value)"
                        :options="overrideOptions"
                        @update:model-value="
                            access.setOverride(
                                permission.value,
                                ($event ?? 'role') as PermissionOverride,
                            )
                        "
                    />
                </div>
            </fieldset>
        </div>
    </FormDialog>

    <FormDialog
        v-model:open="roleEditor.open.value"
        :title="roleEditor.editing.value ? 'Edit role' : 'New role'"
        :processing="roleEditor.form.processing"
        wide
        @submit="roleEditor.submit"
    >
        <FormField
            label="Name"
            for="role-name"
            :error="roleEditor.form.errors.name"
        >
            <Input
                id="role-name"
                v-model="roleEditor.form.name"
                required
                maxlength="100"
                autocomplete="off"
            />
        </FormField>
        <FormField
            label="Description"
            for="role-description"
            :error="roleEditor.form.errors.description"
        >
            <Input
                id="role-description"
                v-model="roleEditor.form.description"
                maxlength="500"
                autocomplete="off"
            />
        </FormField>
        <Notice v-if="roleEditor.form.errors.permissions" tone="danger">
            {{ roleEditor.form.errors.permissions }}
        </Notice>
        <fieldset v-for="group in groups" :key="group.title" class="grid gap-2">
            <legend class="mb-1 flex items-center gap-2 text-sm font-medium">
                <Checkbox
                    :model-value="
                        group.items.every((item) =>
                            roleEditor.form.permissions.includes(item.value),
                        )
                    "
                    :aria-label="
                        $t('All of :group', { group: $t(group.title) })
                    "
                    @update:model-value="
                        roleEditor.toggleGroup(group, $event === true)
                    "
                />
                {{ $t(group.title) }}
            </legend>
            <label
                v-for="permission in group.items"
                :key="permission.value"
                class="flex items-center gap-2 pl-6 text-sm"
            >
                <Checkbox
                    :model-value="
                        roleEditor.form.permissions.includes(permission.value)
                    "
                    @update:model-value="
                        roleEditor.toggle(permission.value, $event === true)
                    "
                />
                {{ $t(permission.label) }}
                <span
                    v-if="permission.global"
                    class="text-xs text-muted-foreground"
                >
                    · {{ $t('global') }}
                </span>
            </label>
        </fieldset>
    </FormDialog>

    <ConfirmDialog
        v-model:open="deleteOpen"
        title="Delete role"
        :description="
            $t('Delete the role :name? This cannot be undone.', {
                name: roleEditor.deleting.value?.name ?? '',
            })
        "
        confirm-label="Delete"
        destructive
        @confirm="roleEditor.remove"
    />

    <ConfirmDialog
        v-model:open="accounts.confirmOpen.value"
        :title="confirmText.title"
        :description="confirmText.description"
        :confirm-label="confirmText.label"
        destructive
        @confirm="accounts.confirm"
    />
</template>
