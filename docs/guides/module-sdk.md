# Panel Module SDK 1.0

A module ships its PHP handler, UI and translations in a signed extension package. The
[server summary](../examples/server-summary) counts visible servers and saves private notes.
The [server report](../examples/server-report) adds a server link, a setup job and a billing
report. Neither example needs a frontend build.

## Start in a development checkout

Run these commands from `panel/`. Use a new directory under an existing parent.
For an isolated checkout without a running cache service, use the process-local array
cache shown here. The sandbox computes its PHP function list through Laravel's cache.
Keep the signing key outside the package and the repository.

```sh
php artisan modules:make my-report example /tmp/my-report
php artisan extensions:check /tmp/my-report
CACHE_STORE=array php artisan modules:test /tmp/my-report /hello
CACHE_STORE=array php artisan modules:test ../docs/examples/server-report /status/11111111-1111-4111-8111-111111111111 --fixtures=../docs/examples/server-report-fixture.json
php artisan extensions:pack /tmp/my-report --key=/private/publisher.key --new-key --out=/tmp
php artisan extensions:check /tmp/my-report-1.0.0.proxext
```

Use `--new-key` only once. Check the publisher fingerprint independently.
`modules:test` packs the source in a temporary directory and calls one module route in
the module process. It expects status 200 unless given `--status`. Fixtures contain
ordered pairs of `call` and `data`. Unexpected calls and unconsumed replies fail the test.
No real inventory, private store, credentials or network are supplied to the handler.

## Contract and compatibility

The module contract is versioned separately from the panel release. Contract 1.0 uses
extension envelope `format: 1` and `api: "1.1"`. Use the package's own semantic
`version`, `panel` range and [dependencies](extensions.md) to declare requirements.
Older panels reject unknown fields. Test against the oldest release you support.
Additive changes keep existing calls and field meanings. A breaking change needs a
new major contract and an explicit opt-in. Device collectors keep their own interface.

