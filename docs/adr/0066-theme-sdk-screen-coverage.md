# 66. Public Theme SDK coverage for every panel screen

- **Status:** Accepted
- **Implementation:** Phase 1 adds shared layout contracts, the [typed inventory](../../panel/resources/js/themeCoverage.ts) and the [coverage report](../../panel/theme-private-imports.txt). Phase 2 covers the seven pages below with public controllers, independent Compass views and [interaction tests](../../panel/resources/js/themeSdkPhaseTwo.test.ts). Phase 3 adds six infrastructure screens and [tests for their actions](../../panel/resources/js/themeSdkInfrastructure.test.ts). Phase 4 adds four network screens with [interaction tests](../../panel/resources/js/themeSdkNetworking.test.ts). Phase 5 covers all six catalog screens with [interaction tests](../../panel/resources/js/themeSdkCatalog.test.ts) and independent Compass views. Phase 6 covers the five server list and provisioning pages with [list interactions](../../panel/resources/js/themeSdkMatrix.test.ts), [creation and adoption tests](../../panel/resources/js/themeSdkProvisioning.test.ts) and [batch tests](../../panel/resources/js/themeSdkBatches.test.ts). Phase 7 starts with server activity, tab selection, statistics and notices for KVM and LXC, with [interaction tests](../../panel/resources/js/themeSdkActivity.test.ts). The second slice covers KVM resources, packages, hostname, IPv4 and IPv6 address changes, anti-spoofing, per-pool rDNS eligibility, firewall and SSH keys with [management tests](../../panel/resources/js/themeSdkManagement.test.ts). NAT is a network model with restricted rDNS. Port forwarding has no admin endpoint. LXC retains its read-only resource and address summary. The third slice adds KVM app operations, entitlements, outputs, live logs, quota and history, snapshots, backups, schedules and restores with [SDK interaction tests](../../panel/resources/js/themeSdkOperations.test.ts). The final slice covers lifecycle commands, console launch and temporary password access with [lifecycle tests](../../panel/resources/js/themeSdkLifecycle.test.ts) and independent Compass [VM](../../panel/themes/compass/pages/admin/servers/Show.vue) and [container](../../panel/themes/compass/pages/admin/servers/ShowContainer.vue) views. Phase 8 covers the six administration and panel screens with independent Compass views and [interaction tests](../../panel/resources/js/themeSdkAdministration.test.ts). Phase 9 covers authentication and account security with [interaction tests](../../panel/resources/js/themeSdkAuth.test.ts) and independent Compass forms. Phase 10 covers both [console views](../../panel/themes/compass/pages/console) through a shared session lifecycle, lazy noVNC and xterm adapters and [interaction tests](../../panel/resources/js/themeSdkConsole.test.ts). All 45 pages are covered. Phase 11 covers all 10 shared views with [interaction tests](../../panel/resources/js/themeSdkShared.test.ts) and [independent layouts](../../panel/themes/compass/layouts). The coverage gate rejects incomplete rows and private dependencies.
- **Date:** 2026-12-16
- **Builds on:** [ADR 0060](0060-code-based-panel-themes.md), [ADR 0064](0064-theme-sdk-and-behaviour-separation.md) and [ADR 0065](0065-theme-sdk-forms-tables-and-utilities.md)
- **Baseline:** Proxmotion 0.1.10-beta.11, Theme API 1.2

## Context

A theme author can replace any Vue page today. Replacing a complete workflow
can still require private route builders, screen modules and handlers buried
in Default components. For example, the location editor supports create and
edit through the SDK, while the page still imports the delete route. A theme
can display VM details through the SDK but cannot yet implement every action
on the VM's tabs through that contract.

At the baseline, [Default](../../panel/themes/default/pages) has 45 Inertia
pages and [screens](../../panel/resources/js/screens) has 43 matching page
modules. Password confirmation binds routes in the view. Appearance composes
controls and imports its breadcrumb route. Neither needs a new module just
to make the counts match. The [public entry](../../panel/resources/js/theme-sdk/index.ts)
already provides 18 composables. None of these counts measures complete
behavioural coverage.

## Decision

A theme must be able to replace any panel page, including its dialogs,
tabs, menus and empty or failure states, using the documented SDK, Vue,
Inertia presentation primitives and the theme's own UI. The same rule
applies to app, auth and settings layouts and shared controls. The proof
is a working replacement with no private panel imports.

