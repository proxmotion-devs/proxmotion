# Panel themes

## Switch themes

1. Open **Settings → Appearance** (**Ayarlar → Görünüm**) from the account
   menu and select **Manage panel themes**. The administration page lists
   installed themes and marks the active one. If an older build lacks the link
   on Appearance, open `/admin/themes` directly. The management page uses the
   Default build when the active build lacks that page.
2. Choose **Activate** on a compatible theme and confirm. This changes
   sign-in, admin and console pages for everyone. The current page reloads
   and other sessions switch on navigation. Branding and light/dark
   preferences remain independent.
3. Choose **Restore default** to deactivate the selected theme. The saved
   choice overrides `PANEL_THEME`, which still applies before the first save.

The uninstall confirmation shows how many users will return to the panel theme.
Install only one unsigned appearance package per ID. To install a new version
under the same ID, uninstall the existing package first.

**Your own theme.** Under **Settings → Appearance** (**Ayarlar → Görünüm**)
each administrator may choose any deployed, compatible theme for themself, or
**Same as the panel**. Others keep their own choice, and the sign-in and
two-factor pages always use the panel's theme. A chosen theme that is later
removed or breaks falls back to the panel's theme, and
`PANEL_THEME_FORCE_DEFAULT` overrides every choice. Choosing a theme here needs
no theme permission.

All staff can manage themes by default. To restrict this, set
`PANEL_THEME_ADMINS` to a comma-separated list of administrator UUIDs.
Refresh the Laravel config cache or recreate Compose services after editing
environment settings. Switching themes in the panel needs neither step.

**Recovery.** If a script breaks sign-in, set `PANEL_THEME_FORCE_DEFAULT=true`,
refresh cached configuration with `php artisan config:cache` or recreate
Compose services, then use **Restore default** before clearing the override.
Stop a running Vite development server first. Missing or incompatible builds
fall back to Default and leave the saved selection visible.

## Install a theme

1. Choose **Install theme** and select a `.proxtheme` or `.zip` file.
   For signed packages, the panel verifies the publisher, exact panel release,
   theme API and file hashes. For appearance packages it validates the settings.
2. Review the package in the panel dialog. Active signed themes run code
   with the administrator's browser access. Review the verified source
   and proceed only if you trust that code. The panel
   rechecks the package and installs it inactive. Choose **Activate** separately.
   Cancel or press Escape to discard the selection.
3. To update a signed theme, install a newer package from the same publisher.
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
Rebuild and sign code packages for the exact panel release. A compatibility
rebuild may retain its theme version as described below.
The maximum upload is 16 MiB, with 64 MiB expanded and 1,500 payload files.
PHP and proxy limits may be lower. PHP requires ZIP and sodium.

The panel verifies installed packages in full when selected and during the
hourly scheduler check. Ordinary requests reuse that verification while the
manifest, publisher trust and file metadata match. Installed screenshots use
digest-versioned URLs with a private browser cache.

### Material and third-party code publishers

