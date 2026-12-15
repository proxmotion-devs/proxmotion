# Panel themes

## Switch themes

1. Open **Themes** (**Temalar**) in the admin sidebar. The active theme
   has a check mark. Native and Docker builds include Default and Harbor.
   The published 0.1.9-rc.6 predates this page and ships only Default.
2. Choose **Activate** on a compatible theme and confirm. This changes
   sign-in, admin and console pages for everyone. The current page reloads
   and other sessions switch on navigation. Branding and light/dark
   preferences remain independent.
3. Choose **Restore default** to deactivate the selected theme. The saved
   choice overrides `PANEL_THEME`, which still applies before the first save.

All staff can manage themes by default. To restrict this, set
`PANEL_THEME_ADMINS` to a comma-separated list of administrator UUIDs.
Refresh the Laravel config cache or recreate Compose services after editing
environment settings. Switching themes in the panel needs neither step.

**Recovery.** If a script breaks sign-in, set `PANEL_THEME_FORCE_DEFAULT=true`,
refresh cached configuration with `php artisan config:cache` or recreate
Compose services, then use **Restore default** before clearing the override.
Stop a running Vite development server first. Missing or incompatible builds
fall back to Default and leave the saved selection visible.

## Install a signed theme

A theme runs with the administrator's browser access, including console
credentials. A signature identifies a publisher. Review their code before
trusting them. An operator must configure the trusted keys first. For example,
replace the placeholder with the publisher's verified base64 Ed25519 public key.

```dotenv
PANEL_THEME_KEYS='{"studio":"BASE64_PUBLIC_KEY"}'
```

1. Choose **Install theme** and select a `.proxtheme` file. The panel
   verifies the publisher, exact panel release, theme API and file hashes.
   It shows the publisher, size and optional static preview.
2. Choose **Confirm installation**. The panel uploads the same file again,
   checks it against the preview and installs it inactive. Choose **Activate**
   separately. No build tools are needed on the panel server.
3. To update, install a newer signed package from the same publisher.
   Activate the previous version to roll back. **Uninstall** removes an
   inactive, unselected package. Bundled and operator-deployed builds stay
   read-only. Removing a key from the trusted set disables its packages.
4. To enable **Check for updates**, set `PANEL_THEME_FEED` to an HTTPS URL
   returning a JSON array of up to 50 objects (1 MiB total). Each contains
   `manifest` (the exact package.json text, optionally including signed
   `notes`) and `signature` (package.sig text). Publish compatible manifests
   only. Checks are manual and never install a download automatically.

Packages live in `storage/app/private/themes`. Persist this directory across
upgrades and share it between web instances. Back it up along with the database.
Packages must be rebuilt for each panel release with a new theme version.
The maximum upload is 16 MiB, with 64 MiB expanded and 1,500 payload files.
PHP and proxy limits may be lower. PHP requires ZIP and sodium.

## Publish a package

From a separate build checkout with PHP, Composer and npm dependencies installed,
create the theme as described below. An optional `preview.png` in its source
directory must be at most 512 KiB. Keep the private key outside the checkout.
The signing tool reads a base64-encoded 64-byte Ed25519 secret key on stdin.

```sh
cd panel
THEME_PACKAGE=1 PANEL_THEME=coast npm run build
php tools/pack-theme.php coast studio ../coast.proxtheme < /secure/studio.key
```

Use a clean build checkout without a deployed build of this ID on the target.
The ZIP contains compiled assets, a signed manifest and a detached signature.
Only trusted publishers should supply packages. Keep all secrets out of assets.

## Build themes from source


From `panel/`, use the normal PHP, Composer and npm development environment.
The examples use a POSIX shell. In PowerShell set `$env:PANEL_THEME='harbor'`
before a command and restore it to `'default'` afterwards.

```sh
PANEL_THEME=default npm run build
PANEL_THEME=harbor npm run build
```

Build default first. It refreshes `public/build/`, including any previous
custom builds. Each subsequent custom build writes to its own
`public/build/themes/<id>/`. Deploy the whole build directory together.
Set `PANEL_THEME=harbor` in the panel environment and refresh cached Laravel
configuration with `php artisan config:cache`. Reload the page. For local
development use `PANEL_THEME=harbor npm run dev`. The running Vite server
chooses the theme in development. Restart it after adding overrides or
changing the manifest.

## Create a theme

Start with `panel/themes/coast/theme.json`.

