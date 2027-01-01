# ADR 0115 — Panel modules

- **Status** Phase 1 (§8) built on 2026-12-30 for [#546](https://github.com/proxmotion-devs/proxmotion/issues/546).
  The maintainers included it in 1.1.0-rc.5. Phase 2 follows in §8 and the [author guide](../guides/extensions.md#dashboard-widgets-schedules-and-feeds).

## 1. What a module is

An extension (ADR 0109) reads devices and has no pages of its own. A **module** adds pages and routes to the panel: a
report, a provider's own screen, an integration. Both travel in the same signed package and go through the same
installation, catalog, update, rollback and removal. A package may be one of them or both.

Nothing changes for device extensions: the contract of `collect()` and its process stay as they are.

## 2. The module answers, the panel decides

- **Backend.** A module's PHP runs in the separate process of ADR 0109 §3, once per request: no database, files, network,
  commands, environment or Laravel. It asks the panel for what it needs through `Panel`, and the panel checks each call.
- **Frontend.** A module brings built static files (Vue or anything else). They run in a sandboxed `iframe` without the
  panel's origin, so they cannot read the panel's pages, cookies or CSRF token. They talk to the page around them, and
  that page calls only the module's own routes.

A module can therefore never do more than the administrator who uses it, and never more than its manifest declares.

## 3. Manifest

The extension API becomes `1.1`; panels with API 1.0 refuse such a package. With `module`, the keys `connection` and
`requests` may be left out together; then the package has no devices.

```json
"module": {
    "permissions": ["servers.view", "nodes.view"],
    "routes": [
        { "name": "report.show", "method": "GET", "path": "/reports/{id}" },
        { "name": "note.save", "method": "POST", "path": "/notes", "manage": true }
    ],
    "pages": [
        { "key": "overview", "path": "/", "title": { "en": "Overview", "tr": "Genel bakış" }, "entry": "ui/overview.js", "style": "ui/overview.css", "nav": true }
    ]
}
```

- `permissions`: the panel permissions its services need, from the list in §5. Shown before installation; a new version
  that asks for more needs the same approval as new requests of an extension.
- `routes`: at most 50. `method` is GET, POST, PUT, PATCH or DELETE. A path has fixed segments of `[a-z0-9-]` and
  parameters `{name}`, each matching `[A-Za-z0-9_-]{1,64}`. Two routes may not match the same request. `manage` needs
  `modules.act` (§4); every route that is not GET must have it.
- `pages`: at most 20. `path` is `/` or fixed segments. `entry` is a JavaScript module and `style` a stylesheet of `ui/`.
  `nav` puts the page into the menu.

Package paths grow by `ui/` with `.js`, `.css`, `.svg`, `.png`, `.webp`, `.woff2` and `.json`, at most eight levels deep.

## 4. Addresses and who may open them

| Address | What |
|---|---|
| `/admin/modules/{extension}/{path?}` | a page of the module inside the panel's layout |
| `/admin/modules/{extension}/-/api/{path}` | a route of the module, JSON only |
| `/admin/modules/{extension}/-/frame/{page}` | the document in the frame |
| `/module-files/{token}/{file}` | its files from `ui/`, compared with the package's list |

New permissions: `modules.use` opens pages and GET routes, `modules.act` calls routes with `manage`. Owner and System
administrator hold both by default. All routes sit behind the usual `auth`, `verified`, `2fa`, `admin.permission`
and `admin.scope`. Browsers send no session cookie with what a frame without an origin loads, so its files carry a
`token` in the address instead: encrypted, for one user, extension and version, valid for eight hours, and checked against
the user's present rights each time. The files hold no data of the panel.

A disabled, uninstalled or revoked extension, one with changed files and one that does not fit the panel answer 404 on
every address at once. All but one with changed files vanish from the menu too: the menu is on every page, so it reads
only the manifest in the database and not the files. The panel looks this up on each request; nothing is registered in Laravel.

## 5. What a module may ask the panel for

An Owner selects nodes for each extension. The default is empty. Inventory is restricted
to those nodes, their servers and their parent clusters and locations, even for Owners.
Each call also checks three things: the manifest lists the permission, the user holds it, and the records are in the user's
resource scope. Phase 1 has:

| Call | Permission |
|---|---|
| `servers(filters, page)`, `server(uuid)` | `servers.view` |
| `nodes()` | `nodes.view` |
| `clusters()` | `clusters.view` |
| `locations()` | `locations.view` |
| `user()`: name, language and the permissions the module declared | none |
| `store->get/put/delete/list` | none; `put` and `delete` only from routes with `manage` |

Answers are written by name from a fixed list of columns, never whole models, and never hold secrets, tokens, passwords,
notes or a customer's billing identifiers. `store` keeps JSON values for the module in the panel's database: a key of
at most 100 characters, 64 KB per value, 1,000 keys and 8 MB per administrator per module. Legacy shared entries have no owner and cannot be read by a module. Uninstalling keeps the values with the history of the devices;
deleting the history deletes them.

A request may take 15 seconds and 100 calls. A body may have 256 KB, an answer 2 MB. A module that crashes or
is too slow answers 502 with a readable text; the panel goes on. Each call of a `manage` route is audited as
`module.route_called` with module, route and result, never its body.

## 6. The frame

The document is written by the panel: a root element, the module's style and entry, and a small bridge
(`resources/extensions/frame.js`). It is served with

- `sandbox allow-scripts allow-forms` in the frame and in the policy, so the origin is opaque even when opened directly;
- a policy that allows scripts, styles, images and fonts only from this module's own address and `data:` images, no inline
  or evaluated scripts but the bridge, `connect-src 'none'`, `form-action 'none'`, `base-uri 'none'` and
  `frame-ancestors 'self'`. The policy of the panel's page keeps the frame from being sent to another site.

The bridge gives `window.proxmotion`:

- `ready` — a promise of `{ page, locale, dark, theme: { css variables }, user }`;
- `request(method, path, body?)` — calls a route of this module and resolves with its status and JSON;
- `navigate(path)` — another page of this module; `resize(height)`; `toast(type, text)`.

Messages carry a channel made for this frame (`MessageChannel`), not `*` broadcasts. The page around it checks shape and
size of every message, builds the address itself from the module's key, and refuses paths with `..`, `//`, a scheme or a
backslash. Texts from the module are shown as text, never as HTML.

## 7. Not chosen

- **Laravel packages with free routes and controllers**, as Blueprint does for Pterodactyl: one line could read
  `APP_KEY`, every Proxmox token and every root password, and a fatal error or a slow query would take the panel down.
  Anyone who needs that can keep a fork; it cannot be offered with one click in a hosting company's control plane.
- **Vue components of a module inside the panel's own page:** they would run with the administrator's session.
- **Raw database access:** see §5; `store` covers a module's own data.

## 8. Phases

1. Manifest, routes, pages, menu, the services of §5, the frame, guide and sample module.
2. Private plain-text dashboard widgets, one hourly POST route per module under an approving Owner,
   and named GET feeds at fixed public HTTPS addresses. Schedules and individual feeds require
   version-specific approval. The panel checks the administrator and package before running the handler.
3. [Module SDK 1.0](../guides/module-sdk.md) adds per-module role restrictions, context navigation,
   one-use setup jobs, private additive migrations and billing reports. A report needs a published route,
   Owner approval for that version, both token scopes and ownership of the server on an approved node.
   The token cannot act as an administrator. Server changes stay with the panel's existing controls.

## 9. Lifecycle and authority

A module may declare a parameterless management POST as `onConfigure`. The Owner explicitly requests it
on a save. The queued job receives no user input. It claims a single approval and rechecks the current
account, package and permissions. A later save supersedes outstanding work. Disabling a module blocks
future dispatch and clears pending setup. Already completed actions remain recorded.

Role lists restrict module use even for Owners. A null list preserves the original permission checks,
an empty list grants no access. Role membership cannot widen the selected node list. The panel controls
notification delivery from the activity log. Setup runs, hourly runs and management requests record
the outcome without module data. Private migrations add missing keys atomically and leave older data
available across rollback. No module receives DDL or native application access.

## 10. Bounded events, notices and SDK completion

The module may explicitly declare a completed-task event capability. The
broker returns a recent, bounded page of named task facts for one server
whose current node and recorded task node are both permitted. It never
returns task inputs, diagnostics, actors or credentials. Poll through
the existing approved hourly route. This avoids coupling core task
completion to a third-party handler. A manifest expansion needs the
same approval as an added outbound request.

A management route may emit either of two declared notice codes. The
broker rechecks the installed version and role, applies a per-user and
module hourly limit and writes a fixed activity entry. Delivery uses
existing operator settings. Modules receive neither arbitrary outbound
webhook access nor arbitrary message templates.

The SDK guide enumerates the requested native integration mechanisms
and their supported alternatives. The scope of #546 is complete within
this sandbox contract. Native application packages, database access and
unrestricted core mutations are outside the contract because they
cannot enforce resource and administrator isolation.