Download the signed Material package built for your panel release from
[Material Releases](https://github.com/proxmotion-devs/Proxmotion-Material-Theme/releases).
The panel includes Material's public key and limits it to the `material` theme.
To disable official packages, set `PANEL_THEME_OFFICIAL=false`.

For a new third-party publisher, the install dialog shows its SHA-256
fingerprint. Compare it with the fingerprint published through a separate,
trusted channel by the publisher. Choose **Trust publisher and install**
only after they match. Only an Owner can do this, because theme code runs in the
browser of every administrator. This pins the public key for that publisher. The
panel rejects packages that claim the publisher ID with a different key.
For an older package that carries no public key, expand **Install a package
with a separate public key**, paste the publisher's base64 Ed25519 public key,
then select the archive. The same signer's public key must verify the archive.

Use **Theme publishers** to revoke trust in a panel-approved publisher.
That publisher's packages become unavailable. If one was active, the panel
switches to Default. Restoring trust, which only an Owner can do, enables the
same key and leaves activation separate. Existing keys in `PANEL_THEME_KEYS` continue to work and
are managed by the operator. The optional feed lists signed updates from
trusted publishers.

Old compiled themes may lack the publisher approval and management controls.
Use **Restore default** before approving a new publisher in that case.
If you suspect active theme code is unsafe, use the operator recovery override
to load Default before managing publisher trust.

### Create a community appearance package

Put a single `package.json` at the archive root. Use the
[appearance-v1 schema](../schemas/appearance-theme-v1.schema.json).
The name limit is 128 UTF-8 bytes. Use a unique lowercase ID and increase
the version for each update. The panel reserves built-in and official IDs.

```json
{
  "format": "appearance-v1",
  "id": "coast",
  "name": "Coast",
  "version": "1.0.0",
  "appearance": {
    "light": "#2255aa",
    "dark": "#aabbff",
    "font": "system",
    "radius": "soft"
  }
}
```

The two colours set the primary accent for light and dark mode. The panel
chooses a contrasting foreground. The panel's explicit Branding colour takes
precedence. Any setting you omit inherits Default. The archive contains
only the manifest. JavaScript, stylesheets, images, remote fonts, and all
other extra files are rejected. Appearance packages use Default's page
layout and carry their own format version. They need no signature, compiler
or exact panel version. Distribute the archive with either supported extension.

### Custom administrator clients

These actions use the authenticated panel session, CSRF protection and the
`manage-themes` permission. They are outside the billing API.

Override the Themes view with the public SDK and keep the application layout.
The core Themes layout owns the confirmation dialog. Existing source views
using the original SDK calls work when rebuilt for this release. No dialog
markup or extra confirmation step is needed. Use the file input ref and
`inspect` handler returned by `useThemes`. Accept both `.proxtheme` and `.zip`.
Inspection opens the review automatically. Use `submit` for activation and
removal, with the installed theme key as the second argument.

After an upgrade, a mismatched package falls back to Default. Upload a
rebuild signed by the same trusted publisher for the current panel and API.
When the ID and theme version match, the review warns about replacement.
Cancel to preserve the old files. Confirming replaces the incompatible build
and resets its selection to Default if it was selected. Activate separately.
If a restore kept the saved selection but lost the package files, installing
that same package also resets the selection to Default. Activate it separately.
Compatible versions cannot be overwritten. Use a new version for updates.

Clients posting directly to `POST /admin/themes` must follow this sequence.

1. Send multipart fields `action=inspect` and `package` (the archive,
   up to 16 MiB). Follow the redirect to *Manage panel themes*. Read the Inertia
   `manage.inspection` prop, including `appearance`, `official`, `publisher`, `key`
   and `digest`. Display the verified identity and code warning for signed
   packages. Appearance packages have a null publisher and use a simple
   installation confirmation.
2. After explicit confirmation, send `action=install`, the same
   `package`, the 64-character `digest` from inspection and `trusted=1`.
   When inspection returns `newPublisherFingerprint`, show that fingerprint
   and require explicit publisher approval. Send the fingerprint as
   `publisher_fingerprint`. If you supplied `publisher_key` for inspection,
   send the same key for installation.
   If inspection returns a non-null `replaces` field, show the replacement warning
   and send that exact previous manifest digest as `replaces` with the installation.
   A stale or missing replacement digest cancels the operation.
   The digest covers the exact manifest bytes. Do not hash the ZIP
   or preselect trust. Missing or rejected confirmation produces a
   `trusted` validation error. Changing the file requires a new review.
3. Check Inertia validation errors after the redirect. For JSON validation
   responses, handle HTTP 422. Installation leaves the theme inactive.
   Confirm activation separately and send `action=activate` with the
   installed `key`. Removal uses `action=remove` with an inactive,
   unselected `key`. Neither action requires the package or trust field.
4. To revoke or restore a panel-approved publisher, send
   `action=revoke-publisher` or `action=restore-publisher` with `publisher`,
   `publisher_fingerprint` from the page's `publishers` prop and `trusted=1`.

## Publish a signed code package

From a separate build checkout with PHP, Composer and npm dependencies installed,
create the theme as described below. An optional `preview.png` in its source
directory must be at most 512 KiB. Keep the private key outside the checkout.
The signing tool reads a base64-encoded 64-byte Ed25519 secret key on stdin.
It embeds the public key in the signed manifest. Use a lowercase publisher ID
with letters, digits and hyphens, starting with a letter. Publish the SHA-256
fingerprint of the raw 32-byte public key through a channel users can verify
independently of the archive.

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
    "api": "^1.3",
    "extends": "harbor"
}
```

The directory and ID must match. Use up to 63 lowercase ASCII letters,
digits and hyphens, starting with a letter. Version uses three numbers.
API ranges use `^major.minor`, accepting that minor or later within the same
major. Theme API 1.3 is independent of panel and billing API versions.
Omit `extends` to inherit default directly. Vite checks each ancestor and
rejects missing parents and cycles. A broken unrelated theme does not enter
the build.

Add `theme.css` for a style-only theme. Styles load from default through the
parents to the active theme. Use relative URLs for local fonts and images.
A package takes no SVG file: import one with `?inline`, as Harbor does
(`url('./coast.svg?inline')`).
The root view supplies branding variables and the `.dark` class. Prefer
`var(--primary)` for branded controls. Use `$t` with English keys and keep
Turkish translations in `lang/tr.json`.

### Theme settings

Since Theme API 1.3 a theme may let each administrator adjust it. List the settings in `theme.json`; the panel shows
them under *Settings → Appearance* and keeps the values per administrator and theme
([ADR 0113](../adr/0113-theme-settings.md)).

```json
{
    "id": "coast",
    "name": "Coast",
    "version": "1.0.0",
    "api": "^1.3",
    "extends": "harbor",
    "settings": [
        { "key": "radius", "default": 0.25 },
        { "key": "actions_layout", "removed": true },
        {
            "key": "density",
            "type": "segmented",
            "group": "Layout",
            "label": { "en": "Density", "tr": "Yoğunluk" },
            "default": "normal",
            "options": [
                { "value": "normal", "label": { "en": "Normal", "tr": "Normal" } },
                { "value": "compact", "label": { "en": "Compact", "tr": "Sıkışık" } }
            ]
        }
    ]
}
```

An entry whose key a parent already has changes only the fields it names. `"removed": true` drops the parent's setting.

| Field | Meaning |
| --- | --- |
| `key` | Lowercase letters, digits and `_`, starting with a letter. |
| `type` | `select`, `segmented`, `boolean`, `color`, `number`, `range` or `text`. |
| `label`, `description`, `group` | A key of the panel's translations, or texts by language with at least `en`. |
| `default` | Required. A colour is `#rrggbb`, or `null` to keep the colour of the theme's CSS. |
| `options` | For `select` and `segmented`: `value` and `label`. |
| `min`, `max`, `step`, `unit` | For `number` and `range`. Units are `px`, `rem`, `em`, `%`, `vw`, `ms` and `s`. |
| `maxLength` | For `text`, at most 200. |
| `cssVar` | The CSS custom property the value sets, such as `--radius`. Not for `text`. |

Read a setting that changes the markup in setup. The fallback applies where the theme has no such setting, and under the
Vite development server, which has no built `theme.json`:

```ts
import { useThemeSetting } from '@proxmotion/theme-sdk'

const density = useThemeSetting<string>('density', 'normal')
```

A theme with its own *Appearance* page shows the form with `useThemeSettings(props)`, as
[Compass](../../panel/themes/compass/pages/settings/Appearance.vue) does. Values that differ from the default are written into
the page's `<style id="theme-settings">`, before the panel's branding colour. The build stops on an invalid setting. A
package with one is refused.

## Compass integration example

[Compass](../../panel/themes/compass) is a minimal source example for a
development checkout. It deliberately shows a subset of the dashboard
and VM detail screen. Keep Default or Harbor for complete operational
workflows. Standard release builds continue to bundle those two themes.