Keep the existing page names, Inertia responses, Laravel controllers and
theme resolver. Default remains the complete reference UI and recovery
theme. Harbor may deliberately reuse Default presentation. An inherited
view or a wrapper around Default cannot serve as evidence that a theme
can implement the underlying behaviour independently.

### 1. Contract boundary

| Owner | Responsibility |
| --- | --- |
| Laravel | Authorization, validation, allowed transitions, concurrency, audit, queued work and the shape of data returned to this actor. |
| Frontend core | Inertia props, Wayfinder, request payloads and errors, navigation destinations, deferred reads, subscriptions, polling and disposal. |
| Public SDK | Named, typed access to screen state, supported actions, capabilities, translated feedback and destinations. Maintain one public import path, `@proxmotion/theme-sdk`. |
| Theme | Layout, accessible markup, icons, focus and keyboard handling, responsive behaviour, local display preferences and any visual dependencies it ships. |

Keep implementations near their domain under `resources/js/screens` or in
shared composables. Export explicit types and adapters. Do not re-export
whole private modules, ORM records, a generic request client or the route
tree. Use existing 1.2 contracts where the behaviour matches. A read-only
screen can use typed props, shared context and destinations without a new
composable. A complex screen can have several focused action controllers.

The page creates its controller once and shares it with children. An
action that depends on a server takes the existing screen context or a
reactive target. It must not create another details controller. Keep the
existing `useServerDetails`, `useServerList` and `useBulkTermination` call
patterns valid. A dedicated LXC controller owns container capabilities.
Never infer them from the presence of KVM controls.

Provide typed breadcrumb, tab, pagination, download and external navigation
destinations. Support links and native forms through bounded descriptors
when a composable is unnecessary. A theme can ask to perform a named action
and supply editable fields. The controller selects the method, route,
target and allowed payload. Keep route-specific details, raw router calls,
direct HTTP, polling and socket clients outside migrated views.

### 2. Inventory and delivery order

Phase 1 establishes the inventory, tests and shared layout contracts.
The following paths are relative to `panel/themes/default/pages`, without
`.vue`. Each row gives the minimum scope for its phase. Inventory every
action reachable from children as well. A phase can span multiple PRs.
Existing SDK support is the starting point for each row.

| Phase | Page | Required behaviour |
| --- | --- | --- |
| 2 | `admin/Dashboard` | Counts, ranges, alerts, setup progress, refresh and drill-down links. |
| 2 | `admin/Help` | Setup state, help topics, contextual links and search destinations. |
| 2 | `admin/reports/Show` | Report selection, filters, typed columns and authorized CSV downloads. |
| 2 | `errors/Show` | Status, translated recovery actions and safe guest navigation. |
| 2 | `settings/Appearance` | Locale, appearance, saved preferences and settings navigation. |
| 2 | `settings/Notifications` | Event choices, defaults and save feedback. |
| 2 | `settings/Profile` | Profile edits, verification state and available account actions. |
| 3 | `admin/locations/Index` | Finish the 1.2 editor pilot with deletion, dependency failures and list links. |
| 3 | `admin/clusters/Index` | Connections, credential edits, checks and synchronization. |
| 3 | `admin/clusters/Show` | Membership, health, sync feedback and node actions. |
| 3 | `admin/nodes/Show` | Capacity, storage and disk health, maintenance and removal guards. |
| 3 | `admin/placement-groups/Index` | Membership, eligible nodes and storages, dependency checks. |
| 3 | `admin/drifts/Index` | Filters, observed differences, resolution choices and task outcomes. |
| 4 | `admin/ip-pools/Index` | Network model, pool creation and deletion restrictions. |
| 4 | `admin/ip-pools/Show` | Address generation, reservations, assignment state and per-address actions. |
| 4 | `admin/dns-providers/Index` | Driver-specific fields, masked credentials and changes. |
| 4 | `admin/firewall-rulesets/Index` | Policies, ordered rules, validation and dependencies. |
| 5 | `admin/packages/Index` | Resources, quotas, placement and template restrictions. |
| 5 | `admin/os-templates/Index` | Operating systems, mappings, clone choices and verification. |
| 5 | `admin/os-templates/Scripts` | Script editing, ordering, drafts, trials and results. |
| 5 | `admin/apps/Index` | Recipe listing, eligibility, import, export and lifecycle actions. |
| 5 | `admin/apps/Edit` | Drafts, versions, validation, trial runs, logs and publishing. |
| 5 | `admin/apps/Package` | Package inspection, differences, installation and removal. |
| 6 | `admin/servers/Index` | Finish filters, power reads, selection, individual links and bulk outcomes. |
| 6 | `admin/servers/Create` | Placement, guest type, resources, networking, apps and validation. |
| 6 | `admin/servers/Adopt` | Discovery, conflicts and adoption confirmation. |
| 6 | `admin/servers/bulk/Create` | Batch inputs, per-row errors and duplicate prevention. |
| 6 | `admin/servers/bulk/Show` | Progress, per-item results, available retries and server links. |
| 7 | `admin/servers/Show` | All VM tabs, notices, dialogs and lifecycle actions. See section 3. |
| 7 | `admin/servers/ShowContainer` | LXC resources, templates, power, credentials, tasks, recovery and terminal access. |
| 8 | `admin/users/Index` | Staff management, account state and protected actions. |
| 8 | `admin/billing-systems/Index` | Integrations, token scopes, one-time display and revocation. |
| 8 | `admin/webhooks/Show` | Configuration, secrets, deliveries and retry controls. |
| 8 | `admin/settings/Edit` | Every category including branding, uploads, secrets and defaults. |
| 8 | `admin/Themes` | Inspection, installation, activation, updates, rollback and recovery. |
| 8 | `admin/Updates` | Version, release channels, availability and deployment-specific instructions. |
| 9 | `auth/Login` | Password and passkey login, remember choice, recovery and errors. |
| 9 | `auth/ConfirmPassword` | Password and passkey reauthentication and intended destination. |
| 9 | `auth/ForgotPassword` | Reset request and existing disclosure-safe feedback. |
| 9 | `auth/ResetPassword` | Token-bound reset, validation and sensitive field cleanup. |
| 9 | `auth/TwoFactorChallenge` | TOTP and recovery code modes, retry and cancellation. |
| 9 | `auth/VerifyEmail` | Verification status, resend and sign-out. |
| 9 | `settings/Security` | Password rotation, two-factor enrollment, recovery codes and passkeys. |
| 10 | `console/Show` | KVM console, staff and signed customer entry, expiry, idle and disconnect. |
| 10 | `console/Terminal` | LXC terminal, recovery mode, sizing, expiry and disconnect. |

