# 67. Roles, resource scopes, per-user themes and an append-only audit trail

- **Status:** Accepted
- **Date:** 2026-12-21
- **Replaces:** the rule of [ADR 0007](0007-billing-only-no-client-panel.md) §1 that every panel user is an administrator with every right. Everything else in ADR 0007 stands: there are still no customer accounts.
- **Brief:** master roadmap #209, Appendix A (from #191).

## Context

Every panel account can do everything: power, console, reinstall, terminate, change settings, create billing tokens and add administrators. A hosting company with several staff members needs to limit each one to:

- the operations they may perform (permissions);
- the part of the infrastructure they may see and act on (resource scope).

The audit log records `user_id`, `api_token_id`, the action, a morph subject, the address and properties. Once a user or a server is deleted, an entry no longer says who acted on what. The `user_id` foreign key is nulled on deletion, and nothing stops code from changing or deleting entries.

The theme (ADR 0060) applies to the whole panel. Administrators want to choose their own.

Existing protections must stay:

- `ServerPolicy` and its state rules;
- the `theme_admins` restriction on theme packages;
- the billing API's token scopes and billing-system isolation (ADR 0008).

The billing API is not affected by this ADR. Its tokens act for a billing system, never for a staff member.

## Decision

### 1. Accounts, roles and permissions

1. **Permissions** are a fixed catalogue in code: the `App\Enums\Permission` enum, one value per operation, such as `servers.view`, `servers.power.start`, `servers.reinstall`, `servers.console`, `servers.password.reveal`, `servers.terminate`, `servers.move`, `clusters.manage`, `settings.manage`, `users.manage`, `roles.manage`, `audit.view`, `audit.export` and `themes.manage`. Every value has an English label and a group for the UI. A permission is either:
   - **scoped**: it acts on infrastructure and is limited by the user's resource scope; or
   - **global**: it changes something every location shares, such as panel settings, billing systems and tokens, users and roles, the catalogue (packages, OS templates, apps, firewall rule sets, DNS providers), themes and updates. A global permission is effective only for users with unrestricted scope (§2.2). This prevents a scoped user from changing what other locations use.
2. **Roles** (`roles` table: uuid, name, description, `permissions` JSON list, `is_system`, `is_owner`) are created, edited, copied and deleted from *Administrators → Roles*. Each user has exactly one role (`users.role_id`, nullable). A user without a role has no permissions.
3. **Built-in roles**, all editable except Owner:
   - **Owner** (`is_owner`): every permission, present and future, and every resource. Its permissions cannot be edited and denies do not apply to it. It cannot be deleted.
   - **System administrator**: everything except users, roles, audit retention and updates.
   - **Technical support**: view servers and statistics, start and reboot, tasks. No delete, reinstall, console, passwords or settings.
   - **Network administrator**: view servers; addresses, rDNS, firewall, IP pools and DNS providers.
   - **Read only**: every `*.view` permission.
   - **Auditor**: `audit.view`, `audit.export` and every `*.view` permission.
4. **Per-user overrides**: `users.permissions_allow` and `users.permissions_deny` (JSON lists). Effective permissions = Owner ? all : (role ∪ allow) − deny. A deny always wins.
5. **Default deny.** Every route of the `admin.` group is mapped to permissions in one place (`App\Http\Authorization\RoutePermissions`), keyed by route name. The `admin.permission` middleware runs on the whole group. It answers `403` for a route without a mapping. A test lists every admin route and fails when one has no mapping. Routes whose permission depends on a parameter use a resolver: `servers.power` maps `{action}` to `servers.power.<action>`. Controllers and policies check again where one route does several things, for example a resource change that touches CPU, memory and disk.
6. **Policies stay the state layer.** `ServerPolicy` still decides whether the server's state allows the operation. Effective access = permission AND scope AND state.
7. **Escalation rules**, enforced server-side in `App\Domain\Access\AccessGrants`:
   - Nobody changes their own role, overrides, scope or active state.
   - A user grants, through roles or overrides, only permissions they hold effectively, and only scope inside their own.
   - Only Owners assign the Owner role, edit Owners, or edit a role assigned to someone they could not edit.
   - API tokens, console tickets and scripts never carry staff permissions. Creating a token needs the global `billing.tokens.manage`. Running a custom script needs `servers.scripts.run`. Editing scripts needs the global `os_templates.manage`, because a script runs as root on every server of its template.