Compass supplies independent templates for all 45 pages, three layouts
and seven shared controls in the [inventory](../../panel/resources/js/themeCoverage.ts).
Its staff layout includes navigation, search, alerts, account actions and
a discard prompt. Its guest layout reads only public branding, language
and home links. The server list uses a single filter and selection controller.
The console pages mount the core renderers themselves. These replacements
import only Vue, Inertia presentation components and the public SDK.
Default remains the parent for components outside this inventory.

From `panel/`, build Default first, then the two overrides and check the
contracts. Rebuilding Default preserves the other builds in `public/build/themes`.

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
test installation, stop Vite's dev server and activate **Compass** under **Manage panel themes**.
Activation affects all staff. Use **Restore default** after testing.
No API version bump or signed package is required for this source example.

The integration tests exercise the resolved search and alert views in all
three builds. They also cover search submission, page links, bulk selection
and Escape in English and Turkish with light and dark appearance. Compass also checks dashboard branding, authorization changes,
refresh and VM confirmation invalidation. The SDK import check rejects
private panel imports in the independent views.

## Screen coverage and layout preview

These additions are available on the development branch and are outside
the released Theme API 1.2 contract. Import `AppLayoutProps`, `AuthLayoutProps`,
`BreadcrumbItem`, `LayoutLinks` and `useLayoutLinks` from the SDK.
Call `useLayoutLinks()` during setup. Pass its `home` and `dashboard`
destinations directly to Inertia Link. Iterate over the computed `settings`
list, translate each `title`, bind `href` and set `aria-current="page"` for the
active entry. `isActive(href, true)` matches descendants on path segment
boundaries and ignores query strings. Use `useNavigation()` for the main menu.

From `panel/`, run `npm test -- themeSdkCoverage` to check the
[screen inventory](../../panel/resources/js/themeCoverage.ts) and
[dependency report](../../panel/theme-private-imports.txt). Review changes
to props, routes, nested imports and actions before regenerating the report
with `npm test -- themeSdkCoverage -u`. Review the resulting diff in CI.
Static checks cannot establish workflow parity. A covered screen also needs
independent theme and behavior tests under [ADR 0066](../adr/0066-theme-sdk-screen-coverage.md).

### Phase 2 screen contracts (development preview)

Import all names below from `@proxmotion/theme-sdk`. The contracts are
additive source changes. Build against the matching checkout. The released
1.2 package does not include them. Compass demonstrates alternative markup
and omits some read-only detail such as charts and long installation examples.

| Page | Public contract |
| --- | --- |
| Dashboard | Create one `useDashboard(props)` with `DashboardProps`. Use `useSetupSteps(props)`, `dismissDashboardAlerts(alerts)` and `useRecentTasks({ get query() { return props.tasksQuery } })` for the checklist, ordered dismissals and task filters. Confirm the disk name before calling `forgetMissingDisk(disk, finish)`. Only absent disks qualify. |
| Help | `HelpProps` supplies setup and the optional documentation URL. Use `useHelp()` for ordered topics and `questionsFor(id)`. Keep each question ID on its element for search links. `useTemplateGuide()` tracks OS and Windows choices from the fragment and removes the listener on unmount. |
| Reports | `useReports(props)` exposes report destinations, filter choices and CSV links. `useReportCells()` formats typed rows. Render only tables supplied by Laravel. The download endpoint checks authorization. |
| Errors | `useErrorPage(props)` with `ErrorPageProps` provides translation keys, a nullable staff recovery link and a guarded retry for 500 and 503. |
| Appearance | Use `useLocale()` and `useAppearance()` with `screenLinks.appearanceSettings()` for the breadcrumb. |
| Notifications | `useNotifications(props)` initializes the selection from `NotificationsProps.selected`, including server defaults. Render both delivery warnings. Call `toggle(value, checked)` and `submit()`. |
| Profile | `useProfile()` exposes editable `form.name` and `form.email`, `submit()`, the nullable `verification` Link destination and the `sent` flag. Both settings forms expose `processing`, `errors` and `saved` on `form`. |

Use `screenLinks` for breadcrumbs and drill-down links, `overview` for
chart, storage health and task display helpers, `useFormatters()` for
localized values and `mergeClasses` for optional class overrides.

For example, replace route imports in a reports override with this pattern.
The CSV uses the applied filters even while a new selection is pending.

```vue
<script setup lang="ts">
import { useReports, type ReportsProps } from '@proxmotion/theme-sdk'
const props = defineProps<ReportsProps>()
const { csvHref } = useReports(props)
</script>

<template>
    <a v-for="table in tables" :key="table.key" download :href="csvHref(table)">
        {{ table.title }} · {{ $t('CSV') }}
    </a>
</template>
```

### Phase 3 infrastructure contracts (development preview)

The [Compass infrastructure pages](../../panel/themes/compass/pages/admin)
exercise six more page contracts. Use a matching source checkout. The API
1.2 release does not include these additions. Import the names below from
`@proxmotion/theme-sdk`.

| Props | What the view owns and how to call the SDK |
| --- | --- |
| `LocationEditorProps` | Retain the existing location editor and its discard and uncertain-write handling. Use `screenLinks.locations()` and confirm removal separately. |
| `ClusterListProps` | Call `useClusterList()` once for sync and timestamps. Bind the create dialog to `dialogOpen` and pass a null cluster and the live locations list to `useClusterEditor`. Link to `screenLinks.showCluster(uuid)`. |
| `ClusterDetailsProps` | Call `useClusterDetails(props)` once for refresh, range, sync, permission checks, template copy polling, capacity, node changes and storage toggles. Use `useClusterEditor(props, editOpen)` and `useIncomingMoves` for the separate credentials. Render both sets of permission results. Disable copying unless `canCopy` is true. |
| `NodeDetailsProps` | Use `useNodeDetails(props)` for live readings and `useNodeEvacuation` for the move dialog. Show refusals and individual results. Only enable submission when `canSubmit` is true. Confirm missing disks before calling `forgetMissingDisk`. Node editing and removal are on the cluster detail page. |
| `PlacementGroupsProps` | Call `usePlacementGroups(props)` and bind the editor to `form`. Select from `locationNodes` and the storages of `chosenNodes`. Changing location or node membership drops invalid selections. |
| `DriftsProps` | Pass the visible list and its ignored flag to `useDriftActions`. Use `choices(row)` and `resolve(row, action)`, disable actions while pending, and confirm the expected addresses before enabling anti-spoofing. Use `usePagination` on the open list. Compass filters the current page locally. |

