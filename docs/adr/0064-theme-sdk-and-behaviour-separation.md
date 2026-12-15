# 64. Theme SDK and separation of panel behaviour from presentation

- **Status:** Accepted
- **Implementation:** Phases 1–9 provide source types, import checks, reactive panel context, navigation, search, admin alerts, dashboard, server details, power controls, live server statistics and shared action errors. The [form conventions and resource inventory](../guides/panel-themes.md#forms-and-resource-actions) describe the remaining migration work. Default, Harbor and the opt-in [Compass example](../../panel/themes/compass) share interaction tests. Theme API 1.1 includes [migration and recovery instructions](../guides/panel-themes.md#migrate-from-theme-api-10) and exact deployment checks.
- **Date:** 2026-12-15
- **Builds on:** [ADR 0060](0060-code-based-panel-themes.md), [ADR 0062](0062-live-server-search.md) and [ADR 0063](0063-global-search-and-quick-navigation.md)

## Context

A theme author can already replace any Vue view or add private components.
Replacing a view can still mean copying behaviour that must remain consistent
across themes. In the current panel, server details use `useShow` to manage
task polling, but `PowerControls.vue` decides which actions need confirmation
and submits the request. `AlertBell.vue` sends dismiss and restore requests.
`ServerQuickFind.vue` uses shared search state but navigates to additional
lists itself.

An author building a different header or power menu needs the same actions
without importing Default's markup or following internal file moves. The
panel must also avoid starting a second poller when a theme wraps a page.

## Decision

### 1. Provide a public source entry point

Expose `@proxmotion/theme-sdk` through the panel build. Resolve it to
`panel/resources/js/theme-sdk/index.ts` in Vite, Vitest and TypeScript.
Resolve SDK modules before theme overrides. Only the documented named
exports and their published types form the SDK. Keep implementation files
under the existing screens, composables and libraries where practical.
The entry point must have no module-level requests, subscriptions or mutable
session state.

Ship the SDK with the panel source. Authors compile against the checkout
they target. No separate npm installation, runtime plugin loader or second
copy of Vue is required. Keep the existing theme resolver, relative imports
for private components and `@default/` for wrapping a bundled view.

### 2. Assign each responsibility to one owner

| Owner | Responsibilities |
| --- | --- |
| Laravel | Authorize each request, validate inputs, enforce state transitions, queue operations and audit changes. |
| Frontend core | Resolve Wayfinder destinations, send requests, track pending and error states, coordinate confirmations, cancel stale work and manage polling or subscriptions. |
| SDK | Expose typed inputs, reactive state and explicit actions. Document lifecycle, nullable values, error handling and required user interactions. |
| Theme | Choose layout, icons, styling, button order, menus and dialogs. Render translated labels, warnings and errors. Own local focus, keyboard bindings and accessibility markup. |

A theme may implement entirely new components. It may keep local UI state
such as an expanded menu. It must not need to reconstruct request URLs,
copy server eligibility rules or maintain its own task polling loop.

### 3. Keep the SDK headless

Default and Harbor must use the same public SDK as third-party themes for
every migrated capability. A new theme can implement those capabilities
entirely under `panel/themes/<id>/`. It may render its own Vue components,
inherit views or wrap Default. No SDK export requires a component library,
stylesheet, icon set or dialog implementation. Theme dependencies still
follow the project's licensing and build rules.

```text
Theme views and private components
    ↓ documented imports
@proxmotion/theme-sdk
    ↓ typed adapters
Frontend core (screens, composables, libraries)
    ↓ Inertia, Wayfinder, HTTP and realtime clients
Laravel (authorization, validation, domain services and queued work)
    ↓ existing Proxmox client
Proxmox VE
```

Imports flow down this diagram. Reactive data and results flow back to
views through the documented contracts. Keep the existing implementation
directories. Extract shared infrastructure into `resources/js/core/` only
when more than one capability needs it. Avoid a second store, transport
or event bus solely for the SDK.

Organize the following areas inside one SDK. These are responsibilities
and potential internal directories, not independently versioned packages
or supported deep imports.

| Area | Responsibility |
| --- | --- |
| `screens` | Typed page inputs, derived data, tabs, filters and refresh. |
| `actions` | Eligible operations, submission, cancellation and outcomes. |
| `forms` | Editable values, dirty state, submission and field errors. |
| `navigation` | Authorized menu entries, search, links and destinations. |
| `state` | Ownership and lifetime of shared reactive data. |
| `events` | Task progress, polling and realtime subscription cleanup. |
| `auth` | Current staff identity and capabilities supplied by Laravel. |
| `branding` | Public panel name, logos, colours and support details. |
| `i18n` | Locale selection, translations and replacements. |
| `appearance` | Light, dark and system preferences and resolved mode. |
| `feedback` | Alerts, confirmations, notices and recoverable failures. |
| `types` | Explicit page, action, state and error contracts. |
| `utilities` | Shared formatting for dates, units and resource values. |
| `theme` | Public theme metadata and supported capabilities. |

### 4. Define the first release boundary

The following exports form the minimum Theme API 1.1 scope. Each ships
with its input and return types, examples and tests.

| Export | Behaviour exposed to themes |
| --- | --- |
| `useGlobalSearch` | Query, grouped suggestions, loading and partial failures, selection, retry, dismissal, opening an item or group and full server search. Preserve the request limits and fallback in ADR 0063. |
| `useAdminAlerts` | Active and dismissed alerts, counts, pending changes, dismiss and restore actions. |
| `useServerStats` | One shared statistics stream per Vue app and server UUID. Release the channel, pending read and timers when its last consumer leaves. |
| `useServerPower` | Eligible actions, target identity, confirmation state, warnings, submission state, errors and cancellation of an unsubmitted choice. |
| `useDashboard` and `DashboardProps` | Existing dashboard screen state, scope, range and refresh lifecycle. |
| `useServerDetails` and `ServerDetailsProps` | Existing server screen state, tabs, busy state and task tracking, adapted from `useShow`. |
| `useBranding` | Read-only public branding already shared with the current page, including name, colour and image URLs. |

Use explicit exports to avoid collisions between screen modules with names
such as `Props` or `useShow`. Expose read-only derived state and writable
inputs only where the contract calls for editing. Pass reactive props or
getters so Inertia updates remain visible. Preserve existing translations,
appearance preferences and validation messages.

For example, a custom `pages/admin/servers/Show.vue` can supply the shared screen state to
its own components. This illustrates the 1.1 API.

```vue
<script setup lang="ts">
import { useServerDetails, type ServerDetailsProps } from '@proxmotion/theme-sdk'
import ServerOverview from '../../../components/ServerOverview.vue'

const props = defineProps<ServerDetailsProps>()
const { busy } = useServerDetails(props)
</script>

<template>
    <ServerOverview :server="props.server" :busy="busy" />
</template>
```

Create each screen controller once in the owning page's setup. Pass it to
children via props or scoped injection. A wrapper rendering the bundled
page leaves ownership with that page. Dispose timers, listeners and pending
reads on unmount or target change. Desktop and mobile presentations of one
search share one controller. Never share a user's state across requests.

The roadmap also covers server creation, resource changes, networking,
firewall rules, reinstallations, backups, snapshots, apps, moves, SSH keys
and console sessions. Infrastructure lists, storage, templates, DNS,
placement, panel updates and theme management can follow independently.
These areas enter the public API only after their contracts are tested
and documented. The module list above does not promise an export for
every screen in 1.1.

### 5. Preserve action safety

For power controls, the theme calls `choose(action)`. Start follows the
existing immediate path. Actions that currently require confirmation
produce a pending choice tied to the server UUID and action. The theme
must display the affected server, warning and explicit confirm and cancel
controls. Only `confirm()` may submit a pending choice. Clear it when the
target changes, the action becomes unavailable or the user cancels.
Prevent repeated submission while a request is pending. Surface rejection
and restore usable controls on failure. Closing a dialog cannot cancel
an already queued operation.

The SDK is a convenience for trusted frontend code. A signed theme runs
with the administrator's browser privileges. Keep authorization, validation
and concurrency checks on the server even if a theme bypasses the SDK.
Never expose Proxmox credentials, signing keys or additional confidential
page data through this interface. Keep the billing API unchanged.

### 6. Deliver in reviewable phases

Keep each pull request independently buildable. Add tests and migrate the
relevant bundled views alongside each capability. The final integration
phase checks the combined result. The release gate applies to the first
set in section 4, with other screens following the same sequence later.

| Phase | Work | Exit check |
| --- | --- | --- |
| 1. SDK foundation | Inventory behaviours, define the entry point, type exports and dependency rules. | Vite, Vitest and TypeScript resolve the same entry point. Importing it starts no work. |
| 2. Panel context | Expose branding and reuse existing identity, permission, appearance and translation state. | Changing locale or appearance updates a custom view without a duplicate store or additional credentials. |
| 3. Header | Adapt navigation, global search and alerts. | A custom header can search, navigate, dismiss and restore alerts without Default components or direct HTTP calls. |
| 4. Screens | Adapt dashboard and server details. Document how server list links and filters enter those screens. | Reactive prop replacement updates the rendered target without stale state. |
| 5. Actions | Move power eligibility, confirmation and submission into shared code. | A custom dialog passes the same safety tests as Default. |
| 6. Live updates | Verify ownership of tasks, polling and realtime subscriptions. | Wrapping or switching screens never duplicates work or leaves subscriptions behind. |
| 7. Forms and resources | Document the form and error conventions used by migrated actions. Record remaining CRUD screens for later work. | A rejected action displays the server error and allows a safe retry. |
| 8. Bundled themes | Check Default, Harbor and a minimal independent theme together. | All three use the public entry point for migrated capabilities and pass the interaction tests. |
| 9. Release | Publish examples, migration guidance and compatibility tests. | Complete the acceptance criteria before advertising API 1.1. |

### 7. Version the public contract

The SDK follows the theme API independently of the panel release number.
Compatible fixes keep the current API level. Additive exports and optional
fields advance its minor version. Removing an export, introducing a required
input or changing an existing action's meaning requires a new major version
and migration guidance.

1. Publish the additive SDK as theme API **1.1** once these contracts pass.
   Update the build API in `panel/theme.ts`, runtime registration in
   `ThemeBuild` and signed package validation in `ThemePackages` together.
   Test the packer and both deployment builds against the same API value.
   Existing source manifests declaring `^1.0` remain buildable. Themes
   requiring SDK exports declare `api: "^1.1"` so older builders reject them.
2. Keep exact panel-version and built API checks for signed packages. Rebuild
   and re-sign for the target release. Preserve forced Default recovery and
   fallback for incompatible builds.

Do not remove existing entry points during this migration. An SDK release
does not automatically update a third-party override. Document which
capabilities each migrated view uses in the [theme guide](../guides/panel-themes.md).

## Alternatives and consequences

Copying complete Default components gives authors a quick start but spreads
fixes across unrelated themes. Exporting every internal module would make
ordinary refactoring a compatibility risk. A separate npm package adds a
release process before the contracts have been exercised by two themes.

A small public entry point limits the compatibility commitment. Maintaining
adapters and testing custom views adds work. Keep a dependency check for
the migrated modules so the SDK cannot import theme views and migrated
actions cannot quietly move back into bundled Vue templates.

## Acceptance criteria

- Build Default, Harbor and a minimal custom theme using only documented
  SDK exports for the migrated actions. Type-check examples and reject
  an incompatible manifest before activation.
- Verify search cancellation, routing, partial failures and keyboard
  selection, plus alert dismissal, restoration and error handling.
- Verify power confirmation, cancellation, changing targets, unknown power
  state, duplicate clicks, rejected requests and task completion. Exercise
  server-side denial independently of any disabled button.
- Mount, update and unmount a wrapped server page. Observe one task poller
  and one subscription per required stream, with no activity after disposal.
- Check branding, English and Turkish, light and dark modes, desktop and
  mobile layouts. Verify signed package rejection and Default recovery.

## Deferred decisions

A full component contract catalogue, CLI scaffolding, a component playground,
panel health checks and cross-version binary compatibility need separate
decisions. This decision covers the source SDK and the first behaviour
extractions only.
