# 62. Live server search in the admin header

- **Status:** Accepted
- **Date:** 2026-12-15

## Context

Staff often have only a hostname, an IP address or a service ID from a
support ticket. Today `ServerQuickFind.vue` submits the text to the Servers
page. Opening a known server requires a second navigation. Default and
Harbor both use this component, including its mobile search sheet.

The Servers page loads up to 50 records, related data and task indicators.
It also defers power state lookups. Repeating that work while someone types
would be expensive and would interrupt the current page.

## Decision

### 1. Live server search

Show up to eight matching servers under the desktop input or inside the
existing mobile sheet. Keep the current page and its form state intact
until the administrator chooses a destination.

- Keep Ctrl+K and Command+K. Focus the visible input, opening the sheet
  first on narrow screens.
- Trim the query. After two characters and 250 ms without another edit,
  request suggestions. Wait for input composition to finish. On each edit,
  clear the selection and invalidate earlier results immediately.
- Show hostname, VMID, node, panel status and a relevant IP address when
  available. Prefer the matching address. Panel status describes the
  stored server record and does not imply a live power check.
- Start with no selection. Arrow keys move through results. Enter on a
  highlighted result or a click opens that server by public UUID. Otherwise
  Enter submits the existing list search, including one-character searches.
  An empty submission opens the unfiltered list. Keep **View all results**
  available even if suggestions fail.
- Escape closes suggestions and returns focus to the input. A further
  Escape closes the mobile sheet. Dismiss on outside interaction or
  navigation. Clear pending timers and abort outstanding requests on
  dismissal, navigation and unmount. Ignore late responses, including
  errors, using the identity of the current request.
- Use an accessible editable combobox with a listbox, active descendant,
  visible focus and announced loading, empty and failure states. Keep the
  full-list link outside the listbox. Translate all labels and announcements
  into English and Turkish.

### 2. Shared server matching

Extract the existing predicates from `ServerController::index` into
`App\Domain\Servers\ServerSearch`. Both callers must use the same literal
substring matching for hostname, VM name, billing service ID, billing
customer ID and assigned IP addresses. Escape SQL wildcards with
`Like::contains`. Also match an all-digit query against the exact VMID.

Apply the same access and default visibility rules as the unfiltered
Servers page before ranking or limiting. Keep explicit status and terminated
filters, pagination and existing ordering on the full list. For suggestions,
rank exact matches first, then prefixes, then other substrings. Break ties
by hostname and server ID. Return each server once, even when multiple
addresses match. Keep distinct servers with identical VMIDs or billing IDs.

### 3. Admin endpoint

Register `GET /admin/servers/search?search=…` as `admin.servers.search`
before the resource route so `search` cannot bind as a server UUID.
Use the same staff middleware and authorization as the list. Validate
the trimmed string in a FormRequest and enforce a limit of 120 requests per minute
per administrator. Reject non-string or over-100-character input with HTTP 422.
Missing or shorter queries return an empty data array without a server
lookup. Return HTTP 429 when throttled.

Return private, non-cacheable JSON. For example, a search for `web` might yield

```json
{
  "data": [
    {
      "uuid": "a33ab630-0ef8-4cae-bd10-e12bb6222f50",
      "hostname": "web-01.example.org",
      "vmid": 101,
      "node": "node-1",
      "address": "192.0.2.10",
      "status": "active"
    }
  ]
}
```

Allow null node and address values when unavailable. Return only these
fields. Billing identifiers can match without appearing in responses.
Avoid logging raw searches in application telemetry and redact the query
from access logs where possible. Use bounded database queries without
per-row lookups, total counts, Proxmox calls or deferred power checks.
The public billing API remains unchanged.

### 4. Theme integration

Follow [ADR 0060](0060-code-based-panel-themes.md). Put request lifecycle,
selection and navigation in `resources/js/composables/useServerQuickFind.ts`.
Use Wayfinder for search, list and detail routes. Keep presentation in
`themes/default/components/admin/ServerQuickFind.vue`. Harbor inherits it
and can style it independently. Existing themes with their own component
can adopt the composable when rebuilt. No theme API change is required.

## Consequences and alternatives

A small HTTP request after typing stops keeps suggestions current enough
for navigation. A WebSocket subscription would add connection and update
handling for a one-shot lookup. Downloading the server inventory would
expose unnecessary data and scale poorly.

Limiting output does not bound the cost of substring matching. Measure
query plans and latency on representative inventories before choosing
indexes or a separate search service. Keep ordinary form submission usable
during slow responses, failures and throttling.

## Verification

- Test authorization, default visibility, literal wildcards, IPv4 and IPv6,
  numeric IDs, duplicate VMIDs across clusters, ranking, deduplication,
  response fields, the eight-result cap, throttling and zero Proxmox calls.
- Test debounce timing, out-of-order responses, clearing and reopening,
  keyboard selection, fallback submission, mobile focus and cleanup.
- Check both bundled themes in both languages and color modes. Verify
  that results remain visible above page content on narrow screens.

## Future phase

Global search across nodes, clusters, IP pools, templates, packages, apps
and settings requires a separate decision on resource permissions, ranking
and grouping. Phase one introduces no cross-resource results or commands.