The bundled themes no longer use `useNodeEvacuation`: their node page links to the evacuation
plan with `screenLinks.emptyNode(node)` and `screenLinks.emptyStorage(node, storage)`. The
composable stays for themes that kept their own dialog.

| Props | What the view owns and how to call the SDK |
| --- | --- |
| `BulkOperationListProps` | Call `useBulkOperationList(props)` for titles, status labels and pagination. |
| `BulkOperationPlanProps` | Call `useBulkOperationPlan(props)`. Show every refusal, bind `target`, `storage` and `routedConfirmed` (each plans again), ask for `phrase` when `needsPhrase` is true and submit only when `canSubmit` is true. |
| `BulkOperationProgressProps` | Call `useBulkOperationProgress(props)` once; it polls until nothing runs. Offer pause, continue, cancel and retry only when its flags allow them, and show `remaining` for an emptied node or storage. |

In the server list, `useBulkActions(list)` gives the links to those plans for the selected servers.

Use reactive getters when a parent replaces a nested prop during polling.
For example, a node override can connect the evacuation form as follows.

```ts
import { useNodeEvacuation, type NodeDetailsProps } from '@proxmotion/theme-sdk'

const props = defineProps<NodeDetailsProps>()
const { start, form, toggle, routedChosen, canSubmit, submit, results } =
    useNodeEvacuation({
        get node() { return props.node },
        get servers() { return props.evacuation.servers },
        get targets() { return props.evacuation.targets },
    })
```

Call `start()` before selecting servers. Bind the routing acknowledgement
to `form.routed_confirmed`. Changing destination clears the storage and
routing acknowledgement. Keep secrets out of history and local storage.
The cluster editors clear secret inputs on close. Render validation messages
from each form's errors and use its processing flag to disable repeat clicks.

After confirmation, call `infrastructureRemoval.location(uuid, finish)`,
`.cluster(uuid, finish)`, `.group(uuid, finish)` or `.node(node, finish)`.
Only a node with status `unknown` is eligible. The finish callback releases
the pending UI even on refusal. Laravel checks current dependencies and
sends the outcome through the panel toast. Keep the row until the server
returns an updated list.

### Phase 9 authentication and account security (development preview)

The six guest views use `useLogin`, `useConfirmPassword`, `useForgotPassword`, `useResetPassword`, `useTwoFactorChallenge` and `useVerifyEmail`. Bind inputs to the returned form, display its errors, disable submission while processing and call `submit()`. Use the reset page's original email and token. Call `toggleRecoveryMode()` to switch challenge methods. Never persist credentials or codes.

Only show passkey confirmation when the server supplies `hasPasskeys` and the browser supports it. Prioritize enrollment when `twoFactorRequired` is true.

Use `usePasskeyChallenge('login')` or `usePasskeyChallenge('confirm')` and invoke `verify` directly on a user click. Keep the password fallback visible. For account settings, use `useAccountSecurity`, `usePasskeyManagement` and `usePasskeyRegistration`. Respect the page's management flags. Call `useTwoFactorSettings(props)` once per settings screen. Its children can access the same state with `useTwoFactorControls()`. Bind the setup dialog to `open` and use `toggleCodes()` to show or discard recovery codes.

### Phase 8 administration (development preview)

Use `useAdministrators` for staff creation, `useAccessEditor` for an administrator's role, overrides and scope (`overrideOf`, `setOverride`), `useAccountActions` for disabling, enabling, two-factor reset and ending sessions (`ask` then `confirm`), and `useRoleEditor` with `groupPermissions` for roles. Show these controls only where the page props say `canManage`, `canManageRoles` or a row's `editable`; the server checks again. Bind the dialog to `dialogOpen` so closing it clears the password. `useBillingSystems` and `useWebhook` expose `newToken` and `newSecret` only for the matching system or endpoint. Offer `dismissToken()` and `dismissSecret()` and never persist these values. Use `useWebhookEditor` for endpoint creation and editing.

Render only the current category's fields with `usePanelSettings`. Images use `useBrandingImage` independently of the settings form. The pages of the mail server, S3 and SFTP use `useConnection(props)`; a saved secret is only named, never sent. For `useThemes`, pass the file change event to `inspect`. The core layout shows the verified publisher and digest and handles confirmation and cancellation. See [custom administrator clients](#custom-administrator-clients). Activate an available previous version to roll back. Use `useUpdates().commands` to show the selected channel and deployment commands. A failed release check suppresses the upgrade command.

Above the release list, render **Known vulnerabilities** from `useUpdates(props)`.
Translate `vulnerabilityStatus` when present and show `date(vulnerabilities.checked)`
when available, even after a failed check. For each item in `findings`, render
`packages` (name, version, ecosystem), `summary` as text, `label` and `tone`
in a status badge, and `id` as a link to `url`. Allow long names to wrap on phones.
When `fixed` is present, call `reviewFix(fixed)` to select the host channel and
target. Put `id="upgrade-review"` at the existing upgrade controls. Keep the
signed plan, preflight and password form in that flow. A null fix means no
fixed release is known. Include `component_checks` on the Monitoring form.

### Phase 7 server activity (development preview)

Call `useServerDetails` for KVM or `useContainerDetails` for LXC once at page setup.
The page owns task polling. Children read the same reactive tasks without starting another poll.