### 3. Complex and sensitive workflows

Split phase 7 into independently reviewable slices. Start with read state,
stable tab identity, task history, busy reasons, statistics and notices.
Then cover resource and package changes, addresses, NAT, rDNS, firewall and
SSH keys. Follow with apps, logs, usage, snapshots, backups and restores.
Finish with power, suspension, retry, rebuild, reinstall, moves, termination,
password reveal and console launch. Verify KVM and LXC separately against
their own supported operations. A queued request and a completed task are
different states. One page owns task refresh. Children consume that state
and release any statistics subscriptions when their target changes.

Apply these rules throughout the phases.

- Reuse the [1.2 form and confirmation rules](0065-theme-sdk-forms-tables-and-utilities.md).
  Preserve explicit submissions, dirty edits, validation, duplicate prevention,
  target invalidation, server denials and per-item outcomes. Never retry an
  uncertain write automatically. Ignore late results from a previous target.
- Distinguish absent deferred data, denied access, empty results and failed
  reads. Clear confidential values on close, identity change and unmount.
  Keep secrets out of history, storage, logs, toasts and shared SDK state.
  Never add secret props just to make a theme easier to implement.
- Keep authentication challenges and passkey ceremonies in core. Preserve
  browser gesture requirements, cancellation and fallback methods. Guest
  and error screens must work without staff context or admin subscriptions.
- Keep noVNC and xterm behind a core adapter. A view supplies a mount element,
  layout and controls. Core owns connection setup, sizing, expiry, disconnect
  and disposal. Load renderer code and styles only when needed. In particular,
  do not re-export the current terminal module with its top-level CSS import
  from the SDK entry. Test a null grant, expired grant, target change and
  unmount. A customer console must never acquire admin navigation or actions.
- Themes run trusted JavaScript in the page. The SDK is not a sandbox.
  Authorization and signed package verification remain mandatory.

### 4. How coverage is measured

In phase 1 add a typed inventory beside the SDK tests. Seed it from the
table above. For each page record its phase, props, shared dependencies,
read states, actions, public exports, replacement fixture and test paths.
Use three states: `private`, `partial` and `covered`. Audit current screens
before assigning a baseline. Track layouts and cross-page controls separately.
Include forms and handlers inside nested components, dynamic imports, layout
metadata, breadcrumb links, upload and download paths and conditional tabs.