```json
{
    "id": "coast",
    "name": "Coast",
    "version": "1.0.0",
    "api": "^1.2",
    "extends": "harbor"
}
```

The directory and ID must match. Use up to 63 lowercase ASCII letters,
digits and hyphens, starting with a letter. Version uses three numbers.
API ranges use `^major.minor`, accepting that minor or later within the same
major. Theme API 1.2 is independent of panel and billing API versions.
Omit `extends` to inherit default directly. Vite checks each ancestor and
rejects missing parents and cycles. A broken unrelated theme does not enter
the build.

Add `theme.css` for a style-only theme. Styles load from default through the
parents to the active theme. Use relative URLs for local fonts and images.
The root view supplies branding variables and the `.dark` class. Prefer
`var(--primary)` for branded controls. Use `$t` with English keys and keep
Turkish translations in `lang/tr.json`.

## Compass integration example

[Compass](../../panel/themes/compass) is a minimal source example for a
development checkout. It deliberately shows a subset of the dashboard
and VM detail screen. Keep Default or Harbor for complete operational
workflows. Standard release builds continue to bundle those two themes.

Compass replaces six views. The dashboard uses the panel identity,
authorized navigation, language and appearance controls and server counts.
The VM page owns one detail controller, a native confirmation dialog and
a live CPU card. The inherited header resolves the independent search
and alert components. The server list delegates filtering and page selection to
an independent toolbar. The compact pager uses Laravel’s previous and next
destinations with a localized page number. These views import only Vue, Inertia presentation
components and the public SDK. Other screens and layouts inherit Default.

From `panel/`, build Default first because its build clears the output
directory. Then build the two overrides and check the contracts.

```sh
npm run build
for theme in harbor compass; do
    PANEL_THEME="$theme" npm run build
done
npm run types:check
for theme in default harbor compass; do
    PANEL_THEME="$theme" npm test -- resources/js/theme.test.ts themeSdk theme-sdk.test.ts
done
```

The build writes `public/build/themes/compass/manifest.json`. On a local
test installation, stop Vite's dev server and select **Themes → Compass**.
Activation affects all staff. Use **Restore default** after testing.
No API version bump or signed package is required for this source example.

The integration tests exercise the resolved search and alert views in all
three builds. They also cover search submission, page links, bulk selection
and Escape in English and Turkish with light and dark appearance. Compass also checks dashboard branding, authorization changes,
refresh and VM confirmation invalidation. The SDK import check rejects
private panel imports in the independent views.

## Theme SDK 1.2

[ADR 0064](../adr/0064-theme-sdk-and-behaviour-separation.md) defines the
public source entry point `@proxmotion/theme-sdk`. It includes types and
eighteen Vue composables. Declare `"api": "^1.2"` when using the new exports.
Build against the target panel checkout. There is no npm package to install.
Existing screen imports still work.

Call composables in setup and read their reactive values in the template.

```vue
<script setup lang="ts">
import { useAuth, useBranding } from '@proxmotion/theme-sdk'

const branding = useBranding()
const { user } = useAuth()
</script>

<template>
    <strong>{{ branding.name }}</strong>
    <span v-if="user">{{ user.name }}</span>
</template>
```

| Composable | What a component can use |
| --- | --- |
| `useBranding()` | A read-only ref containing the panel's `Branding`. |
| `useAuth()` | `authenticated` and `user`. Guests have a null user. `StaffIdentity` exposes name, email and optional avatar. |
| `usePermissions()` | `manageThemes` controls visibility. Laravel enforces access on each request. |
| `useLocale()` | `locale`, `availableLocales`, translation helpers `t` and `tc`, and `updateLocale(code)`. Disable the control while its `pending` ref is true. The panel applies the language confirmed by the server. |
| `useAppearance()` | Shared `appearance` (`Appearance`) and `resolvedAppearance` (`ResolvedAppearance`). Call `updateAppearance` with `light`, `dark` or `system`. Core persists the preference and watches system changes once for all components. |

### Custom header

Create the controllers once per header. Share one search instance between
desktop and mobile. The view owns focus, scrolling, shortcuts and icons.

