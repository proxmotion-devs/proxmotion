# 63. Global search and quick navigation

- **Status:** Accepted
- **Date:** 2026-12-15
- **Builds on:** [ADR 0062](0062-live-server-search.md) and [ADR 0060](0060-code-based-panel-themes.md)

## Context

The header search from ADR 0062 finds a server from a support ticket.
An administrator investigating an incident may instead know a site name,
a node address or a network. Today they must first decide which page to
open. A query such as `istanbul` should surface matching servers, locations,
clusters, nodes and IP pools together. A query such as `backup` should also
offer a direct path to the backup settings.

## Decision

Extend the existing header search and mobile sheet with grouped suggestions.
Keep the server list as the full server search. Selecting a result only
navigates to a page. For example, **Create server** opens the wizard and
**Updates** opens the update page. Search never submits a form, changes
settings, starts an upgrade or executes a server operation.

### 1. Sources and destinations

| Group | Searchable fields | Destination |
| --- | --- | --- |
| Servers | All fields supported by ADR 0062 | Server details |
| Clusters | Name | Cluster details |
| Nodes | Name and recorded address | Node details, with the cluster shown for context |
| Locations | Name | Locations list focused on the matching row |
| IP pools | Name, network and recorded IP addresses | Pool details |
| Packages | Name | Packages list focused on the matching row |
| OS templates | Name, distribution and version | OS templates list focused on the matching row |
| Apps | Published name and slug | Apps list focused on the matching recipe |
| Administrators | Name and email | Administrators list focused on the matching account |
| Pages | Localized navigation labels, setting category names and curated aliases | Authorized page or creation wizard |

Reuse the server provider for assigned addresses. A matching address may
also identify its pool. Return each pool once. Match stored addresses and
network text literally. Arbitrary CIDR containment is outside this decision.

Some resources have no detail route. Add support for a validated `focus`
query parameter on their list pages before enabling those providers. Resolve
a public UUID or recipe slug within the caller's visible records, locate the
correct page, scroll to the row and highlight it without opening an editor.
If the record disappears, show the normal list and an unavailable message.
Never substitute the first row.

### 2. Request and response

Add a read-only `GET /admin/search?search=…` route named `admin.search`.
Use the existing admin authentication, verification and two-factor middleware.
Reuse the validation rules of ADR 0062. Trim input, return no groups below
two characters and reject invalid types or more than 100 characters with
HTTP 422. Share a 120 requests per minute per-administrator budget with
server suggestions, returning HTTP 429 on exhaustion.

A thin controller delegates to a search service in
`panel/app/Domain/Search/`. Each registered provider owns its authorized
query, matching rules, result projection and stable ordering. Adapt
`ServerSearch` from ADR 0062 without duplicating its predicates. Keep
`admin.servers.search` and its response shape for existing themes.
The global component sends one request per query, with no second request
to the server endpoint.

Example response for `backup` in English

```json
{
  "groups": [
    {
      "type": "page",
      "items": [
        {
          "key": "settings.backups",
          "label": "Backups",
          "context": "Panel settings"
        }
      ],
      "has_more": false
    }
  ]
}
```

Use a discriminated TypeScript union. A record key is its public identifier.
Server items also carry the VMID, panel status, node and relevant address
from ADR 0062. Map known types and page keys to Wayfinder routes in shared
frontend code. Ignore unknown types and keys. Never navigate to a URL
supplied by a record. Translate group headings, page labels, aliases and
announcements in English and Turkish. Match both English and current-locale
page terms, including `backup` and `yedek`. Preserve user-entered names.

### 3. Relevance and limits

1. Filter for access and visibility, then deduplicate by type and public key.
2. Rank exact matches before prefixes, then substrings. Preserve literal
   wildcard handling and exact numeric VMID matching from ADR 0062.
3. Sort within each group by rank, label and stable key. Order groups by
   their best match, breaking ties in the table order above.
4. Fetch at most one extra row beyond each provider's display limit.
   Allow eight servers and three items per other group. Give each matching
   group one slot before filling the remaining slots in group order.
   Show at most twelve selectable results overall. Mark a group with
   `has_more` when either limit hides matches. Avoid total-count queries.

Keep **View all server results** available with the original query. For
other truncated groups, offer a clearly labelled link to the relevant
resource list. Only promise filtered results where the destination supports
the same filter. A separate global results page is deferred.

### 4. Interaction and themes

Keep Ctrl+K, Command+K, the 250 ms delay, composition handling, cancellation
and stale-response protection from ADR 0062. Start with no selected option.
Arrow keys move across groups and skip headings. Enter opens the selected
item. With no selection, Enter retains the existing full server search.
Escape dismisses suggestions before closing the mobile sheet.

Use a labelled combobox with a grouped listbox, unique option IDs and an
announced result count. Keep navigation links outside the listbox. Provide
localized loading, empty, partial failure and retry states. If a provider
fails, mark the response incomplete and retain successful groups. If the
whole request fails, keep server form submission usable.

Share request handling, keyboard state and route resolution across themes.
Default provides the presentation and Harbor inherits it. Themes overriding
the header can keep server-only search or adopt the global component when
rebuilt. No theme API bump or billing API change is required.

### 5. Privacy and cost

- Apply destination policies before querying each provider and again on
  navigation. In particular, omit Themes unless `manage-themes` succeeds.
  Omit unauthorized groups, counts, aliases and failure indicators entirely.
- Use only fields visible to the caller. Restrict administrator lookup to
  users authorized to list administrators. Omit email from suggestion
  payloads. Never search setting values, credentials, tokens, guest output,
  private scripts or audit payloads.
- Return private, no-store JSON. Keep queries out of analytics and persistent
  browser storage. Redact query strings in deployment access logs where
  supported. Render record labels as plain text.
- Query the panel database and an allowlist of navigation entries only.
  Avoid per-result queries and calls to Proxmox or billing systems. Measure
  query plans, query counts and p95 latency on representative inventories.
  A row cap alone cannot bound the cost of substring matching.

## Alternatives and consequences

One endpoint keeps grouping, authorization and ranking consistent. Its
latency depends on the enabled providers. Separate browser requests per
group would multiply traffic and complicate cancellation. Downloading the
inventory would expose unnecessary data. Defer a dedicated search index
until measurements justify synchronization and access-control costs.

## Rollout and verification

1. Add the aggregator, servers, infrastructure detail routes and approved
   page shortcuts. Verify the existing server endpoint remains compatible.
2. Enable list-based providers as each destination gains row focus. Test
   pagination, stale identifiers and repeated names across clusters.
3. Test denied resources, literal wildcards, IPv4 and IPv6, ranking, caps,
   deduplication, throttling, partial failures and zero external requests.
4. Exercise keyboard, screen reader announcements, mobile dismissal and
   out-of-order responses in both themes and languages. Confirm that
   selecting a shortcut only navigates and never mutates a resource.
