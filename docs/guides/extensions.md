# Writing a panel extension

An extension teaches the panel to read a kind of device, for example a server's management controller or a
NAS. This guide is for authors. What extensions may do and why is in
[ADR 0109](../adr/0109-extensions.md).

> The panel installs and runs extensions since 1.1.0. Device extensions can keep interface 1.0. [Panel modules](#panel-modules) require extension API 1.1.

## Files

```
sample-sensors/
├── extension.json      the manifest
├── src/Extension.php   the class the panel calls, in the namespace of the manifest
├── src/…               more classes, one per file, found by their name
├── lang/tr.json        translations of labels and problems (optional)
├── icon.png            at most 64 KiB (optional)
├── README.md, CHANGELOG.md, LICENSE (optional)
└── recorded.json       answers of a device for checks; never part of a package
```

A complete example is in
[`panel/tests/Fixtures/extensions/sample`](../../panel/tests/Fixtures/extensions/sample).

## The manifest

```json
{
    "format": 1,
    "id": "sample-sensors",
    "name": "Sample sensors",
    "version": "1.0.0",
    "publisher": "example",
    "api": "1.0",
    "namespace": "Example\\Sensors",
    "description": { "en": "Reads temperatures over Redfish.", "tr": "Sıcaklıkları Redfish ile okur." },
    "category": "hardware",
    "homepage": "https://example.com/sensors",
    "notes": { "en": "First version." },
    "panel": ">=1.1.0 <2.0.0",
    "dependencies": {},
    "connection": { "scheme": "https", "port": 443, "auth": "basic" },
    "requests": ["GET /redfish/v1/*"],
    "settings": [
        { "key": "chassis", "type": "text", "label": { "en": "Chassis" }, "default": "1" }
    ],
    "interval_seconds": 300,
    "timeout_seconds": 60
}
```

- `category`: `hardware`, `storage`, `power`, `network` or `other`. `notes`: what this version changes.
- `panel`: the panel versions you made it for. `dependencies`: other extensions and their version ranges.
  Comparators are `>=`, `<=`, `>`, `<` and `=`; a beta counts as the version it leads to.
- `connection.auth`: `basic` and `digest` are done by the panel. With `custom` the extension signs in
  itself with placeholders (below). `none` sends no credentials.
- `requests`: everything the extension may send, `GET` or `POST`. `*` stands for the rest of a path, or
  for one value in a query (`GET /info.cgi?part=disks&sid=*`). A `POST` must be exact. Ask only for what
  you read: administrators see this list.
- `settings`: extra fields of a device, of type `text`, `number`, `boolean` or `select` (with `options`).
  Address, port, user name and password are always asked for by the panel. Never add a setting for a
  secret.
- `interval_seconds`: 60 to 86400. `timeout_seconds`: 5 to 300 for one whole reading.

## The code

```php
<?php

declare(strict_types=1);

namespace Example\Sensors;

use Proxmotion\Extension\CollectFailed;
use Proxmotion\Extension\Device;
use Proxmotion\Extension\DeviceExtension;
use Proxmotion\Extension\Observation;

final class Extension implements DeviceExtension
{
    public function collect(Device $device): Observation
    {
        $chassis = $device->json('/redfish/v1/Chassis/1') ?? throw new CollectFailed('The device has no such chassis.');

        return (new Observation)
            ->device(vendor: $chassis['Manufacturer'] ?? null, serial: $chassis['SerialNumber'] ?? null)
            ->component('temperature', 'inlet', 'Inlet', 'ok')
            ->metric('temperature.inlet', 'Inlet', 24.0, 'celsius', 'inlet')
            ->remember(['readings' => ($device->state['readings'] ?? 0) + 1]);
    }
}
```

All classes are in `Proxmotion\Extension`; the panel provides them.

- `$device->json($path)` gives the decoded answer, or `null` for a 404. `get()` and `post()` give the
  status, headers and body.
- The panel waits 20 seconds for an answer. `get($path, $headers, 90)` waits longer for a page known to be slow,
  at most 120 seconds and never past `timeout_seconds` (since 1.1.0; older panels ignore it). Without an answer it
  throws `DeviceUnreachable`: catch it where the rest of the reading is still worth showing.
- **Leave out what the device does not report.** Never send 0 for a missing reading.
- Units: `celsius`, `percent`, `rpm`, `watt`, `kwh`, `volt`, `ampere`, `bytes`, `bytes_per_second`,
  `seconds`, `count`. Kinds of parts: `cpu`, `memory`, `temperature`, `fan`, `psu`, `disk`, `raid`,
  `volume`, `network`, `battery`, `system`, `other`. Health: `ok`, `warning`, `critical`, `unknown`.
- *Energy* ([guide](energy.md)) uses two keys by itself: `energy.consumed_kwh` (`kwh`), a meter that only
  counts up, and `power.input_watts` (`watt`), the power drawn from the mains. Use them for the whole device
  only, never for one power supply or for the DC side.
- Labels and problems are English. `lang/tr.json` maps them to Turkish: `{ "Inlet": "Giriş" }`.
- `eventLog()` says that the device keeps a log, `event('critical', 'Fan 1 has failed.', $time)` adds an entry
  (since 1.1.0-beta.22). Send the newest first, at most 50, with `info`, `warning` or `critical` and the time in seconds, or
  `null` when the device's clock is wrong. Entries are shown as the device wrote them, without translation, and never
  change its health. Check `is_callable([$observation, 'event'])` when your extension also runs on older panels.
- `remember()` keeps up to 64 KB for the next reading, for example the last counter.
- Keep four cases apart: a healthy part, one that is **missing** (it was there, and a complete answer no longer lists it),
  one that was **not read** this time (`unknown`, with what the last reading found and when), and one the device does **not
  support** (left out). The QNAP extension does this with `remember()` (ADR 0109 §17).
- Throw `CollectFailed` with one sentence for the administrator. An unanswered request and a refused
  password are reported without your help.

### Signing in yourself

You never get the user name or password. Write a placeholder where it belongs; the panel fills it in while
it sends the request:

```php
$device->post('/login', json_encode([
    'user' => Device::secret('username', 'json'),
    'password' => Device::secret('password', 'json'),
]), ['Content-Type' => 'application/json']);
```

The second argument says how to escape the value: `raw`, `json`, `form`, `base64` or `base64form`. You may
set the headers `Accept`, `Content-Type`, `Cookie`, `X-Auth-Token`, `OData-Version`,
`X-Requested-With`, `ST2` and `Referer`. A `Referer` is only a path: the panel puts the address of the
device in front of it (since 1.1.0-beta.21).

### What does not exist

The code runs in a process without files, network, commands, environment or database. Calling something
like `file_get_contents()` or `curl_init()` fails with *undefined function*. Arrays, strings, numbers,
dates, JSON, hashes and regular expressions work. Everything printed is dropped.

## Checking it

Inside `panel/`:

```bash
php artisan extensions:check <directory>                                # the manifest
php artisan extensions:check <directory> --recorded=<directory>/recorded.json   # one reading, from a file
php artisan extensions:check <directory> --host=192.0.2.10 --username=monitor --public-key=sha256//…
```

The last one reads a real device once and asks for the password. It prints what was found and stores
nothing. Record answers without serial numbers, addresses or names of real customers.

`recorded.json` holds one answer per request, named by its method and path. A request that is not in it gets a 404:

```json
{
    "GET /redfish/v1/Chassis/1": { "json": { "Manufacturer": "Example", "SerialNumber": "SN-0001" } },
    "GET /info.xml": { "status": 200, "headers": { "Content-Type": "text/xml" }, "body": "<info/>" },
    "GET /redfish/v1/Chassis/2": null
}
```

`json` or `body` is the answer; `status` is 200 unless you say otherwise. `null` plays a device that does not answer.
Try at least a healthy device, a broken part, a missing reading and no answer.

## Packing it

```bash
php artisan extensions:pack <directory> --out=<directory>                         # for the catalog
php artisan extensions:pack <directory> --key=<file> --new-key --out=<directory>   # signed, the first time
php artisan extensions:pack <directory> --key=<file> --out=<directory>             # signed, later
php artisan extensions:check <id>-<version>.proxext
```

The `--out` directory must exist. Without `--key` the package is not signed. Panels accept it only while the signed catalog lists its digest, so choose this
for an extension that goes into the catalog.

Sign the package when you give it to administrators yourself. `--new-key` creates your signing key. Keep that file
secret, outside the repository, and back it up: panels accept updates only from the same key. Publish the printed key
fingerprint where administrators can compare it.

Files that do not belong in a package are left out and listed. A changed extension needs a higher `version`.

## Installing it

*Extensions → Choose package* shows the package before anything is installed. A package from *Catalog* is
downloaded by the panel and shown the same way. A newer version is installed the same way too: the page names the
version it replaces and the requests that are new, and asks you to agree when it may do more than before.

An Owner installs the first package of a publisher and trusts its key from then on. Packages the catalog approved
need no Owner. Under *Publishers* an Owner can withdraw that trust, which stops every extension of the publisher.

Open the extension and choose *Add device*:

1. Enter the address, the port and an account of the device that may only read.
2. For a certificate the device signed itself, press *Get it from the device*, compare the fingerprint with the one the
   device shows and accept it.
3. Fill in the settings of the extension and choose the node the device belongs to, if there is one.

The device is read within a minute, then at the interval of the manifest. Its page shows the parts, the figures
and their history. *Disable* stops all readings of an extension and keeps everything. *Uninstall* also deletes
the saved sign-ins; the devices and their history stay until *Delete history*. After installing it again,
edit each device, enter its password and tick *Read this device*.

### When a new version changes the settings

A saved value that no longer fits its field is replaced by the default. Give a new required setting a
default, or the devices stop until someone fills it in. What `remember()` kept is handed to the new version,
so check it before you use it.

### When a new version causes trouble

*Go back to version …* on the page of the extension returns to the version before the last update. The devices and
their history stay; what the extension remembered between readings is deleted. The button is disabled with the reason when
that version does not fit the panel, was revoked or would break another extension. Only one version is kept.

Before you upgrade the panel, look at *Extensions* under *Updates → Before the upgrade*. It names the extensions that were
not made for the new version. The upgrade works anyway; those extensions read nothing until you install a version that fits.

## Getting into the catalog

Open a pull request that adds your extension to `extensions/catalog.json`: its description, and for each version
the *Package digest* `extensions:pack` printed and the address of the package in a GitHub release. The first time, also add
your publisher name. If you sign your packages, add the public key and show in the pull request that it is yours. Someone reads the code
of every version before it is listed. A listed package never changes; publish a new version instead.

## Setting limits

A device judges its parts by the limits of its maker. To hear earlier, open the device and choose *Set limits* next to
*Limits*: a warning and a critical limit, each for figures that get too low or too high. Leave empty what you do not need.

- They count from the next reading on and worsen the health of the device, so it appears wherever unhealthy devices do
  and sends the same notification.
- A figure has recovered once it is 3 % of the limit back inside. One that swings around the limit would otherwise send
  a message each time.
- A figure the device no longer reports has not recovered. Remove its limits when the part is gone for good.
- Limits never make a device healthier than it says it is.

## Storages, availability and who is responsible

- **Storages on this device** lists the NFS and SMB storages of Proxmox at the address of the device, with their state, space,
  servers and backups. If Proxmox reaches it under another address, such as a second network card, tick those with *Choose
  storages*. *Network storage* links back to the device and shows its health.
- **Answered readings** is the share of readings the device answered over 24 hours, 7 and 30 days. Refused sign-ins
  and time in which the device was paused are not counted.
- **Responsible** names one administrator on the page and in notifications. It changes neither rights nor who is notified.

## Where devices appear

Open *Devices* next to *Extensions* to search by name or filter by extension, health, reading status or node.
The dashboard and the bell point out devices that need attention. On a node, *Hardware* shows the parts
with problems and up to six figures. *Reports → Devices* has separate CSV downloads for the inventory and
the latest figures. A failed attempt leaves the last successful reading visible.

Turn on *A device reported a problem* to hear when health worsens to warning or critical, or three readings
in a row fail. If readings stop across devices, check *Device readings* in *System health* and make sure
the scheduler runs `extensions:collect` every minute.

## Panel modules

Start with [Panel Module SDK 1.0](module-sdk.md) for the CLI, roles, resource links, private migrations, setup jobs and billing reports.

On *Extensions*, an Owner opens *Module access* for the module, checks the nodes and saves.
By default even an Owner sees no inventory through a module. Each request uses only the selected
nodes within the caller's scope, their servers and parent clusters and locations, subject to
the declared permissions. Removing the extension resets this selection.

For a panel with extension API `1.1`, set `api` to `"1.1"` and add the `module` object from
[ADR 0115 §3](../adr/0115-panel-modules.md#3-manifest). Leave out both `connection` and `requests` if
the package has no devices. The example below answers the two routes in that manifest. Its page files
must also be in the package. Build them ahead of time under `ui/` and use relative imports. The limits
are 300 files, 1 MiB each and 8 MiB together, including the package metadata in the size limit.

[`docs/examples/server-summary`](../examples/server-summary) is a complete module without a build step: one page, a read
route and a route that writes. Copy it to start your own.

```php
<?php

declare(strict_types=1);

namespace Example\Sensors;

use Proxmotion\Extension\ModuleExtension;
use Proxmotion\Extension\ModuleRequest;
use Proxmotion\Extension\ModuleResponse;
use Proxmotion\Extension\Panel;

final class Extension implements ModuleExtension
{
    public function handle(Panel $panel, ModuleRequest $request): ModuleResponse
    {
        if ($request->name === 'report.show') {
            $server = $panel->server($request->params['id']);

            return new ModuleResponse($server, $server === null ? 404 : 200);
        }

        $note = $request->body['note'] ?? null;
        if (! is_string($note) || strlen($note) > 500) {
            return new ModuleResponse(null, 422);
        }
        $panel->store->put('my-note', $note);

        return new ModuleResponse(null, 204);
    }
}
```

A package with devices implements `DeviceExtension` on the same class. Each call starts a new process.
The request contains the declared route name, method, matched parameters and decoded JSON body.
The module returns JSON data and an optional status (default 200). The browser receives both in a
single response. The panel stops the call if a service is refused. A crash or timeout returns HTTP 502.
Allow 15 seconds, 100 service calls, 256 KiB of input and 2 MiB for the answer.

- `$panel->user()` gives `name`, `locale` and the declared permissions the administrator holds.
- `$panel->servers($filters, $page)` returns up to 50 servers in scope, starting at page 1.
  Optional filters are exact `hostname`, `status` and the UUID of a `node`, `cluster` or `location`.
  `server($uuid)` returns one or null. Fields are `uuid`, `hostname`, `status`, `vmid`, `cpu_cores`, `memory_mib` and `disk_mib`.
- `nodes()`, `clusters()` and `locations()` give the UUID and name of each visible record, plus
  `status` and `memory_bytes` for nodes, `type` for clusters and `country_code` for locations.
- `$panel->store->list()` lists keys. `get($key)` gives the value or null.
  `put($key, $value)` and `delete($key)` require a route with `manage: true`.
  The store is private to each administrator and module. Old shared entries have no known author
  and remain inaccessible until history is deleted. Keep secrets and scoped inventory out of it.
  Keys may have 100 characters, values 64 KiB, with 1,000 keys and 8 MiB total.
  Values survive uninstall until an administrator deletes the extension's history.

### Dashboard widgets, schedules and feeds

These optional fields of `module` require 1.1.0-rc.6 or later. Earlier versions reject modules
that declare them. Here is a fragment to add beside `pages` and `permissions`.

```json
{
    "widget": "status",
    "schedule": "refresh",
    "feeds": { "summary": "https://example.org/status.json" },
    "routes": [
        { "name": "refresh", "path": "/refresh", "method": "POST", "manage": true }
    ]
}
```

Replace the example URL with your public JSON endpoint. In the handler for `refresh`:

```php
$summary = $panel->feed('summary');
if (is_string($summary['status'] ?? null)) {
    $panel->store->put('status', $summary['status']);
}
return new ModuleResponse(null, 204);
```

- **Widget** — The key names a private string in the administrator's store. The all-nodes dashboard
  shows the first 240 characters as plain text and links to the first page. Delete the key to hide it.
  The dashboard runs no module code. Use a non-sensitive status, since a stored string can outlive
  a change of node scope.
- **Schedule** — Declare one parameterless POST route with `manage`. An Owner enables it on
  *Extensions → Module access*. The last Owner to save with the schedule checked runs it under
  their own account. At the top of each hour `modules:hourly` checks the account, role, permissions,
  package and trust again. It supplies a null body. Only that Owner sees values saved by the run.
  The audit log records the result without the payload.
- **Feeds** — Declare up to five exact public HTTPS URLs with plain paths. An Owner checks each
  allowed address separately. A management route may fetch one feed by name per call. The panel
  performs a GET, pins a public IPv4 address for the connection, refuses redirects and limits the
  JSON response to 64 KiB. No custom query, body, headers or credentials are passed.
  Choose endpoints you trust. A request reveals its timing and the panel's outgoing address.
- Schedules and feeds start off. Updating, rolling back or removing the package clears these approvals.
  Clearing a checkbox and saving revokes the corresponding approval.

### The page

The panel writes the document: `<div id="app"></div>`, your `style` and your `entry` as a JavaScript module. It runs in a
sandboxed frame without the panel's origin. Scripts, styles, images and fonts load only from your own `ui/` files (images
also from `data:`); there are no cookies, no storage, no inline scripts and no requests of its own. With a bundler, build
with a relative base (Vite: `base: './'`) and without a separate HTML file.

`window.proxmotion` connects it with the panel:

```js
const { page, locale, dark, theme, user } = await proxmotion.ready;
const { status, data } = await proxmotion.request('PUT', '/note', { note: 'Hello' });
proxmotion.toast('success', 'Saved.'); // success, info, warning or error
proxmotion.navigate('/reports'); // another page of this module
```

- `ready` gives the page's `key`, `path` and `title`, the language, the theme's CSS variables and the `user` with `name`,
  `locale` and `act` (whether they hold `modules.act`).
- `request` calls a declared route and gives what the module answered, also for a status such as 422. It is rejected when
  the panel refuses the call or the module fails.
- The theme's variables (`--background`, `--foreground`, `--border`, `--primary`, …) are set on the document and follow
  the panel. In dark mode the root element has the class `dark`.
- The frame grows with the content. `proxmotion.resize(height)` sets the height yourself.

Show text with `textContent` or your framework's normal binding, never with `innerHTML`.

### Runtime requirements

The panel runs PHP handlers behind the Linux kernel sandbox described in [ADR 0109](../adr/0109-extensions.md#kernel-isolation-php-8385-and-later). Linux x86-64 or arm64, Landlock ABI 3+, seccomp, Python 3 and libseccomp2 are required for module and device runs. If the host refuses these protections, the run fails before the handler starts. The host must enable the protections; the panel never silently relaxes them.