```vue
<script setup lang="ts">
import { useNavigation, useAdminAlerts, useGlobalSearch, useLocale, ALERT_LABELS } from '@proxmotion/theme-sdk'

const menu = useNavigation()
const { t } = useLocale()
const { query, submit } = useGlobalSearch()
const { active, dismissed, dismiss, restore, pending, errors } = useAdminAlerts()
</script>

<template>
    <nav v-for="group in menu" :key="group.title" :aria-label="t(group.title)">
        <a v-for="item in group.items" :key="item.href.url" :href="item.href.url">{{ t(item.title) }}</a>
    </nav>
    <form @submit.prevent="submit()">
        <input v-model="query" :aria-label="t('Search')" />
    </form>
    <div v-for="item in [...active, ...dismissed]" :key="item.key">
        {{ t(ALERT_LABELS[item.key], { percent: String(item.value) }) }}
        <button type="button" :disabled="pending.has(item.key)"
            @click="item.dismissed ? restore(item) : dismiss(item)">
            {{ t(item.dismissed ? 'Show again' : 'Ignore') }}
        </button>
        <span v-if="errors.has(item.key)" role="alert">{{ errors.get(item.key) }}</span>
    </div>
</template>
```

This minimal form submits to the server list. For live suggestions bind
`attributes` and `@keydown="keys"` to the input. Render a listbox with
`:id="listId"` while `open`. Loop over `groups` and their `items`, using
`:id="listId + '-' + item.position"` and
`:aria-selected="active === item.position"` on each option (alias search
`active` when using alerts too). Call `find(item)` on selection,
`openGroup(group)` for a group with `more`, or `find()` for full server
search. `submit()` opens the selected option or falls back to the server list.
Show progress and failures using `state` and `incomplete`. Use `suggest()`
to retry and `dismiss()` to cancel outstanding work. Keep partial results
and the full search action available after a failure.

Menu entries include optional nested items and badges. Translate their
English keys. Alerts expose `activeCount`, `dismissedCount` and `critical`.
Counts follow server updates. Use `alertDetailKey(alert, subject)` for
translatable subject details.

### Screen contracts

For example, a dashboard override can keep the existing screen controller
and use the same props as Default and Harbor.

```vue
<script setup lang="ts">
import { useDashboard, type DashboardProps } from '@proxmotion/theme-sdk'

const props = defineProps<DashboardProps>()
const { reload, reloading } = useDashboard(props)
</script>

<template>
    <button type="button" :disabled="reloading" @click="reload">
        {{ $t('Refresh') }}
    </button>
</template>
```

A wrapper around the bundled dashboard must leave the controller to the
bundled page. Creating it twice would duplicate its refresh lifecycle.
The same rule applies to server details. Pass reactive props directly so
partial visits and changes of server update the same controller.

```vue
<script setup lang="ts">
import { useServerDetails, type ServerDetailsProps } from '@proxmotion/theme-sdk'

const props = withDefaults(defineProps<ServerDetailsProps>(), { agent: undefined })
const { title, busy, modelLabel, tabs, tab } = useServerDetails(props)
</script>

<template>
    <section :aria-busy="busy">
        <h1>{{ title }}</h1>
        <p>{{ $t(modelLabel) }}</p>
        <button v-for="item in tabs" :key="item.value" type="button"
            :aria-pressed="item.value === tab" @click="tab = item.value">
            {{ $t(item.label) }}
        </button>
    </section>
</template>
```

#### Links and filters

- On the dashboard, call `show(scope, range)` with a node UUID or `null`.
  The default hour omits the range parameter. Use each `serverStats` entry's
  `href` for its server list link. Active, suspended and error counts set
  `status`. In progress opens the full list. Node scope stays on the dashboard.
- The server list accepts a trimmed `search` and optional `status`. Without
  a status, `terminated=1` includes terminated servers. The existing
  list controller applies filters. Open the detail page with the Wayfinder
  route `show(server.uuid)` from `@/routes/admin/servers`. List filters stay
  on the list. Bulk operation results link to `?tab=tasks`.
- Revealed app outputs open Apps first, followed in priority by the Tasks
  query, an available tab saved for this UUID, then Overview. An omitted
  `agent` is still loading. Only explicit `false` indicates no response.
  The detail controller keeps password handling separate. Use the power
  controller below for server power operations.

#### Live updates

The page that calls `useServerDetails(props)` owns task polling. A wrapper
rendering that page should pass props through and leave polling to the
page. For a custom page, pass `busy` and `runningTasks` to children.
Use the same approach for the refresh interval owned by `useDashboard`.

Both VM and container screens wait three seconds after a task refresh
finishes before requesting another. The VM screen switches to a slower
15-second check when idle and skips it for hidden pages and terminated
servers. Switching targets cancels the previous task or idle read.
Key the bundled `TaskAnnouncer` by server UUID so a new server's initial
tasks are silent.