```ts
import {
    useContainerDetails,
    useServerTaskHistory,
    type ContainerDetailsProps,
} from '@proxmotion/theme-sdk';

const props = defineProps<ContainerDetailsProps>();
const { tab, tabs, busyReason, vmState, blocked, notice } = useContainerDetails(props);
const { stepRows, stepState, stepLabel, remaining } = useServerTaskHistory(props);
```

- Bind navigation to stable tab IDs. A supported link such as `?tab=tasks` takes precedence over the tab stored per server UUID in session storage. Tabs that become unavailable fall back to the overview.
- `busyReason` identifies queued or running work (`task`), application activity (`app`, KVM only), another server lock (`server`) or no lock (`null`). On LXC, `vmState` starts as `null` until live data arrives. Respect `blocked` and translate a non-null notice with `t(notice.label, notice.params)`.
- On KVM, `checkAgain` requests a verification. Wait for updated server data before reporting success. The end of the request only clears `verifying`.
- Render task steps with `useServerTaskHistory`. Select an eligible task in `failing` or `cancelling` and ask for confirmation before calling `markFailed` or `stopScript`. The controller clears stale selections. A queued operation still needs a final task result.
- Use `useServerFailure(props)` for the failure headline and retry hint. Render `useServerTaskAnnouncements(props)` in a polite live region in a component keyed by server UUID.
- For custom charts, `serverStatsChart` supplies `HISTORY_MS`, `linePath` and `nearestPoint`. Reuse the statistics subscription from `useServerStats` and release it when switching targets.

### Phase 7 resources and networking (development preview)

For KVM, mount each editor in a child keyed by the server UUID. Key per-address
editors by UUID and IP together. Pass reactive props so a new task can block
an already open dialog. The controller ignores submits to a changed target.
For example, mount this component for an active VM with `server.uuid`,
`resourceOptions` and `vmBlocked` as its server, options and disabled props.

```ts
import { useServerResources, type ServerResourcesProps } from '@proxmotion/theme-sdk';

const props = defineProps<ServerResourcesProps>();
const { form, open, openDialog, packageOptions, choosePackage, smallerDisk, submit } =
    useServerResources(props);
```

Open the editor before choosing a package. A selection fills the fields and still
allows overrides. Show the disk warning when `smallerDisk` is true. The existing
disk keeps its size. Use the form's errors and processing state during submission.

| SDK controller | What to render |
| --- | --- |
| `useServerAddresses` | Add, remove and select primary IPv4 and IPv6 addresses in one change. Use the pool choices and row errors supplied by the controller. |
| `useRemoveAddress`, `useReapplyAddresses` | Confirm removal of a secondary address or reapplication of the current addresses. Disable reapplication for an empty list. |
| `useServerHostname`, `useServerRdns` | Keep the hostname and reboot choice separate from the PTR per address. An empty PTR removes the record. |
| `useServerAntiSpoofing`, `useAntiSpoofingPrompt` | Show the address list when `offerAntiSpoofing` is true. Pass the submit callback to the prompt and disable while busy. |
| `useServerFirewall`, `useFirewallRuleEditor` | When `hasFirewall` is true, edit policy and ordered rules or apply a rule set in append or replace mode. Keep the editor mounted across tabs. |
| `useServerSshKeys` | For active guests pass `changingSshKeys` as changing and `vmBlocked || agentDown` as disabled. Compare managed and guest keys before adopting, adding or deleting keys. |

Use `useServerDetails` for `poolUrl(address)` and `canEditRdns(address)`.
The latter checks the address pool, falling back to the server network model
for older payloads. NAT pools cannot publish PTR records. The panel has no
NAT port-forwarding endpoint. LXC exposes resource values and address strings
for display only. Keep the KVM editors off the container page.

### Phase 7 applications, usage and recovery (development preview)

The KVM detail page owns task polling. Mount the editors below in children
keyed by server UUID, passing reactive props. A successful submit can mean
work has been queued. Read the refreshed tasks and inventory for the outcome.
The LXC detail payload does not supply these editors.

| Controller | How to use it |
| --- | --- |
| `useServerApps` | Pass the installations, eligible options, unavailable options and server UUID. Disable installation when inactive or the guest agent is down. Call `resetInputs` after changing the selection. Confirm upgrades, uninstallations and cancellations separately. |
| `useServerEntitlements` | Grant one of the offered paid apps or confirm revocation of an active right. |
| `useAppOutputs` | Render only the matching revealed app outputs. Keep passwords, file contents and action inputs out of persistent storage. |
| `useAppLog` | Pass the heading and log options plus the open ref. Bind the attempt selector to `selected` and the scrolling element to `view`. Closing clears the output. The controller stops polling on close or unmount. |
| `useServerUsage` | Show counted traffic and the capped percentage. A null percentage means no gauge. Use `toggleExempt` to change enforcement. |
| `useUsageHistory` | Pass `serverUuid` and bind `range` to the day, week, month or year selector. Use `points` for line series and `trafficBars` for buckets. Changing the target or range cancels the prior request. |
| `useServerSnapshots` | Disable while the VM is blocked or a backup is busy. Check available slots before creation. Rollback needs a matching hostname. |
| `useServerBackups` | Disable while the VM is blocked or a snapshot is busy. An empty schedule choice inherits the package setting. After termination only deletion of retained backups is available. |

For example, a custom restore dialog can use the public controller directly.

```ts
import { useServerBackups, type ServerBackupsProps } from '@proxmotion/theme-sdk';

const props = defineProps<ServerBackupsProps>();
const { items, startRestore, restoreOpen, restoreForm, restore, confirmsHostname } =
    useServerBackups(props);
```

Call `startRestore(backup)` on a restorable item, show the data-loss warning,
and bind the input to `restoreForm.confirm_hostname`. Enable submission when
`confirmsHostname(restoreForm.confirm_hostname, props.hostname)` passes.
Call `restore()` after explicit confirmation. For snapshot or backup deletion
ask separately before calling `remove(id, finish)`. The callback closes the
prompt when the request ends.

