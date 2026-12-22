# Verifying the panel on a test Proxmox VE

Everything in Phases 1–3 was developed against faked HTTP. This runbook checks the
"Not yet verified against real systems" list in [AGENTS.md](../../AGENTS.md) on a real
test node, step by step, and describes the integration tests that keep it verified.

> Run this on a **test** node or cluster only. The panel creates, reconfigures and deletes
> VMs. Everything happens in the `proxmotion-test` resource pool, but a token with the
> wrong ACLs could reach more than that.

**Contents**

1. [What you need](#1-what-you-need)
2. [Prepare Proxmox: pool, templates and API token](#2-prepare-proxmox-pool-templates-and-api-token)
3. [Prepare the panel](#3-prepare-the-panel)
4. [Manual checks](#4-manual-checks)
5. [Recording results](#5-recording-results)
6. [Integration tests to write](#6-integration-tests-to-write)

The remaining checks for the next round, the recommended test lab and a production readiness estimate are in [remaining-verification.md](remaining-verification.md).

## 1. What you need

- A test Proxmox VE **9.x** node (8.x is not supported), not used for customers. A two-node cluster with local storage is a bonus for the
  "migrated VM" drift check.
- A few spare public IPv4 addresses (and an IPv6 range if you want to test IPv6) on the
  node's bridge, or a private test range if the VMs only need to reach each other. Routed
  `/32` checks need a provider with failover IPs.
- The panel running locally (`composer dev` or Docker Compose) **with a queue worker**
  (`php artisan queue:work`), and `deploy/console-proxy` running for the console checks.
- Optional: a PowerDNS Authoritative server with the HTTP API enabled and a reverse zone
  for your test addresses.

## 2. Prepare Proxmox: pool, templates and API token

All commands run as root in a node shell.

### 2.1 Resource pool

```bash
pveum pool add proxmotion-test --comment "Proxmotion verification"
```

### 2.2 Templates

Build at least one Linux template with the cloud-image scripts
([os-templates.md](os-templates.md)) and, if you can, one from an ISO
([iso-templates.md](iso-templates.md)). Put them into the pool so the token may clone them:

```bash
POOL=proxmotion-test ./build-templates.sh        # or add existing templates:
pveum pool modify proxmotion-test --vms 9000,9001
```

Templates may also stay outside the pool ([ADR 0071](../adr/0071-pool-only-visibility.md)): give the
token `PVETemplateUser` (`VM.Audit`, `VM.Clone`) on each of them, or put them into a templates
pool the token reads:

```bash
pveum acl modify /vms/9000 --users proxmotion@pve --roles PVETemplateUser
# or: a templates pool
pveum pool add proxmotion-templates --comment "Templates Proxmotion clones"
pveum pool modify proxmotion-templates --vms 9000,9001
pveum acl modify /pool/proxmotion-templates --users proxmotion@pve --roles PVETemplateUser,PVEPoolUser
```

### 2.3 User, roles and token

The panel asks for least privilege and flags excess ones. Create a dedicated user whose
token inherits its permissions (`--privsep 0`):

```bash
pveum user add proxmotion@pve --comment "Proxmotion panel"
```

Role for managing servers in the pool. **Proxmox VE 9.x:**

```bash
pveum role add ProxmotionServers --privs "VM.Audit,VM.Allocate,VM.Clone,VM.PowerMgmt,VM.Console,VM.Config.CPU,VM.Config.Memory,VM.Config.Disk,VM.Config.Network,VM.Config.Cloudinit,VM.Config.Options,VM.Migrate,VM.Snapshot,VM.Snapshot.Rollback,VM.Backup,VM.GuestAgent.Unrestricted,Pool.Allocate,Pool.Audit"
```

Role for allocating disks:

```bash
pveum role add ProxmotionStorage --privs "Datastore.AllocateSpace,Datastore.Audit"
```

Role for reading nodes, storages and networks, **without `VM.Audit`**. `PVEAuditor` on `/` would let
the token read every guest of the datacenter, also those outside the pool (Proxmox Backup Server,
the datacenter manager, other customers' VMs). The panel never shows them
([ADR 0071](../adr/0071-pool-only-visibility.md)), and a leaked token must not reach them either:

```bash
pveum role add ProxmotionAudit --privs "Sys.Audit,Datastore.Audit,SDN.Audit"
```

ACLs:

```bash
pveum acl modify / --users proxmotion@pve --roles ProxmotionAudit
pveum acl modify /pool/proxmotion-test --users proxmotion@pve --roles ProxmotionServers
pveum acl modify /storage --users proxmotion@pve --roles ProxmotionStorage
pveum acl modify /sdn/zones/localnetwork --users proxmotion@pve --roles PVESDNUser
```

Token (the secret is shown once; keep it in your password manager, never in the repository):

```bash
pveum user token add proxmotion@pve panel --privsep 0
```

> If the panel's permission check later reports a missing or excess privilege that this
> list does not match, that is a finding: note which operation needed what.

**Alternative with built-in roles** (verified to pass the permission check on Proxmox VE
9.2.2): instead of the two custom roles, give the user `PVEVMAdmin` and `PVEPoolAdmin` on
`/pool/proxmotion-test` and `PVEDatastoreUser` on `/storage`. This grants a bit more than the
panel needs (e.g. migrate, snapshots, backups of the pool's VMs), but nothing outside the pool.
Keep `ProxmotionAudit` on `/`; never `PVEAuditor` there, and never `Datastore.Allocate` on
`/storage` (it reaches every volume and backup of every guest).

```bash
pveum acl modify /pool/proxmotion-test --users proxmotion@pve --roles PVEVMAdmin,PVEPoolAdmin
pveum acl modify /storage --users proxmotion@pve --roles PVEDatastoreUser
```

**Verified in the lab** on 2026-12-22 (PVE 9.3.1, ADR 0071 §3):

- with `ProxmotionAudit` on `/`, `/cluster/resources?type=vm` lists the pool's guests and the
  templates with `PVETemplateUser`, nothing else; nodes and storages are still listed;
- the permission check reports no missing and no excess privilege, and reports `VM.Audit` on
  `/vms` as excess with the old `PVEAuditor` on `/`;
- the dashboard, the node page, drift and the adoption page show no guest outside the pool, and
  *recent Proxmox tasks* none of their tasks;
- a server is created from a template outside the pool (clone, sync of its disks);
- a backup of a pool server on a Proxmox Backup Server storage is taken, listed, restored and
  deleted, while that storage's backups of other guests are not listed
  (`check_volume_access`: `VM.Backup` on the owner VM). The user the storage signs in with on
  Proxmox Backup Server needs `DatastorePowerUser` on the datastore; with `DatastoreBackup`
  backups are taken but cannot be deleted;
- a server whose VM is taken out of the pool in Proxmox is refused (*is not in the resource
  pool*) and reported missing by drift; put back, it works again.

## 3. Prepare the panel

1. *Admin → Locations*: add a test location.
2. *Admin → Clusters*: add the node or cluster with the token
   (`proxmotion@pve!panel`), resource pool `proxmotion-test`. The connection is tested on
   save.
3. Run a sync, then **Check permissions** on the cluster page.
   *Expected:* no missing privileges, no excess privileges.
4. On the node: enable "use for servers" on the storage you want.
5. *Admin → IP pools*: add a pool with only the spare addresses (list mode).
6. *Admin → OS templates*: map the templates; *Admin → Packages*: a small package
   (1 vCPU, 1 GiB, 10 GiB).

## 4. Manual checks

For each check: do the steps, compare with *Expected*, and look at the task log in the
Proxmox UI and the VM's *Hardware*, *Cloud-Init* and *Firewall* tabs when something differs.
The numbers match the groups of the list in AGENTS.md.

### 4.1 Proxmox API and permissions

| # | Steps | Expected |
|---|---|---|
| A1 | Permission check after section 3 | Nothing missing, nothing excess |
| A2 | Remove `VM.Console` from the role, check again, open a console | Check lists it as missing; console shows a readable error |
| A3 | Sync with a non-template VM in the pool | Adoption wizard lists it with cores, memory and disk matching the Proxmox UI (`maxdisk` = boot disk?) |
| A4 | Start a backup or shutdown of a server in the Proxmox UI, then suspend it in the panel | Suspend waits for the running task instead of failing with "can't lock file" |
| A5 | Covered by B/C below: every POST/PUT goes through the new form encoding | No "parameter verification failed" errors in tasks |

### 4.2 Provisioning

| # | Steps | Expected |
|---|---|---|
| B1 | Create a server (bridged IPv4) on local storage | Task succeeds; VM in the pool; `ipconfig0`, `nameserver`, `sshkeys` set; disk grown; firewall enabled with `ipfilter`/`macfilter` and the ipset; VM running |
| B2 | Same on shared storage (if available) and on another node of a cluster | Clone with `target` works |
| B3 | Log in with the password and with an SSH key | Both work for `root` — if not, the templates need the cloud-init/sshd settings from iso-templates.md |
| B4 | IPv6 and routed `/32` (if available) | Address and gateway configured; ping out works |
| B5 | Suspend, unsuspend, delete | VM stops/starts; delete removes VM and disks and frees the IPs |
| B6 | Adopt an existing VM in the pool | Recorded without any write in the Proxmox task log |

### 4.3 Phase 3

| # | Steps | Expected |
|---|---|---|
| C1 | Open the console from the server page | Screen appears through `/console-ws`; one session per server; suspending the server closes it within ~15 s |
| C2 | Power: shutdown, start, reboot, stop | States change; a VM that ignores ACPI is powered off after the shutdown timeout of *Panel settings* (120 s by default), and Stop works at once |
| C2a | Set *Suspend mode* to *Pause* on *Panel settings*, suspend a running server, unsuspend it | Proxmox shows it paused (`qmpstatus: paused`), no drift is reported; it resumes with the same uptime |
| C2b | On the cluster page, *Copy to a node* for a template on local storage, to another node's LVM-thin storage; then create a server of that OS template on the target node | The copy goes through clone, move, template; the new template appears under the target node; the server clones from it |
| C3 | Server page "Guest agent" | *Reachable* on agent templates, *Not reachable* on a template without agent |
| C4 | Reset root password, show it once, log in | New password works; old one does not; second "show" is refused |
| C5 | Reinstall with another template and one saved key | Same VMID, IPs and MAC; disks new; ipset present; agent step done; new password and the key work |
| C6 | Drift: in the Proxmox UI delete a VM, change cores of another, stop a third, migrate one (cluster), add a VM to the pool; run `php artisan infra:sync` | Each appears in *Drift report* (the stopped one after the grace period); accept/mark failed/apply power behave as described; drifts close after fixing |
| C7 | rDNS on a record-only pool | PTR pending; CSV export correct; "Mark all as applied" clears it |
| C8 | rDNS with PowerDNS (provider, reverse zone on the pool) | *Test connection* ok; PTR appears (`dig -x <ip>`); clearing removes it; deleting the server removes it |

### 4.4 Deployment and tooling

| # | Steps | Expected |
|---|---|---|
| D1 | `docker compose -f deploy/docker/compose.yml up -d`, sign in, open a console | App, worker and console proxy work behind nginx |
| D2 | `deploy/proxmox` scripts on the node; `prepare-images.sh` on Linux and through `images.Dockerfile` | Templates built as described; CI shellcheck green |
| D3 | API viewer / try: upload a file with content type `snippets` through `POST /nodes/{node}/storage/{storage}/upload` | Refused (as ADR 0004 assumes) — if it works, note it in ADR 0004 |

## 5. Recording results

- In AGENTS.md, strike an item through with the date and PVE version once verified,
  e.g. `- [x] ~~Console …~~ (verified 2026-10-20, PVE 9.0.6)`.
- For each finding open an issue (no real IPs, hostnames or tokens in it — use
  documentation ranges), or fix it right away with a test that reproduces it in
  `FakeProxmoxCluster`.
- Update fixtures in `tests/Fixtures/proxmox/` with real (anonymized) responses where they
  differ.

### 5.1 Runs so far

- **2026-12-06, PVE 9.3.1** (standalone node nested in VMware, LVM-thin, Windows 10
  template with Cloudbase-Init, panel 0.1.5 from a local Docker stack): B1 (Windows), B5
  (reinstall), C1, C2, C4, C5, hostname change with a restart, an address edit, the server
  firewall and isolation, and snapshots passed. Findings: `ciuser` was `root` on Windows
  VMs (fixed: `Administrator`); a shutdown sent about 40 s after a reboot timed out, as the
  guest agent was not ready yet; Windows once marked addresses *Duplicate* on the first
  create (an ARP answer from a MAC outside the node, cause unknown); the guest clock ran 3
  hours behind (RTC in local time). Details in AGENTS.md, *Not yet verified against real
  systems*.
- **2026-12-06, same setup** (server with 4 vCPU, 4 GiB, 40 GiB on LVM-thin): a manual
  backup to the node's `local` directory storage (vzdump snapshot mode, zstd, about 3
  minutes, archive about 10.9 GB), its restore over the server (about 2 min 16 s, a file
  written after the backup gone, hostname, address, network and VM firewall kept, every
  check from inside passed) and its deletion passed. The `sqlserver-express` recipe 1.0.2
  (packed with `apps:pack`, installed as a package) installed on Windows 10 in about 5
  minutes through the scheduled-task runner and `apps:poll`, with its outputs stored, the
  log copied with the secret masked and tcp 1433 added to the VM firewall; its
  `reset_password` action and its uninstall (service, listener and VM firewall rule gone)
  passed. Not tested: Proxmox Backup Server, scheduled backups and retention, stopping a
  backup, app upgrades and cancels, apps chosen with the order, restarts inside a run,
  Linux recipes. Still untested on real Proxmox: moves, Linux templates, the billing API,
  WHMCS and WISECP.
- **2026-12-06, same node, Debian 13 template** (cloud image, cloud-init, qemu-guest-agent
  from Debian; server created from the admin wizard with a package, 4 vCPU, 4 GiB, 40
  GiB): create in about 60 s with every check from inside passed, root password reset, a
  hostname change kept with `/etc/hosts` across a restart, restart, a snapshot taken,
  rolled back (a file written after it gone, hostname and address kept) and deleted, a
  manual backup (about 1 minute, 598 MiB) restored over the server (about 1 minute, every
  check from inside passed) and deleted, and the Docker recipe 1.3.1 installed in about
  30 s (Docker 29.10.1, its output and log stored) passed. Findings:
  - The app uninstall timed out in `guest-exec` and the guest agent answered nothing more
    (not even `guest-ping`) until the guest restarted, twice. Cause: an argument of
    `guest-exec` with a character other than ASCII. The Linux stop script, which every
    uninstall, upgrade, action and cancel runs first as `bash -c <script>`, had a `…` in
    a comment. Reproduced without the panel on the node:
    `qm guest exec <vmid> -- bash -c 'echo ok # …'` times out and `qm agent <vmid> ping`
    then says the agent is not running; the same script in ASCII runs. The guest's agent
    log never shows that `guest-exec`. Fixed in the panel (the stop script is ASCII,
    `GuestAgentResource::exec()` refuses such arguments before sending them, a test keeps
    every script sent as an argument ASCII); the cause in Proxmox or QEMU is not known
    and is worth reporting upstream.
  - A restart started while the admin console was open waited 300 s for the console's
    `vncproxy` task and failed without restarting. `TasksResource::activeForVm()` now
    leaves out console tasks (`vncproxy`, `termproxy`, `spiceproxy`), which lock nothing;
    `TaskWaiter::waitForVm()` and the backup pipelines use it.
  - The guest agent problem was upstream already: Proxmox bug 6609 (reported against
    PVE 8.4 and 9.x; the API client writes the JSON request with its length in
    characters instead of bytes, so the end of a request with multi-byte characters is
    never sent), and bug 8445 for this run.
- **2026-12-06, release 0.1.6, a fresh panel database, same node and Debian 13
  template:** an existing VM adopted without any Proxmox task or change to its
  configuration (it showed up only once the cluster's resource pool was the pool the
  token works in), then terminated from the panel in about 9 s; a new server created in
  about 60 s; the Docker recipe installed and uninstalled (about 45 s, the guest agent
  answering afterwards: the 0.1.6 fix holds); an installing Docker cancelled (the unit
  and its processes stopped, the agent answering); WireGuard installed, a client added,
  listed and removed, and uninstalled; SSH keys added and one deleted (a line of the
  administrator's own kept, the deleted key refused by sshd, the other accepted);
  firewall policy `drop` with tcp 22, a `dport` range and icmp from one source (checked
  from a host in the same /24: blocked and allowed as set, about 10 s after the task,
  pve-firewall's own interval); memory and disk raised with port speed (disk grown live
  to 50 GiB, memory after a restart started while the admin console was open, which
  now takes about 9 s); two reinstalls (the SSH key sent with the second reached the
  new system); shutdown and start; address edits (an additional address added, the
  primary replaced by another address with the old one removed from the IP set and
  inside the guest, the new primary the source of outgoing traffic and kept across a
  restart, *Apply again* restoring an address deleted inside the guest). Finding:
  - A retry after a cancelled Docker install failed: `dpkg was interrupted, you must
    manually run 'dpkg --configure -a'`. The apt helpers of `recipes/_lib/proxmotion.sh`
    now run `dpkg --configure -a` first when `/var/lib/dpkg/updates` is not empty
    (`pm_dpkg_recover`, after waiting for other package runs); the retry then installed
    Docker. Recipes calling `apt-get` themselves do not get this.
- **2026-12-06, a second nested PVE 9.3.1 node added as its own standalone cluster
  in the same location:** the Debian 13 server moved there while running
  (`remote_migrate`, about 95 s): VMID, addresses, MAC and SSH host keys kept, no
  restart, the VM in the target's resource pool, the firewall written again with the
  new node in `pm-protected`, every check from inside passed, the source's volumes
  deleted, the incoming token's secret nowhere in the source's task log; then moved
  back the same way (about 150 s), still without a restart. Findings:
  - The move dialog called every target "another location" and asked for a new
    address pool, also for a node of the same cluster: the server page sent the
    server's location without its UUID. Fixed.
  - The move answered 429: every `throttle:N,M` of the panel shared one counter per
    user, which the server page's polling of live figures used up. Each route now
    has its own (`ThrottleRequestsPerRoute`).
  - With the incoming token of ADR 0037 §5 (only `VM.Allocate` on `/vms`) the target
    refused the copied configuration after the disks were copied
    (`403 Permission check failed (/vms/100, VM.Config.CPU)`); Proxmox rolled the move
    back and left nothing behind. The token needs `VM.Config.CPU`, `Memory`,
    `HWType`, `Options`, `Disk`, `CDROM`, `Network` and `Cloudinit` on `/vms` too
    (ADR revised, the permission check asks for them).
  - Adding the node made the firewall drift of every server of the location
    (`isolation_sets_differ`): `pm-protected` holds the location's node addresses and
    nothing rewrites it on its own (ADR 0034). *Enable anti-spoofing* per server, or a
    move, writes it.
- **2026-12-06, the same two nodes joined into one cluster** (`pvecm create` on the
  first, `pvecm add` on the emptied second): the sync turned the cluster's type into
  *Cluster* and added the node with its storages and bridge. The Debian 13 server
  moved to the new node while running (`migrate` with local disks onto its LVM-thin:
  the 50 GiB disk mirrored, then 402 MiB of memory, 61 ms downtime, about 2.5
  minutes): VMID, addresses, MAC and SSH host keys kept, no restart, the source's
  volumes gone. Findings:
  - The move was refused with "Proxmox does not allow moving the VM": PVE 9.3.1 lists
    an allowed node in `allowed_nodes` and again, without reasons, in
    `not_allowed_nodes`, which the panel read as a refusal. `allowed_nodes` now
    decides (`MigrationPreconditions`), and the refusals are translated.
  - A server created on the new node failed at once with
    `can't clone to non-shared storage 'local-lvm'`: the only template was on the
    first node's local storage, and Proxmox clones to another node only onto shared
    storage. Placement now uses a node without the template only with shared
    storage, and a reinstall no longer offers such a template (it would have
    deleted the old VM before the clone failed).

## 6. Integration tests to write

Automate the checks that only need the Proxmox API, so they can be re-run after every
change that touches `app/Proxmox` or the pipelines. Manual checks remain for the console
in a browser, logins into the VM, DNS lookups and deployment.

### 6.1 Design

- A separate PHPUnit suite **`Integration`** in `tests/Integration/`, not part of the default
  run (`php artisan test` stays offline; CI does not run it). Run it with
  `php artisan test --testsuite=Integration`.
- A base `IntegrationTestCase` that **skips** unless all of these are set (in
  `panel/.env.integration`, never committed):

  | Variable | Example |
  |---|---|
  | `PROXMOX_TEST_HOST` | `pve-test.example.com` |
  | `PROXMOX_TEST_TOKEN_ID` | `proxmotion@pve!panel` |
  | `PROXMOX_TEST_TOKEN_SECRET` | — |
  | `PROXMOX_TEST_VERIFY_TLS` | `false` for a self-signed test node |
  | `PROXMOX_TEST_NODE`, `PROXMOX_TEST_STORAGE`, `PROXMOX_TEST_BRIDGE` | `pve1`, `local-lvm`, `vmbr0` |
  | `PROXMOX_TEST_TEMPLATE_VMID` | `9000` (agent template in the pool) |
  | `PROXMOX_TEST_VMID_FROM` | `990000` — the tests only use VMIDs from here up |
  | `PROXMOX_TEST_IPV4` | `CIDR` of one spare address with its gateway, for provisioning tests |

- Safety rules, enforced in the base class:
  - only VMIDs ≥ `PROXMOX_TEST_VMID_FROM`, and only VMs in `proxmotion-test`;
  - refuse to run if the token has any of the dangerous privileges the permission check
    knows (`Sys.Modify`, `Permissions.Modify`, …);
  - delete every VM a test created in `tearDown`, also after failures; a final
    `CleanupTest` removes leftovers in the VMID range.
- Tests use the real `ProxmoxClient` through `ProxmoxClientFactory`, with an in-memory
  SQLite database for panel records (`RefreshDatabase`), and a synchronous queue.
- Keep them slow-but-few: one full clone shared by the tests of a class where possible.

### 6.2 Tests

| Test | Covers |
|---|---|
| `ConnectionTest` — version, cluster status, nodes, storages, bridges; sync runs | A1, A3 (field shapes of `/cluster/resources`), sync |
| `PermissionTest` — permission check of the test token reports nothing missing or excess | A1 |
| `ProvisioningTest` — `ServerCreator::create()` end to end; assert VM config (`ipconfig0`, `sshkeys`, `agent`, disk size), firewall options and ipset; then suspend, unsuspend, terminate | B1, B5 |
| `TaskWaiterTest` — start a VM, run `waitForVm` while a shutdown task runs | A4 |
| `PowerTest` — start, shutdown (no force), reboot, stop through `PowerPipeline` | C2 |
| `GuestAgentTest` — wait for ping on the new VM; `writeFile`/`readFile` round trip (binary data), `run(['cat', '/etc/os-release'])`, `setUserPassword` then `run(['passwd', '-S', 'root'])` | A5, C3, C4 |
| `ReinstallTest` — reinstall the server; same VMID and MAC, new disk, ipset, `wait_agent` step done | C5 |
| `DriftTest` — change cores via `QemuResource::updateConfig`, stop the VM, run the detector; delete a VM; expect the drifts, then fix and expect them closed | C6 |
| `ConsoleTicketTest` — `vncProxy` returns port, ticket and password for a running VM (the WebSocket itself stays manual) | C1 (partly) |

rDNS against a real PowerDNS can get its own optional group (`PDNS_TEST_URL`,
`PDNS_TEST_KEY`, `PDNS_TEST_ZONE`) with a `PowerDnsDriverTest` that sets, replaces and
deletes one PTR in the test zone.

### 6.3 Order of work

1. ~~Base class, env handling, safety checks and cleanup, plus `ConnectionTest` and
   `PermissionTest`~~ — done (`tests/Integration`). Copy `panel/.env.integration.example`
   to `panel/.env.integration`, fill it in and run `composer test:integration` inside
   `panel/`. Without that file (or without the composer script) every test is skipped.
2. ~~`ProvisioningTest` and `GuestAgentTest`~~ — written. `GuestAgentTest` full-clones the
   test template, starts it and runs every agent call the panel uses (about a few
   minutes). `ProvisioningTest` creates a server through `ServerCreator` with one spare
   address (`PROXMOX_TEST_IPV4`, `PROXMOX_TEST_IPV4_GATEWAY`; skipped when empty), then
   suspends, unsuspends and terminates it. Both delete their VMs afterwards; if a run is
   interrupted, delete VMs from `PROXMOX_TEST_VMID_FROM` up in the test pool by hand.
   Run a single one directly (PowerShell:
   `$env:PROXMOX_INTEGRATION=1; php artisan test --testsuite=Integration --filter=GuestAgentTest`,
   bash: `PROXMOX_INTEGRATION=1 php artisan test --testsuite=Integration --filter=GuestAgentTest`).
3. ~~`PowerTest`, `TaskWaiterTest`, `ReinstallTest`, `DriftTest`, `ConsoleTicketTest`~~ —
   written. Helpers to provision a server (`provisionServer()`, needs the spare address)
   or adopt a clone of the test template (`adoptTestVm()`, no address needed) live in
   `tests/Integration/Concerns/ManagesTestServers.php`.
   - `PowerTest` adopts a clone and checks that adoption starts no Proxmox task and leaves
     the config unchanged (B6), then start, shutdown (not forced), reboot of a stopped and
     of a running VM, stop.
   - `TaskWaiterTest` starts a shutdown, expects it in the active task list and waits for it.
   - `ConsoleTicketTest` opens a console session on an adopted, running clone and redeems
     the ticket once.
   - `DriftTest` stops an adopted server and changes its cores, puts both back, clones an
     unmanaged VM into the pool, then deletes the server's VM, syncing after each step.
   - `ReinstallTest` (spare address) reinstalls a provisioned server and checks the VMID,
     MAC, address, ipset, the guest agent and that a file from the old system is gone.
4. Optional PowerDNS group.