A custom VM card can follow a reactive UUID without owning a task poller.

```vue
<script setup lang="ts">
import { useServerStats } from '@proxmotion/theme-sdk'

const props = defineProps<{ serverUuid: string | null }>()
const { stats, loaded, failed } = useServerStats(() => props.serverUuid)
</script>

<template>
    <span v-if="failed" role="alert">{{ $t('Something went wrong.') }}</span>
    <span v-else-if="loaded && stats">CPU {{ stats.cpu_percent }}%</span>
</template>
```

Pass a getter or ref when the UUID can change. A fixed string binds the
card to one server. A null or undefined UUID pauses the card. Follow
Default's visibility rules for active or suspended VMs on the recorded
node. Cards showing the same VM in one Vue app share the initial history
request, private channel and refresh timer. The last consumer leaving
cancels the read, removes the connection listener and leaves the channel.

`live` tracks the socket connection. HTTP refreshes run every 10 seconds
without a connection and every 30 seconds while connected. A running VM
waiting for disk data can retry five times at two-second intervals.
`history` contains the last hour of samples. `disk` comes from HTTP
responses. A failed refresh retains the last available figures.

#### Custom power controls

Create one controller per target view and share it between the menu,
notices and confirmation dialog. A custom server page can use the following
pattern. When overriding the bundled `PowerControls.vue` alone, consume its
`controller` prop (type `ServerPower`) so page notices open the same dialog.

```vue
<script setup lang="ts">
import { useServerDetails, useServerPower, type ServerDetailsProps } from '@proxmotion/theme-sdk'

const props = withDefaults(defineProps<ServerDetailsProps>(), { agent: undefined })
const { busy } = useServerDetails(props)
const { options, blocked, pending, processing, error, choose, confirm, cancel } =
    useServerPower(() => ({
        server: props.server,
        power: props.power,
        busy: busy.value,
        vm: props.vm?.state,
    }))
</script>

<template>
    <button v-for="action in options" :key="action.value" type="button"
        :disabled="blocked || processing || !!pending" @click="choose(action.value)">
        {{ $t(action.label) }}
    </button>
    <section v-if="pending" role="alertdialog" aria-labelledby="power-question"
        aria-describedby="power-warning" @keydown.esc="cancel">
        <h2 id="power-question">{{ $t(pending.question) }} {{ pending.hostname }}</h2>
        <p id="power-warning">{{ $t(pending.description) }}</p>
        <button type="button" @click="cancel">{{ $t('Cancel') }}</button>
        <button type="button" :disabled="processing" @click="confirm">{{ $t(pending.label) }}</button>
    </section>
    <p v-if="error" role="alert">{{ error }}</p>
</template>
```

Use your theme's dialog for focus management. `options` reflects the reported
power state and `available` filters out blocked or submitting actions. Stopped
servers offer Start. Running servers offer Shut down, Reboot and Stop.
Unknown power keeps all four choices. Inactive, busy or misplaced servers
cannot submit. For containers pass the live VM state and block until it loads.

Start submits immediately. The other choices require `confirm()`. Always
display the pending hostname and warning. A different server or loss of
eligibility clears the choice. `cancel()` discards an unsubmitted choice.
Closing a dialog cannot undo a queued task. `submitting` identifies the
in-flight action. Render `error` on failure and let the operator choose
again. After submission the screen's `busy` state follows the task.
Laravel checks the target and concurrent tasks on every request.

| Capability | SDK types | Current behaviour to preserve |
| --- | --- | --- |
| Dashboard | `DashboardProps`, `DashboardRange` | `useDashboard` owns range, scope and refresh. |
| Server details | `ServerDetailsProps`, `ServerStatus`, `ServerTab` | `useServerDetails` tracks busy tasks and controls polling. Preserve the optional agent prop. |
| Navigation | `NavigationGroup`, `NavigationItem` | `useNavigation` supplies authorized destinations. |
| Search | `SearchGroup`, `SearchResultGroup`, `SearchOption` | `useGlobalSearch` owns requests, selection and routing. |
| Alerts | `AlertItem` | `useAdminAlerts` counts active alerts and handles dismissal and restoration. |
| Live statistics | `ServerStats`, `ServerStatsPoint`, `ServerDiskUsage` | `useServerStats` follows a reactive VM UUID and shares live samples. |
| Power | `PowerAction`, `PowerOption`, `PowerTarget`, `ServerPower` | `useServerPower` checks eligibility, binds confirmation to a server and submits the selected action. |
| Branding | `Branding` | The page supplies public branding. Views handle missing logos and support links. |