### Phase 7 lifecycle and access (development preview)

The Default KVM and LXC pages now use public SDK controllers. Compass
demonstrates independent markup for both, with representative editors.
Use the details controller once per page. Keep server-bound forms in keyed
children so changes of server discard their drafts. Pass reactive props
for availability, busy state and selections. The server authorizes every write.

```ts
import {
    useContainerDetails,
    useServerAccess,
    useServerPower,
    type ContainerDetailsProps,
} from '@proxmotion/theme-sdk';

const props = defineProps<ContainerDetailsProps>();
const { tab, blocked } = useContainerDetails(props);
const access = useServerAccess(props, tab);
const controls = useServerPower(() => ({
    server: props.server,
    power: props.live?.power,
    vm: props.live?.vm,
    busy: blocked.value,
}));
```

- Render a console link only for a non-null `consoleUrl`. The LXC
  `recoveryUrl` also requires a running, present, idle container.
  Open links in a new tab with `rel="noopener noreferrer"`. Console
  renderers and signed customer entry are covered in phase 10.
- Call `revealPassword()` on explicit request and `hidePassword()` when
  closing the display. Never persist the value. Leaving Overview, switching
  server, credential task changes and disposal invalidate pending results.
- Use `controls.available`, `choose`, `pending`, `confirm` and `cancel`
  for power actions. Bind `useServerRetry` to the server's retry capability.
- Use `useServerConfirmation` for `terminate`, `rebuild` or `trial-reset`.
  Mount only the actions offered for the current server. Provide the server
  UUID, hostname, warning as `description` and reactive disabled state.
  Call `openDialog()`, bind `form.confirm_hostname` and allow `confirm()`
  only while `canConfirm` is true. Changing the target invalidates the
  confirmation. LXC supports termination, with its own eligibility flag.
- Use `useContainerReinstall` for an eligible LXC archive and
  `useServerReinstall` for KVM templates, public keys and ordered apps.
  Both require typed hostname confirmation. Display form errors on refusal.
  `useServerReinstallLimit` controls billing reinstall limits and counters.
- KVM provides `useServerSuspend` with an open ref, `useServerUnsuspend`,
  `useServerPasswordReset` and `useServerScripts`. Respect agent and VM
  availability. Confirm the script and target before running it.
- Use `useServerMove` to choose a node or placement group and confirm
  routed traffic and hostname where required. Use `useServerDiskMove`
  for disk storage and `useServerMoveHistory` for recorded moves.
  `useServerActions` exposes the cluster link, storage labels, test-server
  toggle and completion of a move that the server reports as finishable.
  Never resubmit a queued action from the task refresh handler.

### Phase 6 server list and provisioning (development preview)

The [Compass server pages](../../panel/themes/compass/pages/admin/servers)
use the same public controllers as Default. Import these names from
`@proxmotion/theme-sdk`. Pass reactive page props to each controller once
in setup. Use `screenLinks` for destinations, including `createServer()`,
`adopt()`, `createBatch()`, `showBatch(uuid)` and `serverTasks(uuid)`.

- **List** — pass `ServerListProps` to `useServerList`. Use its filters,
  table selection and pagination. `powerOf(row)` returns undefined before
  the deferred read and for deleted servers, and null for unknown power.
  Pass the same list to `useBulkTermination`. Display the exact targets,
  warning and confirmation phrase before calling `confirm()`. Show each
  outcome and its task link or failure reason.
- **Create** — pass `ServerCreateProps` to `useServerCreate`. Render
  `WIZARD_STEPS` and bind `stepHeading` for focus. `submit()` advances the
  current step and queues provisioning on the final step. Use `go()` to
  revisit reached steps. Keep passwords and app inputs in the form only.
  For LXC show loading, failure and empty template states separately.
  Increment `reloadTemplates` to retry a failed template read.
- **Creation fields** — give `useServerPlacement`, `useServerIpv4` and
  `useOrderedApp` reactive option props and writable field refs. Pass
  placement, group, node and storage refs in that order, pool and address
  refs for IPv4, and app and input refs for the ordered app. Use
  `automaticFit`, `groupFit`, `nodeProblems` and `nodeStorages` for capacity
  hints. The panel rechecks availability when it reserves resources.
- **Adopt** — pass `ServerAdoptionProps` to `useServerAdoption`. Call
  `chooseCluster` for discovery. Confirm pool moves separately with
  `openPoolMove` and `submitPoolMove`. Use `openAdopt` and `submit` for an
  eligible VM. Show locks, pending moves, errors and the current VMID.
- **Internal notes** — pass the record's kind, UUID and `notes` to
  `useInternalNotes` on server, container, node and cluster pages. Render
  bodies as text, never as HTML. `canWrite` and `canDelete` control buttons.
- **Rights and limits** — pass the server UUID and `limits` to
  `useServerLimits`. Confirm before `reset()`. Offer `follow(row.key)` only
  where `row.canFollow` is true.
- **Seen inside** — pass the deferred `observed` prop to
  `useObservedAddresses`. `undefined` is still loading, `null` means the VM
  does not run, and `available: false` that the agent was silent.
- **Task details** — `useServerTaskHistory` also gives `actorLabel`,
  `taskDuration`, `taskFacts` and `taskChanges`. Older tasks have none.
- **Batch creation** — pass `ServerBatchCreateProps` to `useServerBatchCreate`.
  Call `review()` to check capacity. Show `summary`, `partial`, validation
  errors and preview failures. Request explicit confirmation before
  `submit()`. A changed form needs a fresh preview. The controller keeps
  the request UUID and discards stale capacity responses.
- **Batch progress** — pass `ServerBatchProgressProps` to
  `useServerBatchProgress`. The controller polls unfinished items.
  Show each item's status, error and task link. For a changed configuration
  offer `batch.newBatchUrl`. Call `retryItem(position)` only when the
  panel permits it and disable retries while processing.

### Phase 5 catalog contracts (development preview)