8. **The last active Owner is protected.** Disabling an Owner, changing their role or deleting them runs in a transaction that locks the active Owner rows (`lockForUpdate`) and refuses when none would be left. Two concurrent requests cannot both pass.
9. **Existing installs keep working.** A migration creates the built-in roles and makes every existing user an Owner. `proxmotion:install` makes the first administrator an Owner. Administrators created later start without a role and with an empty scope, so they can sign in, set up 2FA and see nothing until someone grants access.

### 2. Resource scopes

1. **A scope** is stored per user:
   - `users.scope_all` (boolean) for unrestricted access;
   - `user_scopes` rows (user, `scope_type` location | cluster | node, id, `effect` include | exclude).
2. **Effective nodes**: unrestricted users and Owners reach every node. For others, the effective nodes are the nodes of included locations, clusters and nodes, minus the nodes of excluded ones. Excludes always win. An empty scope reaches nothing. Choosing a location includes its future clusters and nodes, because the set is computed from the current tree on each request. Choosing a node never opens its siblings.
3. **What is in scope:**
   - a node, if it is effective;
   - a cluster or location, if it has an effective node or is included itself (an empty location can still be managed);
   - a server, storage, network bridge, node disk, template copy or task, through its node;
   - an IP pool or placement group, through its location.
   Packages, OS templates, apps and other catalogue entries are global and readable with their `*.view` permission. Their per-node details (template VMIDs per node, a pool's addresses) are filtered to the scope.
4. **`App\Domain\Access\AccessScope`** holds the effective sets for one request. It is built once per request and cached by user and `users.access_version`. It gives Eloquent scopes (`Server::query()->visibleTo($scope)`, and the same for nodes, clusters, locations, pools and tasks) that every list, search, autocomplete, dashboard figure, alert, report, CSV export and Inertia prop uses.
5. **Direct requests get 404.** The `admin.scope` middleware runs after route model binding. It answers `404` for any bound model outside the scope, so an out-of-scope identifier looks like a missing one. A permission refusal for an in-scope object is `403`.
6. **Moves and placement.** Creating a server, automatic placement included, considers only effective nodes. A move needs the source and the target in scope. After a move, access follows the server's new node. Servers ordered in a batch are placed in the scope their administrator has when each one starts, and none starts once they may no longer create servers.
7. **Broadcasts and console.**
   - The `admin.servers.{server}` channel authorises only users with `servers.view` and the server in scope.
   - Console tickets need `servers.console` and scope when issued.
   - The console proxy's heartbeat checks the issuing user again, so an open console ends once access is revoked.
   - Live caches (`LiveMetrics`) stay global; what is read from them is filtered by the scope.
8. **Notifications.** Email alerts (ADR 0044) about a resource go only to administrators who have it in scope and hold the matching `*.view` permission.
9. **Invalidation.** Every change to a user's role, overrides, scope or state, and every change to a role, increments `users.access_version` for each affected user. The next request then sees the new rights. Disabling a user, or *End sessions*, also increments `users.session_epoch`. The session stores the epoch it was opened with, and `admin.permission` signs out a session whose epoch is behind. Tasks already queued run to the end: a task was authorised when it was requested, and stopping half-done provisioning is worse. A retry or cancel is checked again.

### 3. User management

*Administrators* lists each user's role, scope summary, 2FA status, last sign-in time and address, creation date and creator, and active state. It allows to:

- create, edit, disable and enable users;
- set the role, overrides and scope (a Location › Cluster › Node tree with search, select all, clear all and exclusions, and a preview of the effective access);
- reset 2FA, which forces setup at the next sign-in;
- end all sessions;
- show the user's activity history.

Disabled users cannot sign in, and their sessions end (§2.9). New columns: `users.disabled_at`, `users.created_by_id`, `users.last_login_at`, `users.last_login_ip`.

TOTP 2FA stays mandatory for every user (`2fa` middleware, unchanged).

### 4. Per-user theme

`users.theme` (nullable) holds a deployed theme key. `Themes::active()` takes the signed-in user: it uses that user's theme when it is still deployed and complete, and otherwise the panel-wide choice. Guests, including the sign-in and 2FA pages, always get the panel-wide choice. Users pick their theme under *Settings → Appearance*. Use *Manage panel themes* (`/admin/themes`) for the panel-wide default, packages, and publisher trust. Uploading and activating theme packages needs the global `themes.manage` permission **and** the existing `theme_admins` list.

### 5. Audit trail

1. **Snapshots.** `audit_logs` gains:
   - actor: `actor_uuid`, `actor_name`, `actor_email`, `actor_role`;
   - request: `source` (admin, api, system, scheduler, cli), `user_agent`, `result` (succeeded, failed, refused) with a safe message;
   - subject: `subject_uuid`, `subject_label` (hostname or name), `subject_vmid`, `subject_addresses`;
   - placement and links: `location_id`, `cluster_id`, `node_id`, `task_id`.
   `AuditLog::record()` fills them from the actor and the subject when the entry is written, so an entry stays readable after the user, role, token or server changes or is deleted. Location, cluster and node are stored as plain ids without foreign keys, so they survive deletions. A reused VMID, address or email never joins two records, because entries are matched by the snapshot and the uuid, never by those values.
2. **Append-only.** The model refuses updates and deletes (`updating` and `deleting` throw). The panel offers no edit or delete. The installers grant no `CREATE TRIGGER` (AGENTS.md §7 rule 14), so database triggers are not used. A hash chain for tamper evidence is left for a later ADR.
3. **What is recorded:**
   - Already recorded: every operation and setting change.
   - Added: sign-ins, sign-outs and failed sign-ins; 2FA and passkey changes; refused requests (`access.denied`, at most one per user, route and minute); role, permission, scope and state changes with old and new values; CSV exports; theme choices; retention clean-ups.
   - Not recorded: routine reads and metric polling.
   - Never stored: passwords, tokens, secrets, keys, 2FA secrets, recovery codes, tickets, cookies or headers (unchanged rule).
4. **Existing rows** are backfilled only from reliable data: the actor's name and email where the user still exists, and the subject's uuid and label where the subject still exists. Everything else stays null and is shown as unknown.
5. **Viewing.** A central *Activity log* page and an *Activity* tab on server and user pages. Filters: date, user, role, address, action, source, result, server uuid, hostname, VMID or address, location, cluster, node, billing system, token and free text. The list is paginated with indexes, and exported as a streamed CSV with formula-like cells escaped (`ReportTable` rules). Viewing needs `audit.view` and exporting `audit.export`. Scoped users see entries whose location, cluster or node is in scope, plus their own. Entries without infrastructure context are shown only to unrestricted users.
6. **Retention.** Entries are kept forever by default. Owners may set a retention in days under *Panel settings*. The daily clean-up deletes older entries through a query-builder delete (the only path that bypasses the model guard) and records `audit.pruned` with the cut-off and the count.

### 6. Delivery

Small PRs, each with tests and `composer ci:check`:

1. This ADR and `AGENTS.md`.
2. Permissions, roles, the Owner migration, `RoutePermissions` with the coverage test, the middleware, escalation rules and Owner protection.
3. User and role management in the Default and Harbor themes, sessions, disabling and 2FA reset.
4. Resource scopes: `AccessScope`, the 404 middleware, lists, search, dashboard, alerts, reports, exports, broadcasts, console and notifications, with cross-scope tests.
5. Audit snapshots, auth events, the activity log page and tabs, export and retention.
6. Per-user themes.

## Consequences

- Every new admin route needs an entry in `RoutePermissions`, or the coverage test fails. A new permission needs a label, a group, a `tr.json` translation and a place in the built-in roles.
- Every new list or figure over infrastructure must go through `AccessScope`. Reviews check this as they check `VmOwnership`.
- Scoped users cannot change catalogue entries, settings or billing systems, even with the permission. Larger companies may later want per-location catalogues; that needs another ADR.
- Upgrading changes nothing for existing users, who all become Owners. Administrators should then review who needs less.
- The billing API, its scopes and its isolation are unchanged.