Only named exports from the [entry point](../../panel/resources/js/theme-sdk/index.ts)
are SDK contracts. Keep local helpers private. The SDK may depend on the
frontend core. Its dependencies must never import theme views or styles,
and core modules must not import the SDK back. Run `npm run types:check`
and `npm test -- theme-sdk themeSdk` from `panel/` to check the contracts
and import boundaries.

## Forms, lists and formatting in 1.2

[ADR 0065](../adr/0065-theme-sdk-forms-tables-and-utilities.md) adds six composables.
Use the [Compass toolbar](../../panel/themes/compass/components/admin/ServerListToolbar.vue)
and [compact pager](../../panel/themes/compass/components/admin/Pagination.vue)
as independent examples. A toolbar receives an existing `ServerList`
and emits `choose` to open the page's bulk confirmation.

Call `useFormatters()` in Vue setup and format reactive values during render.

```vue
<script setup lang="ts">
import { useFormatters } from '@proxmotion/theme-sdk'

defineProps<{ cpu: number, memoryBytes: number }>()
const { formatPercent, formatBytes } = useFormatters()
</script>

<template>
    <span>{{ formatPercent(cpu) }} · {{ formatBytes(memoryBytes) }}</span>
</template>
```

Pass CPU as percentage points (12.5 renders as 12.5% in English and %12,5
in Turkish). Storage uses binary units. Traffic and rates use decimal units.
Both rate helpers take bytes per second. `formatBitRate` converts to bits.
Missing capacity displays an em dash and a null traffic quota displays ∞.
Dates use UTC for server rendering and hydration, then the browser time zone.

The SDK also exports `ThemeFormatters`, `ThemeForm`, `ThemeFilters`,
`ThemePaginator`, `ThemeTable`, `ThemeSelection` and `ThemeConfirmation`
as TypeScript types. The server list now exposes bulk confirmation through a separate controller.

### Pagination and server filters

Use `usePagination(() => props.paginator)` for Laravel links. Render the
navigation only when `visible.value` is true. Translate the previous and next
label keys. Use Inertia Link with preserve-scroll for non-null URLs and
plain text for the current page, gaps and disabled links. Keep the original
URLs so applied filters survive navigation.

For the server list, call `useServerList(props)` once with reactive
`ServerListProps`. It already returns `pagination`. Bind search input to
`filters.draft.search` and submit with `filters.apply()`. Use `filters.reset()`
to clear all filters. Display confirmed values from `filters.applied.value`
and progress from `filters.pending.value`. Changes to `statusFilter` and
`toggleTerminated` use the confirmed search. A status takes precedence over
the deleted-server flag. Filter submissions start on page one.

### Tables and page selection

Reuse `useServerList(props).table` across cards and table rows. Render
`rows.value` with `keyOf(row)` as the Vue key. For other screens, pass
getters for the current rows and a stable page and filter identity.

```ts
const table = useDataTable({
    rows: () => props.items,
    keyOf: item => item.uuid,
    selectable: item => item.eligible,
    scope: () => JSON.stringify([props.page, props.appliedSearch]),
})
```

Import `useDataTable` from `@proxmotion/theme-sdk`. Omit `selectable` for
a table without selection controls. A null or undefined result keeps
`empty.value` false so the screen can display loading or failure separately.

Use `selection.canSelect(key)` before rendering a row checkbox. Bind it to
`selection.selected.value.includes(key)` and call `selection.toggle(key, checked)`.
Map `selection.state.value` to unchecked, indeterminate or checked for
`none`, `some` or `all`. Disable select-all when `canSelectAll.value` is false.
`toggleAll(true)` selects only the eligible keys currently on screen.
New rows stay unselected. Changing the confirmed scope clears selection.

### Location editor

Call `useLocationEditor()` once in the page. Import it and the
`LocationEditorProps` page type from `@proxmotion/theme-sdk`.
Use `openForm(null)` to create a location or `openForm(location)` to edit.
Bind the dialog to `dialogOpen`. Bind a discard prompt to `discardOpen`
and call `discard()` only when the administrator confirms.