Import the following controllers from `@proxmotion/theme-sdk`. Create them in
setup with reactive props and keep one instance per page or keyed editor.

| Screen | Props and controller | Related actions |
| --- | --- | --- |
| VM and LXC templates | `OsTemplatesProps`, `useOsTemplates` | Show icons with `useOsIcon` and choose them with `useOsIconPicker`, or use `OsIcon` and `OsIconPicker` of the default theme (ADR 0114). Use `useOperatingSystems` for systems and versions, `useContainerTemplates` for archives and `useOsReleaseCheck` for verification. `catalogLinks` supplies section, script and server creation links. |
| Template scripts | `TemplateScriptsProps`, `useTemplateScripts` | Key each `useCustomScript` by UUID. Call the page's `follow` callback after a trial. `useGuestScriptRuns` loads output on demand. |
| Apps | `AppCatalogProps`, `useAppCatalog` | Keep archive imports and package inspection separate. `useAppSystems` saves eligibility changes immediately. |
| Recipe editor | `RecipeEditorProps`, `useRecipeEditor` | Call `switchTab('yaml')` before editing YAML. Check `yamlError`, server errors and draft validation before publishing. Close `trialOpen` to clear inputs. `diffFailed` distinguishes failed comparisons from empty diffs. |
| Package inspection | `AppPackageProps`, `useAppPackage` | Display the status, files and diff. Offer `install` only for an installable status. |

For a draft run on a server outside the test pool, display the warning and
bind the hostname input to `draftRun.confirm_hostname`. Disable submission
while processing or until `matches` is true. Call `draftRun.submit(close)`
with a callback that closes the confirmation. The controller retains the
request target and payload. Laravel verifies the hostname again.

Compass uses native text areas. Default calls `loadCodeEditor()` on mount
to load Monaco on demand. Both use the same script and recipe actions.

#### Packages

Use `usePackageCatalog(defineProps<PackageCatalogProps>())` once per page.
Call `openForm(null)` to create a package or pass an existing package to edit it.
Bind the editable fields to `form`, display `form.errors` and disable submission
while `form.processing` is true. The controller converts optional quotas and
clears the reinstall period when the limit is empty. Use `toggleGroup` and
`toggleTemplate` for restrictions. Confirm deletion before calling
`remove(uuid, finish)`. The panel checks dependencies on submission.

### Phase 4 network contracts (development preview)

Use the matching source checkout for these additions. The published 1.2
SDK predates them. All names below come from `@proxmotion/theme-sdk`.

| Page | Contract |
| --- | --- |
| IP pools | `IpPoolsProps` and `useIpPools()` supply the list and creation dialog state. Use `screenLinks.ipPools()` and `networkLinks.ipPool(uuid)`. Disable creation without a location. |
| IP pool details | Call `useIpPoolDetails(props)` once with `IpPoolDetailsProps`. It owns the breadcrumb, search, counts, page selection, bulk actions, address editing and reverse DNS actions. Use `usePagination(() => props.addresses)` for page destinations. |
| DNS providers | Use `DnsProvidersProps`, `useDnsProviders()` and `networkLinks.dnsProviders()`. Show the PowerDNS fields and connection test only for that driver. Disable test buttons while `pending` is set. |
| Firewall rule sets | Use `FirewallRulesetsProps`, `useFirewallRulesets()` and `networkLinks.firewallRulesets()`. Show the default policy, package dependencies and the remote access warning when `opensRemoteAccess` is false. |

For pool creation, call `useIpPoolEditor({ pool: null, locations, dnsProviders }, dialogOpen)`.
Use live getters for lists that may change. For editing, supply the current
pool, the details controller's locations and its `editOpen` ref. Keep the
location, IP version and CIDR fixed on edit. The network model remains
editable. Use the supplied add modes. Generating a whole network is only
available for IPv4 and only appropriate when the entire block belongs to
the operator. Display protected addresses and the server's reasons.

Use `toggleAll`, `toggleOne` and `runBulk` for current-page operations.
Selection clears when the server replaces the rows. Clearly distinguish
adding a list from `submitKeep()`, which removes unassigned addresses
outside the list across the **entire pool**. Pass the current row to
`removeAddress(row, finish)`. Laravel checks assignments and pending moves
again. Offer the CSV link only when `exportHref` is present. Call
`markApplied()` only after the operator has applied pending records manually.

A provider exposes `has_api_key` without returning the stored key. Leave the
password field blank to keep the current PowerDNS key. Never persist the
draft to history. Closing the dialog or switching away from PowerDNS clears
the typed key. Show field errors on failure.

For an independent rule editor, bind the same rules array to the form
and the ordered editing helpers. Read errors through a getter so a new
validation response replaces the old messages.

```ts
import { toRef } from 'vue'
import { useFirewallRulesets, useFirewallRuleEditor } from '@proxmotion/theme-sdk'

const { form, openForm, submit, opensRemoteAccess } = useFirewallRulesets()
const editor = useFirewallRuleEditor(toRef(form, 'rules'), {
    get errors() { return form.errors },
})
```

Use `add()`, `update(index, changes)`, `move(index, -1 | 1)`, `remove(index)`
and `rowErrors(index)`. Respect the 50-rule limit. Selecting ICMP clears
the port. Confirm deletion before calling `networkRemoval.pool`,
`.provider` or `.ruleset` with the UUID and a finish callback. Use that
callback to clear pending state. Keep the server's dependency feedback
and wait for the updated list before removing a row.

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
Dates use the time zone of *Panel settings > General* (`formatDateTime()`, and `formatDate()` with your
own `Intl` options). Next to a time from the server, use `serverNow()` instead of `Date.now()`: the
browser's clock may be wrong (ADR 0077).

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

### Phase 10 consoles (development preview)

Use `useKvmConsole(props)` for `console/Show` and `useLxcTerminal(props)` for `console/Terminal`. Bind `container` to the full-screen wrapper and `screen` to an empty, sized, stable display element. Keep the element mounted during loading. The SDK loads the renderer and its styles on demand. It owns sizing, inactivity, expiry and teardown. A replacement target needs a fresh ticket. Never log or persist console props.

