# 65. Theme SDK contracts for forms, tables and shared utilities

- **Status:** Accepted
- **Implementation:** All six phases are implemented in source. See the [theme guide](../guides/panel-themes.md#forms-lists-and-formatting-in-12) for the 1.2 contracts and migration steps.
- **Date:** 2026-12-15
- **Builds on:** [ADR 0064](0064-theme-sdk-and-behaviour-separation.md)
- **Theme API:** 1.2, additive to 1.1

## Context

Theme API 1.1 lets themes replace the dashboard, server details and several
shared controls. A theme author replacing a list or an editor still has to
read internal modules to understand which values are editable, which rows
are eligible and when to discard a pending confirmation.

Three existing examples define the initial scope.

- [Locations](../../panel/resources/js/screens/admin/locations/Index.ts)
  uses one Inertia form for create and edit. Opening a record resets its
  defaults and errors. The controller chooses the Wayfinder route.
- [Servers](../../panel/resources/js/screens/admin/servers/Index.ts) combines
  a draft search, applied filters, deferred power data and page-local bulk
  selection. A status filter takes precedence over the terminated flag.
- [Pagination](../../panel/themes/default/components/admin/Pagination.vue)
  extracts previous and next links from a Laravel paginator in a Vue view.
  A theme rendering compact controls must currently repeat this logic.

The [1.1 form conventions](../guides/panel-themes.md#forms-and-resource-actions)
describe how these interactions should work. This proposal makes the common
parts available as typed, headless contracts before migrating more domains.

## Decision

Keep `@proxmotion/theme-sdk` as the only public import path. Expose small
composables for reusable presentation behaviour and typed results from
screen controllers for operations that depend on a resource. A theme may
render a form as a drawer, a table as cards, or pagination as two links.

Laravel owns authorization, validation, concurrency and queued operations.
Screen controllers own routes, payloads, eligible targets, confirmation
rules and the interpretation of the response. The SDK adapts existing
Inertia and Vue state. Themes own layout, focus, accessible markup,
keyboard interaction, local column visibility and translated labels.

### 1. Public surface

Import the following additions through `@proxmotion/theme-sdk`.

| Contract | Ownership and behaviour |
| --- | --- |
| `ThemeForm<Values>` | A screen supplies editable `values`, read-only `isDirty`, `processing`, `errors` and `error`, plus `submit()` and `reset()`. Keep the existing Inertia form as the single source of truth. |
| `ThemeFilters<Filters>` | The list controller supplies an editable `draft`, read-only `applied`, `pending`, `apply()` and `reset()`. The screen maps supported filters to the URL. |
| `usePagination(source)` | Accept a reactive getter for `links`, `current_page` and `last_page`. Return read-only previous, numbered or gap entries, next, current page and visibility. |
| `useDataTable(source)` | Derive visible rows, stable keys, empty state and optional page selection. A screen provides the key function and eligibility predicate. No selection controls when selection is absent. |
| `ThemeConfirmation` | A controller exposes a pending action, named targets, translated warning keys, optional typed input, `canConfirm`, `confirm()` and `cancel()`. Reuse the existing action's submission state. |
| `useFormatters()` | Adapt existing number, percent, capacity, traffic, rate and date helpers to the active locale. Keep units explicit and preserve null semantics. |

Publish the types consumed by these contracts through named exports.
Accept reactive props, refs or getters. Expose derived data as read-only
refs and retain writable bindings only for intentional edits. Instantiate
each controller once in the owning page and pass it to child views.
A wrapper around a bundled page leaves ownership with that page.

For the pilots, expose `useLocationEditor()` and
`useServerList(props)` with their public input and return types. The
editor owns create and edit. The list owns search, filters, page links
and selection. Pass the list to `useBulkTermination(list)` for confirmation, submission and individual task links.
These pilots do not promise SDK coverage for every resource operation.

### 2. Forms and errors

The screen opens an editor with defaults for one target. Reset restores
those defaults and clears validation for that editing session. Preserve
the screen's existing unsaved-changes guard. A refresh of the same record
must not silently replace dirty input. Switching records clears the old
errors and sensitive values once the user has resolved any dirty-state
prompt. A late callback from the old session cannot update the new one.

`submit()` accepts no URL, HTTP method or arbitrary payload. The controller
selects the typed route, serializes only allowed fields and suppresses a
second submission while pending. A cancelled visit before start leaves the
form usable. Keep entered values and the dialog on validation failure.
Expose field messages by their Laravel keys, including dotted array paths,
and a separate summary for errors without a matching control.

A successful redirect may still carry an error toast. Check the operation's
confirmed outcome before closing the form or changing its defaults.
Render localized server messages as text. Use a translated fallback for
transport errors. Associate invalid inputs with their messages and focus
the first invalid control or summary. Never retry a write automatically.
After an uncertain outcome, refresh the target before offering a retry.
Do not persist credentials or revealed values in remembered form state.

### 3. Tables, filters and pagination

Use Laravel's current page as supplied. Render an ordinary empty result
separately from loading, failure and deferred values that have yet to
arrive. For example, an absent power sample must not turn an active VM
into a stopped VM. Preserve stable public UUIDs across refreshes.

Use the paginator's own destinations and preserve scroll. Map previous
and next to translated labels, ignore HTML in labels and render gaps or
null links as inert text. Hide pagination for a single page. Preserve
applied filters in page links. A changed filter starts at page one.
Browser Back and Forward restore the confirmed filters and page. Preserve
draft input across unrelated partial refreshes.

For the server pilot, trim search on submission, omit empty parameters,
and send `terminated=1` only without a status filter. Preserve the existing
explicit search submission. Sorting and page-size controls are available
only when a screen supplies matching server support. Sorting one page of
a remote collection cannot establish the order of the whole collection.

Select eligible rows on the current page only. Expose none, some and all
states, including a disabled select-all when none are eligible. Drop
ineligible or missing keys after a refresh. Clear selection and pending
bulk choices on page or applied-filter changes. Never expand a pending
choice to include rows that arrived later.

### 4. Confirmations, feedback and live tasks

Preserve the distinction between immediate, ordinary confirmation and
typed confirmation actions. The domain controller binds a choice to the
action and exact target IDs. Invalidate it when a target, relevant name,
required phrase or eligibility changes. Recheck before sending. Keep
hostname matching and the translated bulk phrase distinct. Laravel
revalidates the submitted confirmation. Cancelling a choice cannot undo
an accepted task.

Keep `useServerPower` compatible with 1.1. Reuse shared confirmation logic
only where its semantics match. Reuse the existing flash listener, action
errors, task progress and statistics lifecycle. A form accepting a queued
operation displays the task outcome separately from request completion.
Each bulk result retains its own task link or failure reason. Avoid a
second toast listener, polling loop or socket subscription per view.

### 5. Formatting

Adapt [format.ts](../../panel/resources/js/lib/format.ts) and
[useDateTime](../../panel/resources/js/composables/useDateTime.ts).
Preserve the existing distinction between bytes and MiB, byte and bit
rates, percentages and traffic. Keep zero distinct from missing data.
Recompute localized output on locale change. Use UTC until mount and the
browser time zone afterwards. Keep raw values available for comparisons.

## Delivery and acceptance

Each phase includes TypeScript checks, focused Vitest tests and a working
consumer. The existing bundled implementation remains usable throughout.

| Phase | Deliverable | Exit check |
| --- | --- | --- |
| 1. Types and formatting | Public contracts, import guards and formatter adapters. | English and Turkish examples cover zero, missing values, rates, rounding and date hydration. |
| 2. Pagination and filters | Adapt the shared paginator and server list query state. | Test gaps, disabled links, filter precedence, page reset, partial refresh and history navigation. |
| 3. Tables and selection | Bind the server list to the shared selection model. | Table and card views agree after page changes, eligibility changes and deferred updates. |
| 4. Forms | Adapt the location editor and its validation feedback. | Test create, edit, dirty reset, duplicate clicks, dotted errors, rejection, manual retry and late responses. |
| 5. Confirmation and tasks | Apply shared rules to a typed confirmation and the existing bulk flow. | Test changed targets, mismatched input, partial success, independent server denial and one task owner. |
| 6. Integration and release | Exercise Default, Harbor and independent Compass overrides. Update the guide, examples, compatibility checks and deployment builds. | All three builds pass interaction tests in both languages and appearance modes. Check keyboard and narrow-screen use, signed package rejection and Default recovery. |

The builder accepts source ranges `^1.0`, `^1.1` and `^1.2`. The runtime,
packer and signed package checks require the exact compiled API 1.2.
The Compass toolbar and pager use public contracts. The integration suite
checks all three themes across both locales and appearance modes.
New consumers of these additions declare `^1.2`. Compiled assets must be
rebuilt for the target API and signed packages for the exact panel release.
An incompatible active theme falls back to Default.

## Alternatives and consequences

A shared visual component library would make consistent styling easier
but would constrain independent layouts. A generic CRUD client would
duplicate Wayfinder and let each theme reconstruct validation and target
rules. Keeping all helpers private would continue to duplicate pagination
and selection behaviour across themes.

The chosen approach adds contracts and compatibility tests to maintain.
Start with the two pilots and generalize only behaviour they demonstrate.
Full server lifecycle, infrastructure and catalog migrations, theme
settings, standalone themes and developer tooling remain separate decisions.
No new dependency, database migration, billing API or transport is needed.