Bind inputs to `form.values`, including one protected network per line.
Show `templateExample.value` as plain text. Call `form.submit()` without
arguments and disable editing during `form.processing.value`. A reset
restores the current defaults and clears validation. The editor keeps
dirty input when the same record is opened again.

Render `form.errors.value` by field, including `protected_networks.*`
messages under the networks textarea. Present `form.error.value` as a
text summary. Watch `failure` to focus the first invalid control or the
summary after rendering. Link messages with aria-describedby.
When `needsRefresh.value` is true, disable submission and offer `refresh()`.
This reads the locations list without repeating the write. Only the
administrator can submit a new attempt.

### Typed confirmation and bulk results

Pass the existing list to `useBulkTermination(list)` once. Both controllers
come from `@proxmotion/theme-sdk`. Call `choose()` to capture the selected
IDs and names. Bind the dialog to `open` and the text field to `input`.
Display the names from `pending.value.targets`, translate the `warning` key
and display the already translated `phrase.value`. Disable submission
unless `canConfirm.value` is true. Call `confirm()` without arguments.
Changing the selection, a target name, eligibility or the required phrase
invalidates the choice. Hostnames ignore case. Bulk phrases preserve case.
Both checks trim surrounding whitespace.

Show `error.value` as text. Closing the dialog with `cancel()` clears the
input and leaves any submitted request alone. `processing.value` describes
the request. For each entry in `results.value`, show the queued task ID
and link to `taskHref` or show the individual denial reason. A queued
task can still fail. The server details page owns live updates for its
`Task` records. Reuse its `runningTasks` and the existing flash listener.

## View and action contracts

Paths under [default](../../panel/themes/default) are the view names. The
initial inventory has 30 admin, 6 authentication, 4 settings, 2 console
and 1 error page, 8 layouts and 255 components. Mirror a path to override
one view. Imports through `@/components/`, `@/layouts/` and `@/pages/` resolve
independently, even inside an inherited view. Use `@default/` to wrap the
bundled implementation without importing your override recursively. Harbor
uses this for its three pages and `components/Heading.vue`. Import private
helpers relatively.

The [screen modules](../../panel/resources/js/screens) follow the page paths.
Import the exported `Props` type and call the corresponding composable once
during setup with the reactive props. Its return type describes the available
refs, computed values and actions. A wrapper rendering the bundled page
should let that page call the composable. Keep layout metadata on the outer
page. Pages without input or local state can use shared components directly.

| View | Inputs and behaviour |
| --- | --- |
| `auth/Login` | Optional status and `canResetPassword`. Bind `login()` to Inertia Form, reset the password on success and use the slot's errors and processing state. `resetPassword()` supplies the link. Keep passkey verification available. |
| `admin/Dashboard` | `useDashboard(props)` derives setup progress, alerts, live updates and node details from the server-supplied summary. |
| `admin/servers/Show` | Keep the default for the deferred Boolean `agent` explicitly undefined. `useServerDetails(props)` owns polling, task and VM state and tabs. The legacy `useShow(props)` combines it with the bundled action handlers. Use `busy` and `vmBlocked` to disable controls. Render `TaskAnnouncer` with tasks and `ServerStatsCards` with server UUID and port speed, or call `useServerStats(() => props.server.uuid)` for history and live samples. |
| `console/Show`, `console/Terminal` | Bind `container` and `screen` refs to the outer and display elements. Render state, errors, reconnect and full screen controls. The composables own connection, transport and cleanup. Keep console props out of logs and persistent storage. |
| `layouts/AppLayout`, `layouts/AuthLayout` | Render the default slot. Accept breadcrumbs for the app and title and description keys for authentication. Preserve the unsaved changes guard and navigation. |
| `components/Heading` | Required title key, optional description key and variant (default or small). Render an h1 or h2 respectively. |
| `components/admin/FormField` | Label key, optional for, hint and error, default slot for the input. Keep the accessible error and hint associations. |
| `components/admin/FormDialog` | Bind `v-model:open`, supply a title and default slot, handle `submit`. Respect processing and submitDisabled. |
| `components/admin/ServerQuickFind` | Default and Harbor share the grouped combobox. Bind `useServerQuickFind()` to both layouts, use the supplied positions and route objects, and keep the full server search available. A server-only override can still use `admin.servers.search`. |
| `components/admin/SearchFocus` | Mount once on the locations, packages, OS templates, apps and administrators lists. Put `data-search-key` on each row with its public UUID or app slug so a `focus` query can highlight it. |
| `components/admin/ConfirmDialog` | Bind `v-model:open`, pass title, translated description, confirmLabel and optional destructive. Emit `confirm` before closing. Keep hostname checks in TypedConfirmDialog for destructive server actions. |