Render `stateLabels[state]` through the translator. Offer `reconnect()` when `canReconnect` is true, `disconnect()` for a local close and `toggleFullscreen()` on a user click. Use the supplied `backUrl` only for staff. A null back URL means a customer console. Render only the server-provided hostname and support link, without admin navigation or subscriptions. On a connected recovery terminal, show the password reset and shell exit instructions.

For graphical consoles, bind `keyboard` to a selection from `keyboards`.
Use `typeText()` to send key presses or `sendClipboard()` to send Unicode
text to a supported guest clipboard. Translate `inputMessage` when present.

For example, a terminal view can bind its mount point and controls like this.

```vue
<script setup lang="ts">
import { useLxcTerminal, type LxcTerminalProps } from '@proxmotion/theme-sdk';

const props = defineProps<LxcTerminalProps>();
const { container, screen, state, stateLabels, canReconnect, reconnect } =
    useLxcTerminal(props);
</script>

<template>
    <main ref="container">
        <output>{{ $t(stateLabels[state]) }}</output>
        <p v-if="error" role="alert">{{ error }}</p>
        <div ref="screen" style="height: 75dvh"></div>
        <button :disabled="!canReconnect" @click="reconnect">{{ $t('Reconnect') }}</button>
    </main>
</template>
```

See the complete [KVM](../../panel/themes/compass/pages/console/Show.vue) and [LXC](../../panel/themes/compass/pages/console/Terminal.vue) examples for customer support, recovery and failure states.

### Phase 11 shared layouts and controls (development preview)

The [dependency report](../../panel/theme-private-imports.txt) covers 45
Inertia pages and 10 shared views. A private dependency in any of these
views fails the SDK coverage test. The check follows local imports. The
inventory also records the matching Compass view and interaction tests.

- Give the skip link a focusable target such as `<main id="main-content" tabindex="-1">`.
  Render the staff menu only for a non-null `useAuth().user.value`.
  `useNavigation()` provides the authorized groups. Pass them to
  `useMainNavigationGroups()` to attach the panel icons. Use
  `useLayoutLinks().sidebarOpen` for the initial sidebar state.
- Bind `useAccountMenu().profile` and `logout` to Inertia links.
  Render logout as a button and call `beforeLogout` on click to clear the
  prefetch cache. `useInitials()` supplies the avatar fallback.
- Mount one `useUnsavedChangesGuard()` per staff layout. Bind the prompt
  to `open`, call `leave()` on confirmation and `cancel()` on dismissal,
  including Escape. An editor registers its own dirty predicate with
  `useUnsavedChanges(() => form.isDirty)`. The guard ignores polling,
  prefetches and form submissions.
- Pass the existing `useServerList()` result to `useServerListToolbar(list)`
  so the toolbar shares page selection, filters and pending requests.
  `useGlobalSearch()` handles keyboard selection and grouped results.
- The internal `TypedConfirmDialog` now takes a server ID and operation
  in place of a route object. Use `useServerConfirmation(props)` with
  `terminate`, `rebuild` or `trial-reset`. Show the hostname separately,
  bind the input to `form.confirm_hostname` and disable submit until
  `canConfirm` is true. Changes to the server, hostname, operation,
  warning or eligibility invalidate the open confirmation.

See the [staff layout](../../panel/themes/compass/layouts/AppLayout.vue)
and [guest layout](../../panel/themes/compass/layouts/AuthLayout.vue)
for working examples. Build these preview contracts from the same checkout.
The published 1.2 SDK does not contain the new exports.

## Migrate from Theme API 1.0, 1.1 or 1.2

Theme source compatibility and deployment compatibility have different
rules. The theme's own version, panel release and Theme API are independent.

| What you have | What to do on a 1.3 panel |
| --- | --- |
| Source using the 1.0 contract | Leave `^1.0` in the source manifest and rebuild with the new panel. |
| Source using only the 1.1 SDK | Keep `^1.1` and rebuild. Existing exports are supported. |
| Source using forms, lists, formatting or bulk confirmation from 1.2 | Set `api` to `^1.2`. Include every parent in the checkout. |
| Source with theme settings | Set `api` to `^1.3`. A theme without `settings` needs no change and gets its parents' settings. |
| Compiled 1.0, 1.1 or 1.2 assets | Rebuild from source. Vite writes the exact API `1.3` into the output registration. Editing that file cannot update old code. |
| Signed 1.0, 1.1 or 1.2 package or a package for another panel release | Obtain a compatible rebuild signed for the exact target release and API. Inspect it before activation. A trusted key alone cannot make an incompatible package usable. |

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
  Use matching images and activate the build on *Manage panel themes*.
  Replacing a container discards any edits made inside it.
* **Native.** Build the production Dockerfile's `release` target with the
  same build argument, following the [archive workflow](../../.github/workflows/release.yml).
  Install the resulting archive with `install.sh --archive FILE`. The installer
  keeps `/opt/proxmotion/shared/.env` across upgrades and reuses an existing
  release directory for the same version. Keep the source checkout outside
  `/opt/proxmotion/releases`, where older releases are pruned.
* An upstream image or archive without the custom build serves default.
  Keep the custom sources and repeat the build for the target release.

`useSystemHealth()` supplies 30-second polling, localized observation times, safe translation replacements, status labels and tones for `SystemHealthProps`. The page requires unrestricted `system_health.view`; health sources expose structured observations rather than environment values or raw exception text.

`useErrorCenter()` and `useErrorDetails()` supply the error center (ADR 0073) for `ErrorCenterProps` and `ErrorDetailsProps`: filters, translated states, severities and sources, the explanation with its values filled in, and resolving or reopening an error for oneself. Render `summary` and `sample` as text, never as HTML: they come from Proxmox, guests and browsers. The error page (`ErrorPageProps`) gets an optional `reference` that finds the recorded error.