See [the extension guide](extensions.md#panel-modules) for the complete route, store,
widget, feed, hourly task and UI bridge syntax. The [runtime](../../panel/resources/extensions/runtime.php)
defines the PHP interfaces. A module receives a Panel object and a ModuleRequest.
Dispatch on the declared route name. Validate the decoded body before using it.
Return a ModuleResponse. The panel checks method, parameters, authentication, CSRF,
permissions and quotas before dispatch or at each service call. Keep untrusted data
as text. The panel supplies locale, theme variables and an isolated frame for built assets.

## Grant access

1. Install the package in **Extensions**. Open **Module access** as an Owner.
2. Select permitted nodes. No selection means no inventory, including for Owners.
3. Optionally restrict access to selected roles. With this option on, an empty role list
   denies everyone. A selected role still needs `modules.use`, `modules.act` for management
   and each relevant inventory permission. An Owner can change grants even if excluded
   from the module. Private values always belong to one administrator.
4. Approve individual feeds, hourly work, billing reports and setup separately.
   Save the form. Review permissions and approvals again after updates or rollback.

A page can declare `"placement": "server"`, `"node"` or `"settings"`. Server and node
pages must also declare `servers.view` or `nodes.view` in the manifest. Settings links
require panel settings view permission. The bundled themes render the links returned by
the Theme SDK’s `useModuleLinks()`. Opening a resource link checks access again. The bridge
supplies `page.resource` with type and UUID. Handle a missing resource when someone
opens a page directly. The UUID selects a record and grants no authority. The module
cannot edit server state through this interface.

## Setup, events and private migrations

Declare `module.onConfigure` with the name of a parameterless management POST route.
An Owner checks **Queue this setup route once after saving** to send the event
`{"event":"configured"}` after commit. The queue contains IDs and a one-use approval.
Saving again invalidates older jobs. Disabling, removing or replacing a package
invalidates pending setup. The worker rechecks the approving Owner and package and
claims the job once. A failure needs a new approval. Keep setup idempotent.

Use `$panel->store->version()` and `$panel->store->migrate(0, ['compact' => true])`
in a management route. The initial version is zero. A matching version seeds at most
25 missing keys and advances by one in a transaction. A mismatch returns false.
Existing entries, including null values, survive. The revision counts toward the
store quota and is hidden from the key list. Each administrator migrates independently.
Run migrations for other users on their own management requests. Keep old keys readable
across rollback. Uninstall retains values by default. Deleting history is permanent.

The panel records setup, scheduled tasks and management calls in Activity. The existing
[notification channels](../adr/0082-telegram-and-discord.md) can relay activity summaries
to Telegram, Discord or a signed webhook. Configure those channels as the operator.
A module cannot select recipients or send its own payload. Never put secrets in names.

## Billing reports

Set `"billing": true` only on a read-only GET route ending in `/{id}` with no other
parameters. Declare `servers.view`. An Owner must explicitly approve the reports for
that package version and select nodes. Issue a billing token with both `modules:read`
and `servers:read`. The [API contract](../api/openapi.yaml) defines
`GET /api/v1/modules/{extension}/{report}/servers/{server}`. For the example use
`server-report`, `status` and an owned server UUID.

The handler receives only the selected server's UUID and can request that server's
UUID, hostname, status, CPU cores, memory and disk size. It cannot list other resources,
read an administrator's store, fetch feeds or invoke management actions. The response
wraps the module's status and data. Treat the returned content as untrusted.

## Security boundary

Only the panel registers Laravel routes, middleware, jobs and schema changes.
Modules have no direct application container, SQL, Eloquent, credentials or host
filesystem access. They cannot inject JavaScript into the admin origin. Use the
[design decision](../adr/0115-panel-modules.md) to review these trade-offs before
choosing the SDK for an integration.

## Request schemas and offline management tests

A management route can declare an optional `input` object such as
`"input": {"name": "string", "enabled": "boolean"}`. Every declared
field is required; additional fields and type coercion are rejected before
the handler starts. Supported scalar types are string, integer, number and
boolean. Older packages without schemas retain their existing request
contract. The same schema applies to scheduled and setup requests.

To test a management handler without live panel services, supply a JSON
request body file and the declared method:

```sh
CACHE_STORE=array php artisan modules:test /tmp/my-report /save --method=POST --body=/tmp/request.json --fixtures=/tmp/replies.json
```

Only fixture replies are available to the handler. Schema failures fail the
offline test before the handler is started.
A route can also declare `requires`, a list of core view permissions already declared by the module. The panel checks these on administrator requests before starting the handler. Billing reports and automation routes retain their dedicated permission and approval contracts. These routes cannot declare requires.

## Scoped task events and notices

Declare `"events": ["task.finished"]` and `servers.view` to read
completed operations on a single permitted server. Use
`$panel->events($serverUuid, $page)` in a GET handler or an approved hourly
route. Each page contains at most 50 task UUIDs, types, statuses and finish
times from the last seven days, ordered newest first. Both the task's
recorded node and the server's current node must be in the administrator
and module scopes. Older tasks without a recorded node are omitted.
Observe events on demand or poll using the existing approved hourly
scheduler, deduplicating task UUIDs in the private store. An upgrade that
adds this capability requires approval of the expanded manifest.

Declare `"notices": ["attention", "recovered"]` to use
`$panel->notice('attention')` in a management route. It returns whether a
fixed activity entry was recorded. The panel allows one notice per
module and administrator per hour. Existing operator-configured activity
channels can send the entry to Telegram, Discord or a signed webhook.
The module cannot specify recipients, URLs, headers, message content or
arbitrary event names. A disabled or replaced module cannot emit a notice.

## SDK scope and excluded mechanisms

| Requested mechanism | Supported contract and rationale |
| --- | --- |
| Native routes, controllers, middleware, service container | Namespaced handlers, typed input, route permission checks and bounded broker calls. Native PHP runs with the application's privileges and would defeat the resource grants. |
| Eloquent, SQL, tables and seeders | Versioned per-administrator JSON records, atomic additive migrations and package rollback. Direct database access would permit cross-tenant queries and unsafe schema changes. |
| Arbitrary core services and event listeners | Scoped inventory and completed task events, explicit setup and hourly work. Unbounded listeners could expose credentials or block core operations. |
| Jobs and schedules | Approved setup and hourly routes with sandbox time and request limits, rather than arbitrary worker execution. |
| Notifications and webhooks | Fixed notice codes and operator-owned delivery settings. Arbitrary destinations or payloads could exfiltrate scoped data. |
| App-origin Vue/Inertia components and settings | Isolated built assets, translated pages, resource links, widgets and settings navigation. Module scripts in the admin origin could read the session and perform unrestricted requests. |
| Direct resource mutations | Core provisioning and billing APIs retain their independent authorization and task pipelines. The module SDK exposes read-only resource information. |

These are the supported alternatives for independently distributed panel
modules. Future broker services must declare narrowly defined inputs,
permissions and outputs; installing a module as Owner does not bypass its
resource allowlist or private store.