For other components the corresponding default SFC declares its props,
models, emits and slots. Keep these signatures when replacing it. Shared
actions use Wayfinder routes and Inertia forms. Laravel still validates and
authorizes each request. The panel bootstrap, billing modules and mail stay
outside the theme.

## Forms and resource actions

### Rejections and retries

Use one controller for all controls acting on the same target. Call its
action once per user gesture. Inertia may cancel a visit before it starts,
so the controller sets pending state and clears the previous error when
the request starts. Finishing a request releases its controls. Only a
confirmed response or updated page props establish the new state.

| SDK action | While submitting | On rejection | Retry |
| --- | --- | --- | --- |
| `useLocale().updateLocale(code)` | Disable language buttons while `pending`. | Show `error` beside the switcher. Keep the current language. | Select the desired language again. |
| `useAdminAlerts().dismiss(item)` or `restore(item)` | Disable the row while `pending.has(item.key)`. | Show `errors.get(item.key)` on that row. The existing `failed` set still identifies affected rows. | Repeat the action on the current item. Other rows keep their errors. |
| `useServerPower(source).choose(action)` and `confirm()` | Disable actions while `processing`. Respect the server's busy state after submission. | Show `error` next to the controls for that server. | Check the current target and available actions. Choose again and confirm disruptive actions again. |

For action errors render the returned message as plain text in a
`role="alert"` region. Laravel supplies localized validation and error
toast messages. The SDK selects the first usable validation message for
single actions and translates a generic fallback for HTTP or network
failures. Never render raw response HTML. If the connection drops,
check current state before retrying a write. A lost response can follow
a successful submission. Never automatically replay a write.

### Resource forms

Reuse the screen's Inertia form and submit handler. Bind editable fields
to the form, preserve its dirty-state guard where provided, and keep the
dialog open with the entered values on validation failure. Render each
field's own `form.errors` entry, including dotted field paths for nested
values. Associate the message with its control using `aria-describedby`
and set `aria-invalid`. Keep a visible summary for errors without a field.

For example, the [locations screen](../../panel/resources/js/screens/admin/locations/Index.ts)
uses `openForm(location)` to set defaults and clear errors before editing
another record. Its `submit()` chooses the Wayfinder create or update route.
The following excerpt illustrates a field inside that existing dialog.

```vue
<form @submit.prevent="!form.processing && submit()">
    <label for="location-name">{{ $t('Name') }}</label>
    <input id="location-name" v-model="form.name"
        :aria-invalid="!!form.errors.name"
        :aria-describedby="form.errors.name ? 'location-name-error' : undefined" />
    <p v-if="form.errors.name" id="location-name-error" role="alert">
        {{ form.errors.name }}
    </p>
    <button type="submit" :disabled="form.processing">{{ $t('Save') }}</button>
</form>
```

Keep the other fields, cancellation rules and success handling of the
original dialog. Clear stale validation when opening a different record.
Avoid persisting passwords, API tokens or revealed values in form history.

### Remaining resource inventory

These paths are relative to [the screen directory](../../panel/resources/js/screens).
They still use their current screen modules and component handlers. This
inventory tracks future SDK work and adds no new public CRUD exports.

| Area | Screens and remaining operations |
| --- | --- |
| Infrastructure | `admin/locations/Index`, `admin/clusters/{Index,Show}`, `admin/nodes/Show`, `admin/placement-groups/Index`, `admin/drifts/Index` cover configuration, membership, maintenance and drift resolution. |
| Network | `admin/ip-pools/{Index,Show}`, `admin/dns-providers/Index`, `admin/firewall-rulesets/Index` cover pools, addresses, DNS and rules. |
| Catalog | `admin/packages/Index`, `admin/os-templates/{Index,Scripts}`, `admin/apps/{Index,Edit,Package}` cover plans, templates, scripts, recipes and package operations. |
| Servers | `admin/servers/{Index,Create,Adopt,bulk/Create,bulk/Show}` cover provisioning and bulk actions. `Show` and `ShowContainer` still have resource changes, credentials, storage, networking, reinstall and lifecycle forms beyond power controls. |
| Administration | `admin/users/Index`, `admin/billing-systems/Index`, `admin/webhooks/Show` cover staff, billing integrations, tokens and webhooks. |
| Panel and account | `admin/settings/Edit`, `admin/Themes`, `admin/Updates`, `settings/{Profile,Notifications,Security}` cover configuration, activation, upgrades and personal settings. |