CI compares the inventory with the page files resolved by
[the app bootstrap](../../panel/resources/js/app.ts). Reject unlisted pages,
duplicates, orphan entries and coverage regressions. New pages and new actions
ship with public contracts and tests. Renaming a page updates the inventory
and migration notes in the same PR. Report covered pages over the current
total, plus outstanding actions by phase. Missing actions keep a page partial.

A page counts as covered only when all of the following hold.

1. A typed consumer can render every supported state and invoke each allowed
   operation through documented exports. No private imports are needed for
   types, link construction, labels, layout data or action dispatch.
2. Default uses those contracts, including its action-bearing children.
   Test an independent replacement for the page with its own markup. Keep
   small fixtures in tests and representative examples in Compass. A fixture
   must exercise behaviour, not just import a type or render Default.
3. Extend [the import guards](../../panel/theme-sdk.test.ts) to follow local
   helpers, aliases, re-exports and dynamic imports. Separate approved UI
   dependencies from private core code. Reject direct requests and route
   construction in replacements. Test a deliberately invalid fixture.
   Retain side-effect-free SDK imports and avoid pulling unrelated editors
   and console engines into the initial login bundle.
4. Compare navigation, submitted fields, disabled actions, failures and
   cleanup with the real screen. Use Vitest for state and interaction,
   vue-tsc for contracts and Laravel feature tests for actual authorization
   and validation. Include denied and stale requests wherever applicable.
5. Document the public surface and migration example in the
   [theme guide](../guides/panel-themes.md). Include the remaining private
   dependencies in the PR until the page qualifies.

### 5. Phase 11 and release policy

Require every current page, shared layout and cross-page control to pass
the gates above. At the baseline that means 45 of 45 pages and no remaining
private actions. Build Default first, then Harbor and Compass. Exercise
English and Turkish, light and dark, keyboard navigation and narrow layouts.
Verify direct visits, reloads, history, SSR hydration where enabled, theme
switches, forced Default recovery and incompatible signed packages. Run
the shared deployment checks for Docker and native artifacts. Record which
console and provisioning tests used fakes and which ran against real systems.

Keep PRs independently buildable. A proposed first additive release is API
1.3. Publish completed groups in compatible minor releases if needed. Each
release documents its actual coverage and required source range. Update the
builder, runtime, manifests, packer checks and tests together. Preserve
1.2 exports, inputs and semantics. Breaking changes require a major version
and migration plan. Rebuild assets and re-sign packages for the exact target
release. This proposal alone makes no runtime or version change.

#### Phase 11 verification (2026-12-18)

- The [coverage report](../../panel/theme-private-imports.txt) records 45/45
  pages and 10/10 shared views. The import graph for the inventory has no
  private dependencies. The source preview retains the 1.2 build API.
- Default, Harbor and Compass built in that order and passed the common
  asset check. Default and Harbor passed 496 frontend tests each with two
  skipped per theme. Compass passed 168 SDK and theme tests. Type checking,
  formatting and lint passed.
- Headless Edge used local production assets and simulated Inertia responses.
  Each theme passed English/light at 1280 px and Turkish/dark at 360 px.
  Checks covered direct login, reload, keyboard navigation to password
  recovery, history traversal, SSR hydration, staff skip links and Ctrl+K.
  SSR checks used the compiled render function without starting a server.
- Laravel tests used fixture builds and signed packages for permissions,
  switching, rollback, forced Default recovery and incompatible versions.
  Console and provisioning interactions used test doubles. No live Proxmox
  host or billing service participated.
- The isolated installer upgrade and recovery suite passed with simulated
  services and Docker commands. The shared asset check ran locally. The
  Docker panel, nginx and native archive build targets still need the
  image workflow because Docker was unavailable on the verification host.
  No API release or package signing is part of this implementation.

## Alternatives and consequences

Re-exporting all screen files is quick but exposes internal request shapes,
unstable names and eager dependencies. Copying Default into another theme
duplicates behaviour and masks missing contracts. A universal CRUD layer
cannot express console grants, passkeys or staged provisioning reliably.

Domain adapters and replacement fixtures add maintenance work. In return,
themes can replace screens incrementally, with a measurable compatibility
contract and a fallback during migration. A fully standalone resolver,
a theme CLI, per-theme settings, marketplace distribution, new panel features
and billing module UIs are separate decisions. No new dependency, database
migration or public billing endpoint is proposed.