## Migrate from Theme API 1.0 or 1.1

Theme source compatibility and deployment compatibility have different
rules. The theme's own version, panel release and Theme API are independent.

| What you have | What to do on a 1.2 panel |
| --- | --- |
| Source using the 1.0 contract | Leave `^1.0` in the source manifest and rebuild with the new panel. |
| Source using only the 1.1 SDK | Keep `^1.1` and rebuild. Existing exports are supported. |
| Source using forms, lists, formatting or bulk confirmation from 1.2 | Set `api` to `^1.2`. Include every parent in the checkout. |
| Compiled 1.0 or 1.1 assets | Rebuild from source. Vite writes the exact API `1.2` into the output registration. Editing that file cannot update old code. |
| Signed 1.0 or 1.1 package or a package for another panel release | Obtain a new theme version built and signed for the exact target release and API. Inspect it before activation. A trusted key alone cannot make an incompatible package usable. |

### Update overrides

Keep only one owner for each behaviour. Remove the corresponding local
request, polling loop or subscription when migrating an override.

| Override | Public entry points and migration |
| --- | --- |
| Logo, user menu, layout | Use `useBranding`, `useAuth`, `usePermissions` and `useNavigation`. Handle a null user. Choose icons in the view. |
| Language and appearance | Use `useLocale` and `useAppearance`. Read the confirmed locale and resolved colour mode. |
| Quick search | Replace `useServerQuickFind` with `useGlobalSearch`. Use `submit()` and `openGroup(group)` for keyboard and group navigation. |
| Alert bell | Use `useAdminAlerts` for counts and mutations. Keep errors next to their alert. |
| Dashboard | Import `useDashboard` and `DashboardProps` together from the SDK. Keep the live refresh owner in the page. |
| VM details | Use `useServerDetails` and `ServerDetailsProps` for state. Keep deferred `agent` undefined until loaded. The legacy `useShow` also includes private actions. Review those calls before replacing it. |
| Power menu and notices | Share `useServerPower` across triggers. A replacement menu must render the supplied controller's confirmation, including choices opened by page notices. |
| Live cards | Pass a reactive UUID to `useServerStats`. Release the previous view's manual channel and timer code. |

[Compass](../../panel/themes/compass) provides buildable examples.
[Harbor](../../panel/themes/harbor) shows how a wrapper delegates screen
ownership. Existing overrides keep their own markup and must opt in to
new behaviour.

### Validate and recover

Build Default, Harbor and any custom theme in order. From `panel/` run
`php tools/check-theme-builds.php coast` with your custom ID, or omit the
ID to check the two bundled builds. The production Dockerfile runs the same
check before the panel image, nginx image and native archive take assets
from the shared build stage. Check portable packages separately with
[the signing workflow](#publish-a-package).

If a selected build or package fails compatibility checks, the panel
serves Default. To recover from a broken override, enable
`PANEL_THEME_FORCE_DEFAULT=true`, refresh configuration, select **Restore
default**, and clear the override before activating a verified replacement.
Keep a known-good package for the same panel and API for rollback.

## Upgrades

Keep custom source in version control outside deployment directories. Copy
it into the build checkout under `panel/themes/<id>/` before building each
new release. Include its parents too. Rebuild against the new release even
when the API version is unchanged. Run `npm run types:check` and
`PANEL_THEME=harbor npm test` for the included example. Check sign-in, server
actions, task updates, the console and both appearance modes before switching.

* **Docker.** Use the [production build](docker-install.md) with
  `--build-arg CUSTOM_THEME=coast` for both the panel and nginx targets.
  Use matching images and activate the build on the Themes page.
  Replacing a container discards any edits made inside it.
* **Native.** Build the production Dockerfile's `release` target with the
  same build argument, following the [archive workflow](../../.github/workflows/release.yml).
  Install the resulting archive with `install.sh --archive FILE`. The installer
  keeps `/opt/proxmotion/shared/.env` across upgrades and reuses an existing
  release directory for the same version. Keep the source checkout outside
  `/opt/proxmotion/releases`, where older releases are pruned.
* An upstream image or archive without the custom build serves default.
  Keep the custom sources and repeat the build for the target release.
