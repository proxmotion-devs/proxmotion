# Proxmotion Features

This page describes everything Proxmotion can do today, how the pieces fit together, and what is still planned. It is written for hosting providers evaluating or running Proxmotion, and for contributors who want a map before reading the code.

> **Status.** Proxmotion is in active development and not yet ready for production. Most features below are built and covered by automated tests that fake Proxmox, WHMCS and WISECP. Only some of them have been checked against a real Proxmox VE server so far; see [Verification status](#17-verification-status). Features that are planned but not built are marked **(planned)**.

## Contents

1. [What Proxmotion is](#1-what-proxmotion-is)
2. [Core concepts](#2-core-concepts)
3. [Admin panel](#3-admin-panel)
4. [Infrastructure: clusters, nodes, storages](#4-infrastructure-clusters-nodes-storages)
5. [Locations, placement groups and placement](#5-locations-placement-groups-and-placement)
6. [Networking: IP pools, network models, rDNS](#6-networking-ip-pools-network-models-rdns)
7. [OS templates and guest scripts](#7-os-templates-and-guest-scripts)
8. [Packages](#8-packages)
9. [Servers: lifecycle and operations](#9-servers-lifecycle-and-operations)
10. [Browser console](#10-browser-console)
11. [App Marketplace](#11-app-marketplace)
12. [Billing API v1](#12-billing-api-v1)
13. [Webhooks](#13-webhooks)
14. [Billing modules: WHMCS and WISECP](#14-billing-modules-whmcs-and-wisecp)
15. [Migration: adopting VMs and drift reports](#15-migration-adopting-vms-and-drift-reports)
16. [Security](#16-security)
17. [Verification status](#17-verification-status)
18. [Operations: commands, scheduler, settings, deployment](#18-operations-commands-scheduler-settings-deployment)
19. [Roadmap](#19-roadmap)
20. [Further reading](#20-further-reading)

---

## 1. What Proxmotion is

Proxmotion is an open-source (AGPL-3.0), multi-tenant **VPS management panel for Proxmox VE**, in the spirit of Virtualizor and VirtFusion.

- Hosting providers connect their **Proxmox nodes and clusters** to the panel.
- When a customer buys a VPS in a **billing system** (WHMCS or WISECP today), the billing module calls the Proxmotion API and the server is **provisioned automatically**.
- The customer manages the server from the **billing system's client area**: power, console, reinstall, password, rDNS, apps and more.

Proxmotion has **two faces**:

| Face | Who uses it | What it is |
|---|---|---|
| **Admin panel** | Staff only | A web UI (Vue 3 + Inertia) for infrastructure, IP pools, packages, OS templates, apps, servers, billing systems, audit trail |
| **Billing API + modules** | Billing systems, and through them customers | A versioned REST API (`/api/v1`) and ready-made WHMCS and WISECP server modules |

**There is no client panel and there are no customer accounts** ([ADR 0007](../adr/0007-billing-only-no-client-panel.md)). Customers only ever see their billing system. The one page a customer can reach in Proxmotion is the browser console, through a signed, single-use link.

Nothing company-specific is built in: no hard-coded names, IP ranges or branding. The UI is available in **English and Turkish**.

---

## 2. Core concepts

| Concept | Meaning |
|---|---|
| **Location** | A place servers are sold in (e.g. a data centre). IP pools, nodes and placement groups belong to a location. |
| **Cluster** | One Proxmox API connection. A standalone node is a cluster of type `standalone` with exactly one node; a real cluster has type `cluster` and may list several API hosts for failover. |
| **Node** | A Proxmox node of a cluster, with capacity limits and a state (active / maintenance). |
| **Storage** | A Proxmox storage. The `shared` flag decides how cloning works; *Use for servers* decides whether automatic placement may put disks there. |
| **Placement group** | A panel-only, named set of nodes of one location (optionally with their storages) that packages can be pinned to. |
| **IP pool** | An IPv4 or IPv6 range with a network model, gateway, netmask, VLAN, location and rDNS settings. |
| **Package** | A plan: CPU, memory, disk, traffic quota, port speed, CPU and disk limits, IP counts, allowed network models, optional placement groups. |
| **OS template** | A Proxmox template VM (cloud-init + QEMU guest agent) mapped per node or cluster, with its distribution, version and family. |
| **Server** | A VPS managed by the panel. Identified publicly by a UUID, and by the billing system's service id (`external_id`). |
| **Task** | One asynchronous operation on a server (create, reinstall, power, …), with step-by-step progress. |
| **Billing system** | A connected WHMCS / WISECP installation. Owns API tokens, webhook endpoints and its servers. |
| **App recipe** | A packaged application (OpenVPN, Docker, cPanel, …) that can be installed inside a server. |

**How an order becomes a server**

```
Billing system ──POST /api/v1/servers──▶ Panel: validate, place, reserve VMID + IPs  ──▶  Task (queued)  ──▶  202
                                                                                             │
                                                                     Queue worker runs the pipeline:
                                                   full clone → config + cloud-init → grow disk → anti-spoofing → start
                                                   → wait for guest agent → guest scripts → (optional) app install
                                                                                             │
Billing system ◀──── webhook server.provisioned / task.succeeded ◀───────────────────────────┘
               (or polls GET /tasks/{id})
```

Every change to Proxmox runs **in the queue**. HTTP requests never wait for Proxmox: they create a `Task` and return at once. Admin pages poll while a task runs; billing modules poll `GET /tasks/{id}` or receive webhooks.

---

## 3. Admin panel

The admin panel is for staff. Access is decided by **roles and permissions** ([ADR 0067](../adr/0067-roles-resource-scopes-and-audit-trail.md)):

- Every page and action needs a permission: viewing servers, each power action, reinstalls, terminations, backups, settings, billing systems and so on. A page or action that has none mapped is refused.
- A role holds a set of permissions. The built-in roles are *Owner* (everything, and it cannot be locked out), *System administrator*, *Technical support*, *Network administrator*, *Read only* and *Auditor*. Each administrator can also get extra permissions or have some taken away.
- Panel-wide permissions, such as settings, billing systems, users and themes, count only for administrators who see the whole infrastructure.
- **Customer maintenance** ([ADR 0078](../adr/0078-maintenance-mode.md)) pauses customer operations across all billing systems. In *Panel settings → General*, staff with `maintenance.manage` can confirm a start with an optional plain-text customer message and end time in the panel time zone. Every admin page shows a warning while active. Authorized staff can end it from the warning, or it expires automatically. Manual changes appear in the activity log. Staff actions, queued work, scheduled backups and usage collection continue.
- Nobody changes their own access. Administrators grant only what they hold themselves, only an Owner makes someone an Owner, and the last Owner cannot lose the role.
- On upgrade, every existing administrator becomes an Owner. The first administrator of a new install is an Owner too. Administrators created later start with no access until someone grants it.
- The search panel and the live statistics channel follow the same permissions. The menu shows only the pages an administrator may open.
- *Administrators* lists each account with its role, overrides, state, two-factor status, last sign-in (time and address) and who created it. Administrators with *Create, change and disable administrators* set another account's role, single allowed or denied permissions and whether it sees all infrastructure; disable and enable it; reset its two-factor authentication; or end all its sessions. A disabled account cannot sign in, and its open sessions end at their next request. Every change is written to the audit log.
- The *Roles* tab lists the roles with how many permissions and administrators each has. Administrators with *Manage roles* create, edit, copy and delete roles (not the Owner role, and not one that administrators still hold), with the permissions in groups.
- An administrator without the dashboard goes to the first page they may open after signing in; one without any permission lands on *Help* with a note to ask for a role.

- **Resource scopes.** An administrator who does not see all infrastructure sees only the locations, clusters and nodes in their scope. The scope is set in the access dialog of *Administrators* as a tree:
  - Including a location or cluster also covers what is added to it later.
  - An exclusion always wins, so a location can be included without one of its nodes.
  - The dialog shows how many nodes, clusters and locations the scope covers.
  - An empty scope sees nothing.
- **What a scope limits.** Outside the scope, servers, nodes, clusters, IP pools, placement groups, tasks, backups, snapshots and app installations look like missing ones (404). This holds for:
  - lists and search;
  - dashboard figures, alerts and reports with their CSV files;
  - server move and placement targets;
  - the live statistics channel;
  - email notifications;
  - direct requests.
- **Creating locations.** Only an administrator who sees everything can create a location.

- **Per-user themes.** Each administrator may choose their own theme under *Settings → Appearance*, or keep *Same as the panel*. Others keep theirs, and the sign-in pages always use the panel's theme. A chosen theme that is removed or breaks falls back to the panel's theme, and the recovery override (`PANEL_THEME_FORCE_DEFAULT`) wins over every choice.
- **Theme settings.** A theme can offer settings, which each administrator adjusts for themself under *Settings → Appearance*: the bundled themes offer *Rounded corners*, Default and Harbor also a dock for the everyday tasks of a server.

**Search panel** opens with Ctrl+K or Command+K, or the magnifying glass on a phone. Type at least two characters to search servers, clusters, nodes, locations, IP pools, packages, OS templates, published apps, administrators and authorized pages. Try a hostname, IP address, VMID, billing ID or a shortcut such as `backup` or `yedek`.

Use the arrow keys and Enter to open a result. With no selection, Enter searches the full server list. Escape dismisses suggestions. List-only destinations highlight the matching row. Shortcuts such as **Create server** open a page without performing an operation.

### 3.1 Sign-in and accounts

- Login, password reset, email verification and **passkeys** (Laravel Fortify).
- **TOTP two-factor authentication is mandatory**: an administrator must set it up before any admin page opens. Left unset it is required everywhere except a local development install (`APP_ENV=local`); the installers and the production `.env.example` set `PROXMOTION_REQUIRE_ADMIN_2FA=true`. Right after a password sign-in the administrator is sent straight to the setup, which comes first on the page, without typing the password again.
- **No public registration.** Administrators are created by other administrators (*Admin → Users*); creating one is audited.
- Administrators cannot delete their own account.
- Each user picks a UI language (English or Turkish).
- Session cookies are `Secure`, `HttpOnly`, `SameSite=Lax`.

### 3.2 Pages

| Page | What it does |
|---|---|
| **Dashboard** | Overview of the installation |
| **Help** | Setup order with what is already done, the OS template guide (Linux / Windows / FreeBSD / why not macOS, with every command), questions and answers; links to the full guides when a documentation address is set (*Panel settings*) |
| **Locations** | Create and edit locations |
| **Clusters** | Connect clusters and standalone nodes, test the connection, check permissions, sync now; edit node and storage settings; storage and disk health (ADR 0047) |
| **Placement groups** | Named node sets per location |
| **IP pools** | Pools, addresses (generate, bulk edit, reserve, per-IP MAC, notes), rDNS export |
| **DNS providers** | rDNS drivers (`none`, `powerdns`) with a connection test |
| **OS templates** | Templates, guest script overrides, *Check against a server* |
| **Packages** | Plans |
| **Apps** | App Marketplace catalog and the recipe editor |
| **Servers** | List, create wizard, adopt existing VMs, server page with every operation, operations on many servers |
| **Tasks** | Every task of the servers you may see, filtered by state, kind, who started it, period and cluster, with a search |
| **Drifts** | Differences between the panel and Proxmox |
| **Notifications** | Every notification of the last 90 days with its delivery, whether it still lasts and who took care of it ([ADR 0096](../adr/0096-notification-centre.md)) |
| **Reports** | Capacity (nodes, storages, IP pools after over-commit), sellable capacity (how many more servers of each package fit and what stops the next one), forecast (when memory, vCPU, storage and IPv4 pools run out, [ADR 0094](../adr/0094-sellable-capacity-and-forecasts.md)), traffic and usage of a monthly period (per server, location, package, billing system; usage violations), server inventory (by status, location, package, OS template, billing system; created and deleted per month), operations (tasks and app installations of the last 7–365 days with failure rates and median durations, failed tasks, work per day or week, moves, backups kept); every table as CSV (ADR 0046) |
| **Billing systems** | Billing systems, API tokens, webhook endpoints and delivery log |
| **Users** | Administrators |
| **Panel settings** | Panel-wide settings: cross-cluster moves, deadlines, lowest VMID, DNS check name, protected networks, drift grace period, storage health thresholds, console limits, documentation address, format of generated root passwords (ADR 0038), the backup window and how many backups run at once, how long backups of terminated servers are kept (ADR 0051 §6), branding: the panel's name, colour, logo, dark-mode logo, favicon and the support email and page customers see on the console page (ADR 0053); shows the `.env`-only security settings read-only |

Pages that need explaining start with a **guide box**: a short how-to that administrators can hide (remembered per browser) with a link into *Help*.

**Extensions** (1.1.0-beta.24, [ADR 0109](../adr/0109-extensions.md) §8 to §17) lists the installed extensions, with search and categories. A signed `.proxext` package is shown before it is installed: publisher, key, the requests it may send and what stops it. An Owner accepts the first package of a publisher and can withdraw that trust, which stops its extensions. The first two in the catalog are a hardware monitor for server controllers (iDRAC, iLO, XClarity and others with Redfish, and the health of parts on IBM IMM2; [models and firmware](https://github.com/proxmotion-devs/proxmotion-IPMI#supported-controllers)) and QNAP NAS (QTS, with disks, storage pools, volumes and rebuild progress; disks and volumes that went missing or were not read this time are named), both read only and neither tried on a real device yet. A signed catalog, downloaded once a day, offers approved extensions and their updates and stops what was revoked. An update that may do more needs a new agreement. Each extension reads the devices added to it, with their parts, figures and history over a year. Limits can be set for each figure, and the device's own event log is shown when the extension reads it. The page of a device also names the network storages of Proxmox on it with their servers and backups, how many readings it answered and who is responsible for it. It can be updated, taken back to the version before, disabled and uninstalled; the history stays until it is deleted. **Devices** lists the devices of every extension with filters. Those that need attention are on the dashboard, in the bell and in a report with CSV downloads, and a node shows its hardware. A notification tells when a device gets worse or cannot be read three times in a row.

**Panel modules** (1.1.0-rc.5, [ADR 0115](../adr/0115-panel-modules.md)) let an extension add pages and routes to the panel. Its PHP runs in a separate process and can read only the servers, nodes, clusters and locations the administrator may see. Its pages run in a sandboxed frame. In [1.1.0-rc.6](../releases/1.1.0-rc.6.md), Owners also select the allowed nodes. Each administrator has private module data and text widgets. Hourly routes and fixed public HTTPS feeds require explicit approval for each version. See [Extensions](../guides/extensions.md#panel-modules) for the guide and a sample module.

**Backup jobs** (1.1.0-beta.25, [ADR 0111](../adr/0111-backup-jobs.md), [guide](../guides/backup-jobs.md)) shows the backup and replication jobs of Proxmox that cover the panel's servers, next to the panel's own schedules: last attempt, success and failure, duration, next run, whether it is overdue and whether the last run left its archives, with a notification when a job gets worse. Read only; tried on Proxmox VE 9.3.1.

**One outage, one incident** (1.1.0-beta.26, [ADR 0112](../adr/0112-incidents.md)): when a NAS goes away, the notifications of its storages, of the device and of the backup jobs that write to it belong together, and whoever knows of the storage is not told of each job. The alert of a device names its storages with the servers, backups and jobs on them, for administrators who may see those nodes. Works for storages and jobs without any extension.

**Energy** (1.1.0-beta.19, [ADR 0110](../adr/0110-energy-and-cost.md), [guide](../guides/energy.md)) shows what the devices of extensions consumed: measured by a meter, or estimated from the input power, with the share of the time that has figures. Dated prices per location or node, with VAT, currency and billing day, give the cost. A node shows its month, and a report has a line per device and day as CSV. The hardware monitor sends the power and, where the controller has a meter, the energy of a server.

### 3.3 Audit log

Security-relevant actions are written to the audit log with their actor (an administrator or an API token): console sessions, power actions, password resets, reinstalls, rDNS changes, drift actions, guest script changes, recipe changes (with a version diff), revealing app outputs, administrator creation and more.

Since 1.1.0 ([ADR 0067](../adr/0067-roles-resource-scopes-and-audit-trail.md) §5):

- **Kept as it was.** Each entry keeps the actor's name, email and role and the record's name, VMID, addresses and place at that moment, so it stays readable after a rename or deletion. Entries are never changed.
- **More events.** Sign-ins, sign-outs, failed sign-ins, two-factor and passkey changes, and refused pages (at most once a minute per administrator and page).
- **Activity log page.** Administrators with *View the activity log* filter entries by text, action, result, source, record and date; those with *Export the activity log* download them as CSV. A limited administrator sees their own entries and those of their scope.
- **Retention.** Entries older than *Keep the activity log for* (365 days by default; only Owners change it) are deleted once a day, and the clean-up is itself recorded.

---

## 4. Infrastructure: clusters, nodes, storages

### 4.1 Connecting Proxmox

An administrator adds a **cluster** with:

- one or more **API hosts** (several for a real cluster — the client fails over between them),
- the port,
- an **API token** (`USER@REALM!TOKENID` + secret). The secret is stored encrypted and never shown again, never logged and never sent to the browser,
- the Proxmox **resource pool** the token works in.

On save the panel **tests the connection** and **detects automatically** whether the host is a standalone node or a cluster.

**Least-privilege tokens.** Proxmotion only needs VM rights on its resource pool. The **permission check** (*Clusters → Check permissions*) lists both **missing** and **excess** privileges, so a root-equivalent token is flagged. The guide documents the exact roles (for example `PVEVMAdmin` + `PVEPoolAdmin` on the pool, a role with `Sys.Audit`, `Datastore.Audit` and `SDN.Audit` on `/`, `PVEDatastoreUser` on `/storage`, `PVESDNUser`, `PVETemplateUser` on templates outside the pool). Outside its resource pool the panel lists, counts and acts on nothing but those templates, and the check reports any VM right on `/vms` as excess (ADR 0071), plus `VM.Console` and the guest agent privileges (`VM.GuestAgent.*` on PVE 9, `VM.Monitor` on PVE 8).

**No SSH to hypervisors.** The panel talks to Proxmox only through its HTTP API, and to the inside of VMs only through the QEMU guest agent via that API.

### 4.2 Synchronisation

`php artisan infra:sync` (scheduled every 5 minutes, or *Sync now* on a cluster) reads from Proxmox:

- nodes with their online state and capacity,
- storages (type, shared flag, content types, size),
- storage health: ZFS pool states, LVM thin pool metadata, the Ceph cluster Proxmox manages, and each node's physical disks with their SMART result and SSD wear ([ADR 0047](../adr/0047-storage-health.md)),
- network bridges,
- QEMU templates (offered when adding OS templates, with a name guess for distribution and version),
- running VMs (used for adoption and drift reports).

Columns owned by the sync cannot be changed through forms.

### 4.3 Node settings

Per node, administrators set:

- **Active / maintenance** — nodes in maintenance are skipped by automatic placement,
- **over-commit** for CPU, memory and disk, in per cent (100 % = the hardware), with a preview of what can be sold, what servers have booked and what is left; the cluster keeps defaults that new nodes start with and can set them on every node at once ([ADR 0058](../adr/0058-suspend-mode-template-copies-and-over-commit.md)),
- **maximum number of servers**,
- **API address** — where servers moved in from other clusters land; empty uses the node's address from the sync ([ADR 0037](../adr/0037-moving-servers.md)).

### 4.4 Storage settings

- **Use for servers**: whether automatic placement may put disks on it.
- **Shared vs. local**: on local storage (LVM-thin, ZFS, dir) the template must exist on the target node; on shared storage (Ceph RBD, NFS, iSCSI) any node of the cluster can use it.

### 4.5 Storage health

Each sync judges every storage and disk as healthy, warning or critical ([ADR 0047](../adr/0047-storage-health.md)): space used and LVM thin pool metadata used against the thresholds on *Panel settings → General* (85 % and 95 % by default), the state of a ZFS pool (`DEGRADED` is a warning, `FAULTED` and the like critical), the health of the Ceph cluster Proxmox manages, a failed SMART check, SSD wear, and disks Proxmox stopped reporting. The cluster page shows the result per storage and per disk with what is wrong, plus Ceph's own checks; the cluster list and the dashboard point at clusters that need attention. Administrators get an email (event *A storage or disk is in worse health*) when something gets worse. A disk that disappeared stays listed until an administrator deletes it.

### 4.6 What a node runs

Since 1.1.0 ([ADR 0098](../adr/0098-node-system-information.md)) the node page shows what Proxmox reports about the host itself:

- the version of Proxmox VE and the Debian release of its package repositories,
- the running and the installed kernels, and whether a newer one waits for a restart,
- the last start, UEFI or legacy BIOS, and Secure Boot for a UEFI start,
- processor model, sockets, cores, threads and architecture.

The sync reads it. What Proxmox does not report is shown as unknown, never guessed, and nothing is changed on the node.

### 4.7 Node updates

*Node updates* ([ADR 0099](../adr/0099-node-updates.md)) lists the updates waiting on every node, with their publisher and versions, and shows:

- which nodes wait for a restart into a newer kernel,
- when a node last fetched its package lists, and whether that failed,
- its package repositories and what Proxmox says is wrong with them,
- the Proxmox packages that the nodes of a cluster run in different versions.

The panel never installs an update, refreshes the lists or restarts a node; the page says how to do that in Proxmox.

### 4.8 Maintenance windows

*Maintenance windows* ([ADR 0100](../adr/0100-node-maintenance-windows.md)), linked from a node's page and from *Node updates*, plan when a node is worked on:

- at the beginning the node goes into maintenance, so no new server is placed on it; optionally its servers move to other nodes of the cluster, running ones without a stop,
- the page shows how many servers are left on the node and what the checks say,
- at the end the panel checks that the node is online, was read recently, has its storages and bridges back, and that no kernel waits for a restart; ending it although a check failed needs a confirmation,
- a window can end by itself once every check passes; otherwise administrators are told when it runs past its planned end,
- earlier windows stay listed with who planned them, why, and what failed.

The panel never restarts a node, installs an update or stops a server for a maintenance.

### 4.9 Physical disks

*Node updates → Physical disks* lists the disks of all nodes, the worst first ([ADR 0101](../adr/0101-physical-disks.md)):

- path, manufacturer, model, serial number, type, size and what uses the disk;
- SMART's result, temperature, rated life left and the counters the disk reports: hours in use, starts, replaced and pending
  sectors, uncorrectable errors, spare blocks, data written (NVMe);
- *Gives no SMART data* for virtual disks, USB disks and disks behind a RAID controller, *SMART could not be read* when a reading
  failed; the last counters then stay with their time;
- *New* for seven days after a disk appeared, *Missing since* for one Proxmox no longer reports, which can be deleted from the
  list after it was replaced.

Filters show the disks that need attention, are new, are missing or could not be read. The panel only reads: it starts no
self-test and changes nothing on a disk.

### 4.10 Storage pools

Open *Storage pools* from *Physical disks* or a node ([ADR 0102](../adr/0102-storage-pools.md)).
The page lists directories, LVM volume groups, thin pools and ZFS pools on nodes in your scope.
Search by name, group, device or storage. Filter by type, cluster, health, missing pools or pools no storage uses.

Thin pools show data and metadata usage. An inactive thin pool raises a warning.
The panel reads thin pool and ZFS lists at every sync. It reads the full inventory with the disks
(every 10 minutes by default). A failed reading keeps the last list.

[ZFS pools](../adr/0103-zfs-pools.md) show raw size and allocation, including parity.
Check the state, fragmentation, deduplication ratio and last scan. Expand *Devices and errors*
to see read, write and checksum errors. The page warns when a known scrub date is over 35 days old.
Known data errors are critical. Only storages send pool alerts.

You need `nodes.view` to see it and `nodes.manage` to forget a missing pool.

*How to add a pool* builds a command in your browser. The panel creates nothing.
For ZFS, select unused disks, the RAID level, `ashift` and compression.
Check each device and serial number on the node before running the command as root.
**Everything on every selected disk will be lost.**

#### Network storage

Open [Network storage](../adr/0104-network-storage.md) from *Storage*
Search by name, server or target. Each NFS or SMB/CIFS storage shows which nodes
reach it and how many panel servers and backups use it. The total counts each reachable share
once across the clusters you can see.

The first failed reading shows when a node lost access. The second raises a warning.
The problem is critical for server disks or a storage marked *Use for backups*.
An offline node gives no new reading. Disabled storages and excluded nodes raise no alert.

Add storage in Proxmox under *Datacenter → Storage → Add*. Check access from each node.
On the cluster page, tick *Use for backups* or *Use for servers*.
You need `nodes.view` to see the page and `nodes.manage` to forget a missing record.
Forgetting a record changes only the panel.

#### SAN storage

Open [SAN storage](../adr/0105-san-storage.md) from *Storage*.
It lists iSCSI, Fibre Channel and NVMe-oF LUNs, each once per cluster: size, what uses it, and how many
of the expected paths work on every node. *Without redundancy* counts LUNs one lost path would stop.
Below are the iSCSI sessions of each portal. The nodes need Proxmox VE 9.3 or newer.

A LUN that loses a path raises a warning, one in use without any path a critical alert. You are also
told when a node does not see the LUN of a shared LVM storage it may use.

In Proxmox, open *Datacenter → Storage → Add → iSCSI* and turn on *Multipath* when the storage has
several paths. Then add *LVM* on the LUN with *Shared* ticked. The panel changes none of this.
You need `nodes.view` to see the page and `nodes.manage` to forget a LUN a node no longer reports.

---

#### Storage

[Storage](../adr/0108-storage-center.md) brings the pages above and below together: every storage with its
space, its growth over 90 days and when it will be full, and one list of everything that needs attention in
storages, disks, pools, networks, SAN, Ceph and server backups. It can be limited to a cluster or a node.

#### Server backups and storage capabilities

[Server backups](../adr/0107-backup-states-and-storage-capabilities.md) lists the backups of all servers,
where they are, and servers whose scheduled backup is late. The panel compares them with their storages
about once an hour. It marks missing ones, and on a Proxmox Backup Server verified, failed, encrypted and
protected ones. *Storage capabilities*, opened from *Storage*, shows what each storage can do:
disks, templates, linked clones, snapshots and backups.

#### Ceph

Open [Ceph](../adr/0106-ceph.md) from *Storage* or a cluster. It shows the health, usage, OSDs,
pools, placement groups, recovery, CephFS and services of the Ceph cluster Proxmox manages. The panel
only reads, and alerts on every new health check.

## 5. Locations, placement groups and placement

Each location may have a **hostname template** ([ADR 0031](../adr/0031-generated-hostnames.md)), e.g. `ip-{ip}.example.com`. A server ordered there without a hostname (admin form, API, or a WHMCS/WISECP order without a valid domain) is named from its primary address (`ip-203-0-113-5.example.com`; `{vmid}` and `{location}` work too), and that name becomes the PTR of its primary IPv4 and IPv6 addresses. Its Proxmox VM is named after that hostname, so cloud-init (or Cloudbase-Init on Windows) sets it at the first boot; the VM's notes and tags carry its primary addresses, so it can still be found by address in Proxmox. Without a template a hostname is required, and the billing modules fall back to `vps<service id>`.

### 5.1 Placement groups

A **placement group** ([ADR 0020](../adr/0020-placement-groups.md)) is a named set of nodes of one location, optionally with the storages disks may go to (otherwise the nodes' *Use for servers* storages). Typical uses: keep a plan on one CPU generation, or on NVMe nodes only.

- Packages may name one or more groups; only the groups of the ordered location count.
- A group that a package uses cannot be deleted.
- Groups live only in the panel; nothing is written to Proxmox.

### 5.2 Automatic placement

When a server is ordered through the API (or created from a package in the admin panel), the **placer** picks a node that:

- belongs to the requested location (and to one of the package's placement groups, when it names any),
- is online and **not in maintenance**,
- has the required network bridge and a usable storage,
- has enough free **vCPU, memory and disk after over-commit**, and a free **server slot**.

Among those, the node with the **least memory used after placement** wins. Every refusal names the check that failed (`InsufficientCapacity`, `NodeUnavailable`, …).

### 5.3 Atomic reservation

VMID, IP addresses and node capacity are reserved **inside a database transaction and a per-location lock**, so two orders arriving at the same moment never receive the same VMID or IP. VMIDs come from Proxmox's `cluster/nextid` and are additionally locked panel-side; *Panel settings* sets the lowest VMID the panel uses.

---

## 6. Networking: IP pools, network models, rDNS

### 6.1 IP pools

An **IP pool** has: version (IPv4 / IPv6), network model, location, CIDR, gateway, netmask, optional VLAN tag, bridge and an rDNS driver.

For IPv4 pools the panel **generates the addresses** of the range. Each address can be **reserved** (never allocated), given a **MAC address** (for routed/failover IPs with a provider-issued virtual MAC) and **notes**. Addresses can be edited in bulk, and *Keep only* trims a pool to a sub-range.

### 6.2 Allocation

- **IPv4**: from the first pool of the location and network model with room — or, in the admin create form, from a chosen pool, optionally with addresses ticked by hand (the first is the primary).
- **IPv6**: the next free address of an IPv6 pool. IPv6 is **optional per location**: if there is no active IPv6 pool for the network model, the server gets IPv4 only. An IPv6 pool that has run out fails the operation.
- A package says how many IPv4 and IPv6 addresses a server gets. **Additional addresses** are configured **inside the guest** by the guest agent ([ADR 0009](../adr/0009-additional-addresses-inside-the-guest.md)) and kept across reboots by a systemd unit.
- On termination addresses are released (their PTR records removed).

### 6.3 Network models

| Model | How it works | State |
|---|---|---|
| **Bridged public IP** | The VPS gets a public IPv4 directly on a bridge (optional VLAN), shared subnet gateway | Built |
| **Routed / failover IP** | Extra IPs routed to the host (OVH/Hetzner style): `/32` with an on-link gateway route, or a provider virtual MAC stored on the address | Built; the guest side checked on 10 December 2026, the provider side not |
| **IPv6** | Per-VPS addresses from a pool; combinable with any IPv4 model | Built (address mode) |

### 6.4 Anti-spoofing

Every VPS gets the Proxmox firewall with **`ipfilter` and `macfilter`** enabled and an ipset of exactly its own addresses, so a customer can only use the IPs assigned to them. The ipset follows address changes.

([ADR 0033](../adr/0033-anti-spoofing-that-works.md)) What this stops and what keeps it working:

- **ARP spoofing**: Proxmox's ebtables rules drop ARP packets whose sender address is not in the ipset, so a server cannot answer ARP for a neighbour's or the gateway's address. **IP and MAC spoofing**: other source addresses and MAC addresses are dropped.
- **Rogue router advertisements** (`radv: 0`) and **rogue DHCP servers** (two outgoing DROP rules for DHCP and DHCPv6 server replies) are stopped too. All options are written explicitly.
- **The datacenter firewall must be on, with ebtables.** The sync reads both; while either is off, the cluster page and list warn and **no new servers are placed on that cluster** (a chosen node is refused). The panel does not turn it on itself.
- **Changes made in Proxmox are noticed**: each sync compares the VM firewall of 20 servers (checked longest ago first) and reports a *firewall* drift: firewall, IP or MAC filter off, router advertisements allowed, a network card without the firewall flag, missing, or with another bridge, VLAN tag or MAC address than the panel recorded (with both values and how to put them right: *Edit IP addresses → Apply again* for VMs, in Proxmox or by a reinstall for containers, and the recorded MAC address in Proxmox first for an adopted VM whose net0 has another one), DHCP rules missing, or an ipset that differs from the panel. Servers with one are marked in the server list, *Anti-spoofing off* when the firewall is wrong and *Network card differs* when only a card is.
- **Enable anti-spoofing** on the server page (adopted servers and servers with a firewall drift) and on the drift turns it on again after a confirmation listing the addresses. Adopted VMs keep their own firewall policies; nothing runs inside the server. *Apply again* also restores `net0`'s firewall flag. Both read the firewall back when they finish, so the drift closes and the page shows *Anti-spoofing on* at once.
- **Not covered:** NDP target spoofing on a shared IPv6 `/64` (Proxmox does not check the target address of neighbour advertisements); give each server a routed `/64`.

#### 6.4.1 Isolation

([ADR 0034](../adr/0034-guest-isolation.md)) Anti-spoofing stops a server from pretending to be another; isolation stops it from **talking** to others:

- **Neighbours**: an IP pool's *Isolate servers from each other* (off by default, as at most providers; anti-spoofing already keeps servers from taking each other's addresses) keeps servers with its addresses from reaching each other at all, also through the gateway and also when they belong to one customer. The gateway stays reachable; servers in other pools are reached through the router as before. Turn it on only for a pool whose servers must not reach each other at all.
- **Protected networks**: servers cannot open connections to the Proxmox nodes of their location (their bridge addresses, learned by the sync), to the location's *Protected networks* (location form, one address or CIDR per line, e.g. a management network) or to the protected networks on *Panel settings* (every location, e.g. the panel's address). This also means no DNS or NTP from a node that is the servers' gateway.
- **How**: up to three IP sets (`pm-isolated`, `pm-gateways`, `pm-protected`) and five rules on top of each VM firewall, written with anti-spoofing; only the ones a server needs, so turning a pool's isolation off removes its neighbour rules and sets. Nothing is written to the datacenter firewall and the token needs no new privileges. Address changes keep the sets right.
- **Existing servers** change only when an administrator presses *Enable anti-spoofing*: the firewall drift lists missing or reordered isolation rules and IP sets that differ (also after a pool's isolation or a location's protected networks change).

#### 6.4.2 Server firewall

([ADR 0035](../adr/0035-server-firewall.md)) A firewall per server that customers (billing API and modules) and administrators (server page) manage, in the spirit of VirtFusion's:

- **Rules always apply**, top to bottom. What happens to traffic no rule matches is the server's **default policy**: *allow* (the default, everything else comes in as before; e.g. one `block 3389/tcp` rule closes RDP) or *block* (only what the rules allow comes in). What the server sends is never filtered, and answers to its own connections come back.
- **Rules**: inbound only, at most 50, in order: allow or block, TCP, UDP, ICMP or any, a port or range (`22`, `1000-2000`), a source address or CIDR (empty: anywhere), a comment. Every change is an `apply_firewall` task and is audited.
- **Default rule**: switched to *block* without a rule that allows anything, a server gets SSH (`22/tcp`) on Linux or RDP (`3389/tcp`) on Windows, an ordinary rule that can be narrowed or deleted. A reinstall onto the other platform swaps it while it is the only, untouched rule; otherwise the task says that no rule lets SSH or RDP in.
- **Rule sets** (*Admin → Firewall rule sets*): prepared rules with a default policy that customers apply in one go (replacing their rules and policy, or adding to their rules); a package can start its new servers with one. The page warns about rule sets that let neither SSH nor RDP in.
- **App ports**: the `firewall` ports of the server's apps (e.g. WireGuard's UDP port) are opened while it blocks by default, as soon as the installer starts, and closed once the app is uninstalled.
- **How**: the panel writes one block of rules on top of the VM firewall (isolation, DHCP, app ports, the server's rules), all with comments starting with `Proxmotion`, and rewrites it whenever it differs; rules added in Proxmox by hand stay below it. The firewall check reports changed rules and an open policy as a firewall drift.
- The console never goes through the network: a customer who locks themselves out can still get in.

#### 6.4.3 SSH keys

([ADR 0049](../adr/0049-ssh-keys-on-running-servers.md)) The public keys root (Administrator on Windows) logs in with, managed on a running server by customers (billing API and modules) and administrators (the *SSH keys* tab of an active server's page: a table of the keys with name, type, fingerprint, copy and delete, a filter for long lists, and a note while a change runs):

- **The list** starts with the keys of the server's creation or last reinstall; keys are added (one or several, at most 20 per server unless *Panel settings → Servers* allows more, up to 100) and deleted from it. ed25519, ECDSA and RSA (2048 bits or more) keys; DSA keys are refused.
- **How**: every change is a `change_ssh_keys` task that runs the `ssh_keys_changed` guest script (defaults for Linux, FreeBSD and Windows, `ssh-keys.sh` / `ssh-keys.ps1`, which administrators may replace per OS template): deleted keys are removed from `authorized_keys` (Windows: `administrators_authorized_keys`, and the Administrator's own file), new ones appended; lines the panel does not know stay. Proxmox's cloud-init `sshkeys` are left alone, so the server keeps its SSH host keys.
- **Only once it worked**: the list changes when the script succeeded. A failing script or an agent that does not answer fails the task, and the same change can simply be sent again.
- Keys added inside the server by its owner are not touched. **Read from the server** (admin only) reads root's `authorized_keys` through the guest agent: managed keys missing there are marked *Not in the server*, and keys only the server has are listed with **Manage**, which lets the panel list and delete them without changing the server.
- A reinstall keeps the keys unless it is given others (an empty list removes them).

### 6.5 Changing the primary address

([ADR 0011](../adr/0011-changing-the-primary-address.md)) The billing API (`POST /servers/{id}/primary-address`) can make another address the **primary**; administrators do the same with *Edit IP addresses* (6.5.1):

- **swap** with one of the server's additional addresses, or
- **replace** it with a free address from a pool (the old primary is released).

The change is applied inside the guest (new default route; the new primary becomes the first address so `hostname -I` reports it). The cloud-init `ipconfig0` is deliberately left unchanged, because changing it would give cloud-init a new instance id and regenerate SSH host keys.

### 6.5.1 Editing a server's addresses

([ADR 0028](../adr/0028-editing-server-addresses.md)) On the admin server page, *IP addresses* offers:

- **Edit IP addresses**: in one change, add the next free or a specific address of a pool on the server's bridge and VLAN, remove chosen addresses, and choose the primary of each IP version. The server keeps at least one address of each version it has; a removed primary needs a new one in the same change.
- **Remove** next to each additional address.
- **Apply again**: sets the firewall IP set to exactly the server's addresses and configures them inside the guest again, changing nothing in the panel (for a guest that lost an address).
- Additional addresses survive the guest's own network service setting the interface up again: on systemd-networkd (netplan) they are written into a drop-in next to the interface's network file, on NetworkManager a dispatcher hook and on ifupdown an `if-up.d` hook add them again. cloud-init's own files are never changed, so after `netplan apply` a server whose primary was changed sends from cloud-init's address again until **Apply again** or a restart.

The server's address counts follow the change; the package keeps its own. This is admin-only: billing systems change the number of addresses through *Change resources*.

### 6.6 Reverse DNS

([ADR 0003](../adr/0003-reverse-dns-drivers.md))

- PTRs can be set or removed for any **public** address of a server (admin page, API, WHMCS and WISECP client areas).
- Each IP pool chooses a **DNS provider**:
  - `none` — the panel records PTRs and offers a **CSV export** plus *Mark as applied* for providers who manage DNS elsewhere;
  - `powerdns` — PTRs are published to a PowerDNS reverse zone through its API (connection test included).
- Optional **forward confirmation**: the hostname must resolve to the address before the PTR is accepted.
- PTRs are removed when an address is released, and PTRs equal to the old hostname follow a hostname change.
- A hostname generated from the location's template is set as the PTR of the primary addresses at creation (no forward check: the template is the administrators' own domain).

---

## 7. OS templates and guest scripts

### 7.1 OS templates

An **OS template** maps a Proxmox template VM (per node, or per cluster on shared storage) to a named operating system offered to customers.

Requirements of every template: **cloud-init** and the **QEMU guest agent** installed, with `agent: 1`. Guides:

- [OS templates](../guides/os-templates.md) — from cloud images, with `deploy/proxmox/prepare-images.sh` (build images off-node, natively or in Docker) and `build-templates.sh` (create templates on the node with `qm`/`pvesh`).
- [ISO templates](../guides/iso-templates.md) — building a Linux template by hand from an ISO.
- [Windows templates](../guides/windows-templates.md).
- [FreeBSD templates](../guides/freebsd-templates.md) — FreeBSD 14 and 15 with UFS; the panel runs FreeBSD versions of its default scripts on them ([ADR 0048](../adr/0048-freebsd-templates.md)); apps are not offered.

Operating systems are the administrators' own list ([ADR 0026](../adr/0026-operating-systems-of-administrators.md)): in the *Operating systems* section of the page they add a system (a name such as "Ubuntu", and Linux or Windows) and its versions (26.04, 24.04, …). The list starts empty. Each template is of one of those versions, picked from a single list; its system, version and platform (which picks the guest scripts) come from it.

Apps are offered on the versions administrators tick for each app, on the editor's *Requirements* tab or with *Choose systems* on the *Apps* page; a tick is saved at once, no publishing needed. What a recipe says it runs on is only a suggestion there (*Tick the suggested ones*).

**Icons.** Systems and templates show an icon in their lists, in the server wizard, when reinstalling and on the server page, and `GET /api/v1/os-templates` gives it as `icon_url`. Well-known distributions and Windows have a built-in one; each system or template can use another built-in icon, an uploaded SVG, PNG or WebP, or an HTTPS address ([ADR 0114](../adr/0114-icons-of-operating-systems.md)).

**Name guess.** When templates are found on Proxmox, the panel guesses the distribution and version from the template's name and fills in the form.

**Check against a server.** For a Linux template, the panel reads `/etc/os-release` of one of its active servers through the guest agent and fills the edit form with what it finds (never saving automatically).

**Copying a template to a node.** Proxmox clones a template to another node only onto shared storage, so a template on local storage serves only its own node. *Copy to a node* next to each VM template on the cluster page clones it on its node, moves the clone offline to the chosen node's local storage and makes it a template there, serving the same OS templates ([ADR 0058](../adr/0058-suspend-mode-template-copies-and-over-commit.md)).

**Inactive templates** are hidden from customers and the API but can be used in the admin create form to **try a template**: such a server has no billing system and is a **test server**.

### 7.2 Guest scripts

([ADR 0010](../adr/0010-guest-scripts-per-os-template.md), [ADR 0023](../adr/0023-guest-script-drafts-and-run-logs.md))

After certain events, the panel runs a script inside the server through the guest agent:

| Event | Default script does |
|---|---|
| `provisioned` | First-boot work after creation or reinstall |
| `addresses_changed` | Configures additional / changed addresses and the default route |
| `disk_resized` | Grows the partition and file system right after a disk upgrade |
| `password_reset` | Changes the root (Windows: `Administrator`) password; failing fails the reset |
| `hostname_changed` | Renames the host, keeps `/etc/hosts` across reboots (Windows: rename at next restart) |

Defaults ship for Linux (`resources/guest/linux`), Windows (`resources/guest/windows`) and FreeBSD (`resources/guest/freebsd`, for templates whose operating system has the slug `freebsd`, ADR 0048). Under *OS templates → Scripts* administrators can:

- write an **override** per template and event (audited),
- keep it as a **draft** and **try it** on a server (optionally with an `sh -x` trace),
- **publish** or discard the draft,
- read the **log of every run** (source default / published / draft, exit code, inputs, encrypted stdout/stderr; nothing for password scripts), kept for 90 days.

The page opens with a timeline of when each script runs during a create or reinstall and on later changes, and shows each script's inputs and time limit (5 minutes; 1 for the password script).

**Custom scripts** ([ADR 0043](../adr/0043-custom-guest-scripts.md)): besides the five fixed scripts, administrators add their own scripts to a template, as many as they need. Each has a name and its triggers: **run by hand** (then it is offered under *Run script* on the server page of the template's servers) and/or **after** any of the five events, where it runs after the fixed script (also when the event has none), in the order of the list. Drafts, trials and run logs work as above; a failing custom script only leaves a note on the operation, while a run by hand fails its task. Custom scripts get `server`, `hostname`, `mac`, `trigger` (the event, `manual` or `trial`), `addresses` and the event's inputs, never a password. Billing systems can neither see nor run them.

Only these scripts and recipe scripts ever run inside a VPS. Free-form commands from customers or the API are never executed.

### 7.3 Building templates from ISO in the panel

**(planned)** — [ADR 0006](../adr/0006-template-builder-from-iso.md) describes a *Build from ISO* pipeline; today templates are built with the scripts and guides above.

---

## 8. Packages

A **package** (plan) defines:

- vCPU cores, memory (MiB), disk (MiB),
- traffic quota (bytes) and port speed (Mbps → Proxmox `rate=`), and optionally the lower port speed over the quota ([ADR 0087](../adr/0087-lower-speed-over-the-traffic-quota.md); not copied: editing it changes it for all servers of the package),
- optional **CPU and disk limits** ([ADR 0034](../adr/0034-guest-isolation.md)): a CPU limit in cores (`cpulimit`, e.g. 1.5), a CPU weight on a busy node (`cpuunits`), and the boot disk's read and write speed in MB/s and operations per second (`mbps_rd`/`mbps_wr`, `iops_rd`/`iops_wr`); empty is unlimited. Servers take them from their package on creation and package changes; custom servers and *Change resources* take them by hand. The billing API accepts no overrides for them,
- number of IPv4 and IPv6 addresses,
- backup quota,
- allowed **network models**,
- optional **placement groups**,
- optional **OS templates** ([ADR 0040](../adr/0040-package-os-templates.md)): the templates its servers may be created or reinstalled with; none means any. A server keeps its template when its package changes; the new package applies on the next create or reinstall,
- optional **reinstall limit** ([ADR 0045](../adr/0045-reinstall-limits.md)): how often the billing system may reinstall a server within the last N days (0: never; empty: unlimited). Unlike resources it is not copied: editing the package changes it for all its servers at once, unless a server has its own limit (*Reinstall limit* on the server page, which also resets the count). Only reinstalls through the billing API count, failed ones do not, and administrators are never limited. Over the limit the API answers `409` with `error: reinstall_limit_reached` and `available_at`; `GET /servers/{id}` returns `reinstalls`, and the WHMCS client area shows how many are left.

Units are consistent everywhere: disk and memory in **MiB**, traffic in **bytes**, port speed in **Mbps**.

The billing API can also send **resource overrides** on top of a package (e.g. WHMCS configurable options for extra RAM or IPs), or no package at all with full resources and a network model.

> Traffic quotas are counted and enforced since [ADR 0039](../adr/0039-usage-limits.md): see *Traffic quotas and usage limits* in section 9.

---

## 9. Servers: lifecycle and operations

### 9.1 Server states

```
pending → provisioning → active ⇄ suspended
active → reinstalling → active
*      → terminating → terminated
*      → error
```

A new, reinstalled or unsuspended server becomes `active` once its guest agent answers (or after a wait of 10 minutes; 3 for unsuspend).

### 9.2 Tasks

- One **Task** per operation; it records each pipeline step and its progress.
- Only **one task at a time per server**; a second request gets `409`.
- Pipelines are **idempotent**: a failed or interrupted task can be **retried** and continues where it stopped.
- A failed creation can also be **rebuilt from scratch** (ADR 0032 §7): the VM it left behind is deleted (only one Proxmotion created for that server) and the server is created again with the same VMID, IP addresses and MAC address. The hostname must be typed to confirm; audited as `server.rebuilt`.
- A stuck task (queued, or running without progress for longer than a queue job may run, or past its deadline) can be ended with **Mark as failed**.
- Long Proxmox operations return a UPID; the task waiter follows it until it finishes and handles failures and timeouts explicitly.
- **Creating and reinstalling run in stages** (ADR 0032): while they wait for a clone, the guest agent, Windows setup or cloud-init, the queue worker is free and the task picks up again a few seconds later. Such a task must finish within 120 minutes by default (*Panel settings*).
- The server page lists **every step a task will go through**, including those that depend on the server (hostname script, Windows restart, additional addresses, the template's script, an ordered app), shows **how long each finished step took**, and for a running create or reinstall **roughly how long is left**, from earlier runs with the same OS template (after three of them).
- After every create and reinstall the server is **checked from inside** (ADR 0032 §6): its IP addresses are on its network interface, its gateways answer, DNS resolves (the name on *Panel settings*), its hostname is right and its root file system has the disk's size. The result is a checklist on the server page with **Check again**; a failed check only warns.

### 9.3 Creating a server

From the **billing API** (`POST /servers`) or the **admin create wizard** (*Servers → Create*), in six steps:

1. **Type & location** — *Package* or *Custom* resources.
2. **Resources & placement**
   - *Package*: exactly the package's resources, placed automatically like a billing order; the step shows where it would go and on how many nodes it fits.
   - *Custom*: resources typed by hand; choose a **placement group** (best node inside it) or a **single node** (even one in maintenance) and optionally its storage. A capacity note warns when the server does not fit.
3. **Operating system & app** — template (inactive ones listed last for testing) and optionally an app to install after the first boot.
4. **Network & IPs** — IPv4 pool and hand-picked addresses (optional).
5. **Access & billing** — hostname (optional when the location has a hostname template), root password, SSH keys, billing system and service ids.
6. **Review**.

The **create pipeline**: full clone (or a linked clone when the OS template asks for one and the storage allows it, ADR 0027) → VM config + cloud-init (`ciuser`, password, SSH keys, network, nameservers, guest agent) → grow disk → anti-spoofing firewall → start → wait for the guest agent (Linux: until cloud-init has finished; Windows: until setup has finished) → guest scripts → checks from inside (addresses, gateways, DNS, hostname, disk; only a warning when one fails) → optional app install.

**SSH keys** are validated: ed25519, ECDSA, RSA ≥ 2048 bits; DSA is refused.

### 9.4 Operations on a server

All of these are available on the admin server page; the ones marked ✓ are also in the billing API (and the WHMCS/WISECP client areas).

| Operation | API | Notes |
|---|---|---|
| **Power**: start, shutdown, stop, reboot | ✓ | Shutdown asks the guest first and cuts the power after the *shutdown timeout* of *Panel settings* (120 s by default, [ADR 0058](../adr/0058-suspend-mode-template-copies-and-over-commit.md)); live power state shown |
| **Suspend / unsuspend** (with reason) | ✓ | Suspending shuts the server down (as above) or, with *Suspend mode: pause* on *Panel settings*, pauses it with its memory kept and resumes it on unsuspend; also closes open console sessions |
| **Terminate** | ✓ | Deletes the VM, releases addresses and PTRs, keeps the history |
| **Reinstall** | ✓ | New OS template (or the same), SSH keys, optional app; same VMID, IPs and MAC; the hostname must be typed to confirm in the admin UI |
| **Root password reset** | ✓ | To a password chosen in the billing system, or random; through the guest agent |
| **Fetch the password once** | ✓ | `GET /servers/{id}/password` returns it once, then `410` |
| **Change resources** (upgrade / downgrade) | ✓ | Disk only grows (and is grown inside the guest at once); CPU and memory of a running VM apply at the next restart unless `reboot` is sent; the newest extra addresses are released on a downgrade; the server stays on its node |
| **Change hostname** | ✓ | Renamed inside the guest; PTRs that matched the old name follow; the Proxmox VM name stays ([ADR 0012](../adr/0012-changing-the-hostname.md)) |
| **Change primary address** | ✓ | Swap or replace (see 6.5); in the admin panel part of *Edit IP addresses* |
| **Edit IP addresses**, **Apply again** | — | Add, remove, choose the primary; apply the addresses again (see 6.5.1) |
| **Move** | — | To another node, cluster or location (see below) |
| **rDNS** | ✓ | Per public address |
| **Console** | ✓ (link) | See [Browser console](#10-browser-console) |
| **Apps** | ✓ | Install, cancel, retry, uninstall, upgrade, actions, entitlements |
| **Retry** a failed task | — | Continues the idempotent pipeline |
| **Mark task as failed** | — | For stuck tasks |
| **Test server flag** | — | Lets app drafts be tried on it; never for a server of a billing system |
| **Reset after trial** | — | Reinstalls a test server from its template |

Destructive operations (terminate, reinstall, node/cluster removal) ask for extra confirmation and are audited.

**Moving a server** ([ADR 0037](../adr/0037-moving-servers.md)): *Move* on the server page (active or suspended servers, no other task or running app script) sends it to a chosen node, or to the least used node of a placement group. Three kinds:

| To | How | Addresses | VMID |
|---|---|---|---|
| Another node of its cluster | Proxmox `migrate`, live while it runs; local disks are copied, a disk on shared storage stays | kept | kept |
| Another cluster of its location | Proxmox `remote_migrate` (experimental in Proxmox), live while it runs; the VM firewall is written again on the target | kept | kept when free there |
| A cluster of another location | shut down, copied, started there | new ones from that location; the old primary's PTR moves to the new one | kept when free there |

Moves to other clusters need *Allow moves to other clusters and locations* on *Panel settings*, an *incoming move token* on the target cluster (*Servers from other clusters* on the cluster page: a separate token with `Sys.Incoming`, used for nothing else) and the hostname typed to confirm. Proxmox deletes the old VM once its copy succeeded. Servers with addresses of a routed pool need a tick that the provider routes them to the new node. If a step after the copy fails, *Finish the move* runs the rest again. The server keeps its history of moves; billing systems get `server.moved`. Tested with a faked Proxmox only.

**Live usage** ([ADR 0036](../adr/0036-live-server-stats.md)): the *Overview* tab of an active or suspended server starts with cards for CPU, memory, network (in and out, against the port speed) and disk I/O, each with the last hour as a small line chart, plus the uptime. With Reverb running, `servers:stats` pushes new figures every 10 seconds to every open page of that server; without it the page asks every 10 seconds. Only servers whose page is open are asked for. Under them, a *Disk space* card shows how full a running server's file systems are (the root one first, with a bar per file system), read from its guest agent at most once a minute, since Proxmox reports no disk usage for VMs. Admin panel only; not tested against a real Proxmox or Reverb yet.

**Traffic quotas and usage limits** ([ADR 0039](../adr/0039-usage-limits.md)): `usage:collect` reads `/cluster/resources` of every cluster every 5 minutes and adds each server's traffic since the previous run to its month (from the *traffic reset day* of *Panel settings* on; counted in + out, out or in). A server over its quota gets a violation and, when *When a server is over its quota* is *Suspend the server*, is suspended with the reason; the panel unsuspends it again when the next month starts or its quota is raised, and an administrator or billing system that unsuspends it earlier lets it run for the rest of the month. With *Lower its port speed* ([ADR 0087](../adr/0087-lower-speed-over-the-traffic-quota.md)) it stays online with unlimited traffic at a lower speed instead (the package's *Port speed over the quota*, else the one of *Panel settings*, 100 Mbps by default) and gets its own speed back at the same moments, without a restart; a server that is busy or could not be changed is tried again. Optional **usage limits** (CPU and memory in per cent, disk I/O in MB/s, network in Mbps) apply to the average over a time window (15–1440 minutes): over one, the server is only recorded, stopped (the customer may start it again) or suspended (until someone unsuspends it). The server page shows the month's traffic against the quota, the latest violations and why the panel suspended it, with *Exempt from usage limits* (recorded, never acted on); the dashboard lists servers over their limits. Billing systems get `server.usage_exceeded`, the usual `server.suspended` / `server.unsuspended`, and the month's traffic and `suspension_cause` on every server; a billing system that suspends a server the panel suspended takes the suspension over. Everything is off until set on *Panel settings*. Tested with a faked Proxmox only.

**Usage history** ([ADR 0050](../adr/0050-usage-history.md)): every collection also rolls its samples up into hours (kept 35 days) and days (kept 400 days). The *Usage* tab of a server page shows CPU, memory, network and disk I/O over the last 24 hours, 7 days, 30 days or 12 months as line charts, and the traffic per hour, day or month as bars. Billing systems read the same with `GET /servers/{id}/usage`; the WHMCS client area draws CPU, network and traffic for the chosen range. Tested with a faked Proxmox only.

**Snapshots** ([ADR 0051](../adr/0051-snapshots-and-backups.md)): a server may have as many snapshots as its package's *snapshot slots* (or its own, for custom servers and billing options). A snapshot keeps the disk and settings, not the memory, on the server's own storage (thin LVM, ZFS, Ceph RBD, qcow2 files, and LVM with volume chains; ZFS and volume chains roll back to the newest snapshot only). The *Backups* tab of a server page takes one with an optional label, rolls back to one (the hostname typed to confirm) and deletes one; billing systems do the same through the API, the WHMCS client area and a WISECP tool. After a rollback the panel writes back the current resources, port speed, disk size and firewall, and inside the server its addresses, hostname and SSH keys; the root password is the one of the snapshot's time. A reinstall deletes the snapshots, the disk grows while there are any only on LVM-thin, ZFS, Ceph RBD, qcow2 files and LVM with volume chains, and *Reset after trial* rolls a test server back to its snapshot labelled `trial base`. Tested with a faked Proxmox only.

**Backups** ([ADR 0051](../adr/0051-snapshots-and-backups.md) §4): a server may have as many backups as its *backup slots*. A backup is a full copy made by Proxmox's vzdump (snapshot mode, so the server keeps running) on a storage ticked *Use for backups* on the cluster page (a directory, NFS or CIFS storage, or Proxmox Backup Server); the backup goes to the ticked storage with the most free room that the server's node reaches. The *Backups* tab lists them next to the snapshots with size and operating system, takes one, restores one (the hostname typed to confirm) and deletes one; a running backup can be stopped from the task list. Billing systems do the same through the API, the WHMCS client area and a WISECP tool. A restore replaces the VM's disks (and deletes its snapshots), then the panel writes back its state as after a rollback; the operating system and root password become those of the backup. Backups survive reinstalls and are deleted when the server is terminated; one the server can no longer reach after a move is listed as not restorable. Backups and restores have their own time limit on *Panel settings → Backups* (6 hours by default).

**Manual backups with full slots** ([ADR 0074](../adr/0074-customer-backups.md) §1). When every slot holds a scheduled backup, the panel names the oldest one before submission. The API returns its UUID, label and time in `replaces`. The task deletes that copy first. If deletion fails, the task stops. If the new backup fails, the old copy is already gone. A full set containing a manual backup or a count above the quota requires a separate deletion first.

**Scheduled backups** ([ADR 0051](../adr/0051-snapshots-and-backups.md) §6): a package can back up its servers daily, weekly or monthly. Administrators can override it on the server's *Backups* tab, which shows the effective schedule, panel time zone and next due time. Weekly backups have a fixed weekday per server. Monthly backups use day `1 + (server ID mod 28)` of the window's start month, even across midnight or a repeated hour. The panel skips missed windows. The panel queues them every ten minutes in the *backup window* of *Panel settings → Backups* (01:00–06:00 by default, panel time zone; a window may end on the next day), spread over its first half, with at most a set number running at once per node (1) and per backup storage (2), manual backups included; a busy server is tried again until the window ends. Once the slots are full, each scheduled backup deletes the oldest scheduled ones; manual backups are never deleted automatically, and while they fill every slot no scheduled backup is taken (the server page says so). A failed scheduled backup emails administrators (event *A scheduled backup failed*). *Keep backups of terminated servers* keeps them for some days after a termination (0 by default: deleted with the server), listed under the terminated server where administrators can delete them; `backups:prune` deletes them daily afterwards. Billing systems see the schedule and the next one in `GET /servers/{id}/backups` and the package's in `GET /packages`; the WHMCS client area and the WISECP tool show them. Tested with a faked Proxmox only.

**[Server backup exports and downloads](../guides/backup-exports.md)** (ADR 0074). Configure a read-only mount, SFTP or SMB reader per storage. Administrators can download archives or export verified copies to S3, SFTP, Windows or NAS shares (SMB, ADR 0084) and Google Drive. Packages control customer destinations. The API issues single-use links lasting 60 seconds. Backups on a Proxmox Backup Server are downloaded as a `.tar.gz` of the disk images, not exported (ADR 0085). Real storage verification and billing module delivery remain open.

#### What administrators see besides (1.0.9)

- **Seen inside the server** ([ADR 0089](../adr/0089-addresses-seen-inside-a-server.md)): the addresses, host name and system the guest agent reports, each address marked as assigned here, not assigned, or belonging to another server. For comparison only.
- **Rights and limits** ([ADR 0090](../adr/0090-rights-and-limits-of-a-server.md)): every limit next to the package's, *Reset to the package* and *Follow the package*.
- **Internal notes** ([ADR 0091](../adr/0091-internal-notes.md)) on servers, nodes and clusters, with permissions of their own; never shown to customers or billing systems.
- **Task details** ([ADR 0092](../adr/0092-details-of-the-task-history.md)): who started a task, how long it took, where the server was and what changed.

#### Operations on many servers (1.0.9)

Tick servers in the list and start, shut down, restart, move or give them another storage in one operation, or empty a whole node or storage from the node's page ([ADR 0093](../adr/0093-operations-on-many-servers.md)):

- A **plan** comes first: where each server goes, whether its disk is copied, and why one cannot be done now. Without a chosen node every server gets one with room.
- **A few at a time** (1 to 10). The operation can be paused, continued and cancelled; failed servers can be tried again.
- Every server goes through the checks of its own page, with the rights of the administrator who started it.

#### Giving a server an address back (1.0.9)

*Edit IP addresses* also works for a server without any address. It lists the pools of the location that cannot be used with the reason, and shows the addresses after the change. *Assign…* takes over a free pool address that was seen inside the server ([ADR 0097](../adr/0097-address-recovery.md)).

### 9.5 Windows guests

Windows templates are supported by the data model and default guest scripts exist (`addresses.ps1`, `disk.ps1`, `hostname.ps1`, password for `Administrator`), with a [Windows template guide](../guides/windows-templates.md). They have **not run on a real Windows guest yet**.

---

## 10. Browser console

([ADR 0002](../adr/0002-console-websocket-proxy.md))

- A **noVNC** console in the browser for KVM servers.
- The customer's browser **never connects to Proxmox**. A small Node.js relay (`deploy/console-proxy`) sits between them.
- The panel asks Proxmox for a VNC ticket and stores it under a **single-use, 15-second ticket**. The browser receives only that ticket and a one-time VNC password — never the Proxmox ticket or token.
- **One session per server**; sessions end after **60 minutes**, or **15 minutes idle**, or as soon as the server stops being active (heartbeat every 15 s).
- **Customers** get the console through `POST /servers/{id}/console` (scope `servers:secrets`): a **signed, single-use link valid for at most 60 seconds** that the billing module opens in the customer's browser. This is the panel's only customer-facing page; there is no SSO into the panel.

LXC terminal consoles (xterm.js) are **(planned)** with LXC support.

---

## 11. App Marketplace

The App Marketplace is the equivalent of OVH's "install with an application": one-click installation of software inside a VPS, **at order time** or **later** from the billing system's client area.

### 11.1 Bundled apps

| App | Category | Notes |
|---|---|---|
| **OpenVPN** | VPN | Actions: add client (returns a `.ovpn` profile), revoke client, list clients; uninstall; upgrade |
| **WireGuard** | VPN | Actions: add client (returns a `.conf`), revoke client, list clients; uninstall; upgrade |
| **Docker** | Container | Choice of version; uninstall; upgrade |
| **Docker + Portainer** | Container | Portainer CE with the first administrator; action: reset password |
| **Coolify** | Container | Official installer, first user created; no uninstall |
| **cPanel & WHM** | Control panel | `license: external` (licence sold separately); official installer; no uninstall |
| **Plesk** | Control panel | `license: external`; action: reset password; no uninstall |
| **aaPanel** | Control panel | Official installer, login read from its output; no uninstall |
| **HestiaCP** | Control panel | Choice of Apache, mail, language; action: reset password; no uninstall |
| **CyberPanel** | Control panel | OpenLiteSpeed edition; action: reset password; no uninstall |
| **Pterodactyl Panel** | Control panel | Game server panel 2.0 (open beta), optional Let's Encrypt; action: reset password; uninstall. Wings nodes are installed separately |
| **FASTPANEL** | Control panel | Choice of database server |
| **LAMP** | Web | Apache, PHP, one database; optional Let's Encrypt |
| **LEMP** | Web | nginx, PHP, one database; optional Let's Encrypt |
| **WordPress** | Web | nginx site, WP-CLI, optional Let's Encrypt; action: reset password |
| **Node.js** | Web | Node.js 22 or 24 from NodeSource, optionally PM2 |
| **WHMCS** | Billing / web | `license: external`; the customer supplies their download address and licence key |
| **IIS** | Web (Windows) | IIS with ASP.NET 4.x and IIS Manager, optionally the ASP.NET Core Hosting Bundle 8.0 or 10.0; uninstall |
| **SQL Server Express** | Web (Windows) | SQL Server 2022 Express, `sa` password, fixed TCP port; action: reset password; uninstall |
| **Chocolatey** | Container (Windows) | Package manager; actions: install, remove and list packages; uninstall |

The last three are Windows apps (Windows Server 2016 and later, Windows 10/11): PowerShell scripts run by the Windows runner ([ADR 0029](../adr/0029-windows-app-runner.md)); they are offered on Windows templates only, and Linux apps on Linux templates only.

None of the bundled recipes has run on a real guest yet; see [Verification status](#17-verification-status).

### 11.2 How installing works

([ADR 0015](../adr/0015-app-marketplace.md), [ADR 0004](../adr/0004-post-boot-delivery-via-guest-agent.md))

1. **Eligibility.** The panel checks that the server's operating system version is ticked for the app, its resources (memory, disk, cores) and network model. Apps that do not fit are **not offered** to customers and requests for them are rejected with `422`. The admin server page lists them greyed out with the reason.
2. **Inputs** declared by the recipe (port, enum, slug, email, domain, password, HTTPS URL, …) are **validated by type** and written into the VPS as `inputs.json`. They are **never interpolated into a script**.
3. A short `install_app` task uses the **guest agent** to write the recipe into the VPS and start the runner (`run.sh`) detached with `systemd-run`. On Windows the recipe goes to `C:\ProgramData\Proxmotion\apps` (readable by SYSTEM and Administrators only) and `run.ps1` runs as a scheduled task as SYSTEM; a script that needs a restart asks for one, and the runner restarts Windows and runs the script again (ADR 0029).
4. The script reports progress to `status.json`; every minute `apps:poll` reads it through the guest agent. **There is no phone-home**: the VPS needs no network path to the panel and no panel token is ever placed on it.
5. **Outputs** (panel URL, usernames, passwords, `.ovpn`/`.conf` files) are read from `outputs.json` / `outputs/` and **stored encrypted**. Billing systems fetch them with the `apps:secrets` scope; administrators see them with *Show details* (audited).
6. The **firewall** ports the recipe declares are opened.

**Install paths**

| Path | How |
|---|---|
| **At order time** | `POST /servers` with `app` + `app_inputs` (WHMCS configurable option, WISECP order answer, admin create form). The last step of the create task starts the install once the guest agent answers; a failed start fails only the installation, not the server. |
| **Later** | *Install app* in the billing client area (API) or on the admin server page. One installation at a time per server. |
| **With a reinstall** | Choose an app while reinstalling. |

Installation states: `queued → installing → installed`; `failed` is retryable; `uninstalling`, `upgrading`, `uninstall_failed`, `upgrade_failed`; `removed` when uninstalled or the server is reinstalled or terminated.

**Cancel and timeouts** ([ADR 0030](../adr/0030-stopping-and-cancelling-app-scripts.md)): administrators (server page) and billing systems (API, WHMCS client area, WISECP Apps tool) can cancel an installing app or a running uninstall, upgrade or action. It fails at once (*Cancelled by …*, the usual `app.*` failure webhook) and the script is stopped inside the server (`systemctl kill` of its unit on Linux, its scheduled task and processes on Windows). A script past its timeout is stopped the same way, and a retry, uninstall, upgrade or action first stops the app's earlier script. Nothing the script did is undone: retry, uninstall or reinstall afterwards.

### 11.3 Uninstall, upgrade, actions

([ADR 0016](../adr/0016-recipe-format-v2.md))

- **Uninstall** runs the recipe's uninstall script (where the recipe has one).
- **Upgrade** moves an installation to the newest published version whose `upgrade.from` range contains its version, asking for any inputs the new version adds. A failed upgrade keeps the old version (`upgrade_failed`).
- **Actions** are labelled scripts with their own inputs and outputs — e.g. add / revoke / list VPN clients, reset a control panel password. They leave the installation `installed`.

Uninstalls, upgrades and actions run as **runs** with their own status; the API returns the latest ten.

### 11.4 Logs

([ADR 0021](../adr/0021-app-script-logs.md)) Everything an installer, uninstall, upgrade or action prints goes to `run.log` inside the VPS. The panel copies new lines every minute (and live, every 2 seconds, while an administrator watches with *Watch* / *Log*), **masks secret inputs and outputs**, and keeps one **encrypted log per attempt and run** (at most 1 MiB, pruned after 90 days). Billing systems never get logs.

### 11.5 Paid apps and licences

([ADR 0019](../adr/0019-paid-apps-and-entitlements.md))

- `billing: free` — always installable.
- `billing: paid` — needs an **entitlement** for that server. Ordering a server with the app grants one automatically; otherwise the billing system grants it (`POST /servers/{id}/app-entitlements`; WHMCS product addons, WISECP add-on values) or an administrator does on the server page. Revoking never removes an installed app. The catalog lists paid apps with `entitled`, and the modules show **Buy** when it is false.
- `license: external` (cPanel, Plesk, WHMCS) — the panel only installs; the licence is sold separately. The modules show a "Licence required" notice.

### 11.6 Recipe format

Each app is a directory `<slug>/` in the recipes repository [`proxmotion-recipes`](https://github.com/proxmotion-devs/proxmotion-recipes) with

- identity, category, localized description, maintainers, homepage,
- `requires`: platform, OS families and distributions, `min_versions` / `max_versions` per distribution,
- `resources` (minimum memory, disk, cores), `network_models`, `install_modes` (`order`, `post`),
- `billing` and `license`,
- typed `inputs` and `outputs` (outputs can be `secret`),
- `firewall` ports,
- `lifecycle` (install / uninstall / upgrade scripts with timeouts, `upgrade.from` range),
- `actions` with their own inputs and outputs.

Scripts start with `set -euo pipefail`, are idempotent, use the `_lib/proxmotion.sh` helpers for inputs, status and outputs, and pass shellcheck. `php artisan apps:make <slug> --path=<sources>` creates a skeleton; `apps:pack --path=<sources> --out=<repo>` checks recipes against the JSON Schema and packs each into `<repo>/<slug>/<slug>.proxapp`, and `apps:validate --path=<repo>` checks the packages of a recipes repository, which holds nothing else.

**Versions are immutable.** Every version is stored and installations keep theirs; a changed bundled recipe needs a higher `version` (`apps:check-versions` enforces this in CI).

### 11.7 Recipe editor

([ADR 0018](../adr/0018-admin-recipe-editor.md)) Administrators can:

- create **custom apps** (created inactive), **copy** a bundled app, or **edit a bundled app in place** (versions numbered `<bundled>-local.N`; *Back to bundled version* undoes it; later bundled releases are stored without being published, and the editor offers to compare),
- edit a **draft** in five tabs — *Details*, *Requirements* (OS versions ticked from the panel's own templates, memory and disk in GB), *Customer form*, *Scripts & actions* (Monaco editor), *Try & history* — or as raw YAML,
- **try a draft** on a test server: a frozen copy (`<version>-trial.N`) is installed; trials are hidden from billing systems and webhooks,
- **publish**, **discard**, view a **diff** between versions,
- **export** a version as a zip, and **import** a zip as a new custom app or into a draft (read in memory with strict limits).

Every change is audited with a version diff. A custom recipe can never override a bundled recipe's slug.

**(planned)** Remote recipe catalogs with signing ([ADR 0017](../adr/0017-recipe-catalog-and-signing.md)).

---

## 12. Billing API v1

([ADR 0008](../adr/0008-billing-api-tokens-and-idempotency.md)) The full contract is in [`docs/api/openapi.yaml`](../api/openapi.yaml).

### 12.1 Authentication and isolation

- Base path `/api/v1`, `Authorization: Bearer <token>`.
- Tokens belong to a **billing system** and only see **its** servers; every other server is `404`. Several billing systems can share one panel.
- Tokens are **scoped**: `catalog:read`, `servers:read`, `servers:write`, `servers:secrets`, `apps:secrets`.
- Tokens are stored **hashed** (SHA-256 of a 48-character random secret, shown once), can have **IP/CIDR restrictions** and an **expiry**, and can be revoked.
- **Rate limits** per token, and per address for failed authentications.

### 12.2 Conventions

- Every write endpoint accepts an **`Idempotency-Key`** header; replaying the same key never creates a second server.
- Operations that change Proxmox answer **`202`** with the task. State conflicts and running tasks are **`409`**, unreachable Proxmox **`503`**, ineligible apps **`422`**.
- During customer maintenance the API refuses new customer actions, including console and backup download links, with **503**, `error: maintenance`, a customer notice and end time when set, and `Retry-After` in seconds. Reads, including password retrieval, server creation and termination, suspension and unsuspension, package changes, app entitlements and app cancellations remain available. Panel upgrades and restores using Laravel maintenance can return the same 503 on every endpoint with null details.
- Servers are found by UUID or by `external_id` (unique per billing system).
- v1 never gets breaking changes; additions only.

### 12.3 Endpoints

| Area | Endpoints |
|---|---|
| **Maintenance** | `GET /status` and `GET /servers/{id}` include `data.maintenance` with `active`, `message` and `until` (`servers:read`). Billing modules should display messages as plain text. |
| **Catalog** | `GET /packages`, `/locations`, `/os-templates` (`?package=` or `?server=` for the templates a package or server may use, ADR 0040), `GET /apps?os_template=&package=&server=&mode=` |
| **Servers** | `POST /servers`, `GET /servers?external_id=&external_client_id=&status=`, `GET /servers/{id}`, `DELETE /servers/{id}` |
| **Lifecycle** | `POST /servers/{id}/suspend`, `/unsuspend`, `/power`, `/reinstall`, `/package` |
| **Identity & network** | `POST /servers/{id}/hostname`, `/primary-address`, `/rdns` |
| **Secrets** | `POST` + `GET /servers/{id}/password`, `POST /servers/{id}/console` |
| **Apps** | `POST`/`GET /servers/{id}/apps`, `GET /servers/{id}/apps/{installation}`, `POST …/retry`, `POST …/cancel`, `DELETE …` (uninstall), `POST …/upgrade`, `POST …/actions/{key}`, `GET …/runs`, `GET …/runs/{run}`, `POST …/runs/{run}/cancel` |
| **Entitlements** | `POST`/`GET /servers/{id}/app-entitlements`, `DELETE /servers/{id}/app-entitlements/{app}` |
| **Tasks** | `GET /tasks/{id}` |
| **Backup transfers** | `GET`/`POST …/backups/{backup}/exports`, `POST …/backups/{backup}/download` ([ADR 0074](../adr/0074-customer-backups.md)) |
| **Snapshots** | `GET`/`POST /servers/{id}/snapshots`, `POST …/snapshots/{snapshot}/rollback`, `DELETE …/snapshots/{snapshot}` ([ADR 0051](../adr/0051-snapshots-and-backups.md)) |
| **Backups** | `GET`/`POST /servers/{id}/backups`, `POST …/backups/{backup}/restore`, `DELETE …/backups/{backup}` ([ADR 0051](../adr/0051-snapshots-and-backups.md) §4) |
| **Usage** | The current month's traffic and `suspension_cause` on every server ([ADR 0039](../adr/0039-usage-limits.md)); `GET /servers/{id}/usage?range=day\|week\|month\|year`: CPU, memory, network and disk averages and traffic per hour, day or month ([ADR 0050](../adr/0050-usage-history.md)) |

Tasks and audit log entries record the API token that started them.

---

## 13. Webhooks

([ADR 0013](../adr/0013-webhooks.md)) Configured per billing system under *Admin → Billing systems*.

**Events**

- Servers: `server.provisioned`, `server.suspended`, `server.unsuspended`, `server.reinstalled`, `server.terminated`, `server.failed`
- Tasks: `task.succeeded`, `task.failed`
- Apps: `app.installed`, `app.failed`, `app.uninstalled`, `app.uninstall_failed`, `app.upgraded`, `app.upgrade_failed`, `app.action_succeeded`, `app.action_failed`

Events are sent for operations started by administrators too.

**Delivery**

- Signed with `Proxmotion-Signature: t=<unix>,v1=<HMAC-SHA256 of "t.body">` and a per-endpoint secret (`whsec_…`, rotatable).
- Only `2xx` counts as delivered; **8 attempts over about 22 hours**.
- **At least once and unordered**: receivers drop repeats by event id.
- Payloads **never carry secrets** (no passwords, no app outputs).
- The admin page has a **delivery log**, a **test event** and **send again**; deliveries are pruned after 30 days.

---

## 14. Billing modules: WHMCS and WISECP

Both modules are thin clients of the API: business logic stays in the panel, and secrets (app outputs, console links) are fetched on demand and **never stored** in the billing database. Module logs mask tokens, passwords and app inputs/outputs.

### 14.1 WHMCS server module

[proxmotion-WHMCS](https://github.com/proxmotion-devs/proxmotion-WHMCS) repository (`modules/servers/proxmotion/`, [ADR 0056](../adr/0056-billing-module-repositories.md)) — for **WHMCS 8 and 9**, written in **PHP 7.2** syntax, no Composer dependencies. Setup and option names: the module's `README.md`.

- **Provisioning**: Create, Suspend, Unsuspend, Terminate, ChangePackage (with optional restart after upgrades), ChangePassword, TestConnection. The WHMCS password becomes the root password when it has 12+ characters; otherwise Proxmotion's is stored on the service.
- **Configurable options**: OS, location, extra IPs, extra RAM and other resources, **app** (`app` option plus `app_<key>` custom fields for inputs; the option can be generated from the panel's app list).
- **Client area**: power, console link, reinstall (optionally with an app), password reset, hostname, rDNS, **apps** (install with an input form, status and progress, cancel, retry, outputs and file downloads, uninstall, upgrade, actions, recent runs, *Buy* for paid apps).
- **Paid apps**: module setting *Paid app addons* maps WHMCS addons to apps; `hooks.php` grants on `AddonActivation` and revokes on `AddonCancelled` / `AddonTerminated`.
- **Admin**: services tab fields and custom buttons.
- **Traffic** ([ADR 0039](../adr/0039-usage-limits.md)): `UsageUpdate` writes each service's traffic of the month and its quota into WHMCS's usage statistics (`bwusage`, `bwlimit`) with the daily cron; the client area shows the traffic against the quota and why the panel suspended a server over its quota or a usage limit.
- **Usage history** ([ADR 0050](../adr/0050-usage-history.md)): the client area charts CPU, network and traffic over the last 24 hours, 7 days, 30 days or 12 months (SVG drawn by the module, values on hover).
- **Webhook receiver** (`webhook.php`): verifies signature and timestamp, drops repeats, sets a pending service *Active* on `server.provisioned`, keeps *Active* ⇄ *Suspended* in step, notifies administrators on terminations and failures. The signing secret goes into the WHMCS server's **Access Hash**.
- Writes carry an `Idempotency-Key` and are retried once after a lost connection.
- **Not done**: graphs (Phase 6). **Not run in a real WHMCS yet.**

### 14.2 WISECP server module

[proxmotion-WISECP](https://github.com/proxmotion-devs/proxmotion-WISECP) repository (`coremio/modules/Servers/Proxmotion/`) — for **WISECP 5, PHP 8.2** ([ADR 0014](../adr/0014-wisecp-module.md), [ADR 0056](../adr/0056-billing-module-repositories.md)). Setup: its [`README.md`](https://github.com/proxmotion-devs/proxmotion-WISECP/blob/main/README.md).

- **Server form**: panel address, API token (in the password field), webhook secret.
- **Product Module tab**: package, location, OS template, network model, restart after upgrades, resource values. Order answers set OS, location, hostname, SSH key, root password, app and app inputs; add-on values `extra_*` add resources and `paid_app` grants paid apps.
- **Functions**: create, suspend, unsuspend, cancel (terminate), upgrade, change password.
- **Client area tools**: power, root password reset, reinstall, VNC console, hostname, reverse DNS, and an added **Apps** tool (install, cancel, retry, outputs, uninstall, upgrade, actions, *Reinstall with an app*).
- **Traffic**: the service page's bandwidth gauge and resource row show the month's traffic against the quota ([ADR 0039](../adr/0039-usage-limits.md)).
- **Webhook receiver** through a public route of WISECP's API.
- Module listing, server form, Test Connection and the product Module tab were checked in a real WISECP 5 beta; everything else is **not run in a real WISECP yet**.

### 14.3 Later

Blesta, HostBill, Paymenter and FOSSBilling modules **(planned, Phase 9)**.

---

## 15. Migration: adopting VMs and drift reports

### 15.1 Adopting existing Proxmox VMs

*Servers → Adopt* lists VMs in the panel's resource pool that the panel does not manage. An administrator assigns a package, IP addresses (chosen from the free addresses of the pools; the first of each version is the primary one) and optionally the operating system (one of the OS templates; without one the panel still tells Windows from Linux by the VM's OS type), the current root password (stored encrypted, shown as *not checked*, [ADR 0088](../adr/0088-details-of-adopted-servers.md)) and a billing system and service id. Adoption **only records** the VM (`origin: adopted`): it does not reconfigure, restart or resize it.

### 15.2 Drift reports

([ADR 0005](../adr/0005-drift-reporting.md)) The panel database is the source of truth. After each sync the panel compares it with Proxmox and lists differences under *Admin → Drifts*: a VM deleted, resized, stopped (after a grace period set on *Panel settings*), moved, or an unknown VM in the pool. Administrators can **accept** the Proxmox state, **mark the server as error**, **apply the expected power state**, or **dismiss**. Drift is **never repaired automatically** and nothing is deleted. A drift closes by itself once fixed.

### 15.3 Virtualizor import

**(cancelled on 2026-12-24; adopt existing VMs instead, 15.1)** — was to import users, VPS, IPs and plans from the Virtualizor Admin API with a dry-run report and idempotent re-runs, plus a guide to switch WHMCS services to the Proxmotion module while keeping service ids. Imports never delete anything.

---

## 16. Security

The panel manages customer infrastructure and is internet-facing. Key properties:

- **Tenant isolation** through scoped tokens per billing system; public ids are UUIDs or the billing `external_id`. Every API endpoint has wrong-scope, wrong-token and other-billing-system tests.
- **Proxmox token secrets**, root passwords, app outputs, app logs and guest script output are **encrypted at rest** and never appear in API responses, page props or logs. Root passwords are shown once.
- **Console**: browsers never reach Proxmox; single-use tickets, signed single-use customer links (≤ 60 s).
- **Anti-spoofing** (`ipfilter`, `macfilter`) on every VPS, and **isolation**: servers of one pool cannot reach each other, and no server can open connections to the Proxmox nodes or other protected networks.
- **Strict input validation** for hostnames, rDNS names, SSH keys, cloud-init data and app inputs; nothing raw goes into Proxmox parameters or a shell.
- **Only reviewed scripts run in guests**: recipe scripts, default guest scripts, and audited overrides and custom scripts of OS templates. Never free-form commands.
- **Mandatory 2FA** for administrators; audit log for every sensitive action; extra confirmation for destructive operations.
- **No SSH to hypervisors**; least-privilege, pool-limited Proxmox tokens with an excess-privilege warning.
- Vulnerabilities are reported per [`SECURITY.md`](../../SECURITY.md), never in public issues.

---

## 17. Verification status

**1.1.0-rc.7 verification:** isolated PHP 8.5.14 kernel sandbox tests, mocked installer recovery, scoped module event/notice fixtures and authenticated Chrome update/energy verification passed. The real lab Cloudflare PTR write and native host kernel isolation upgrade are pending. See the [test backlog](../guides/test-backlog.md).

All features are covered by automated tests with faked HTTP (an in-memory Proxmox cluster with a fake guest agent, faked WHMCS and WISECP hosts). A real-Proxmox integration suite exists and runs against a test pool only. The authoritative checklist is in [AGENTS.md §10](../../AGENTS.md#not-yet-verified-against-real-systems) and the procedure in [Real Proxmox verification](../guides/real-proxmox-verification.md).

**Checked on a real Proxmox VE 9.2** (October 2026): connection, cluster sync, permission check for a pool-limited token, task tracking, provisioning on the test storage, suspend/unsuspend/terminate, adoption, power actions, console ticket, guest agent basics, reinstall, drift detection, resource changes, additional addresses, disk growth, primary address swap, hostname change (Debian 13 test template).

**Checked on a real Proxmox VE 9.3.1** (December 2026, a standalone node, LVM-thin, by hand from the admin panel): a Windows 10 server with Cloudbase-Init (create, reinstall, power actions, password reset, hostname change, address edit, firewall policy and isolation, snapshots, a backup and its restore, the SQL Server Express app installed, its action run and uninstalled, the noVNC console through the console proxy) and a Debian 13 server (create, password reset, hostname change, snapshot rollback, a backup and its restore, the Docker app installed). Two problems found there are fixed in 0.1.6: a guest agent command with characters other than ASCII left the agent unable to answer until the guest restarted, and an open console held up power actions.

**Checked on a two-node Proxmox VE 9.3.1 cluster** (7–8 December 2026, LVM-thin, ZFS, directory and NFS storages, by hand from the admin panel): moves within the cluster and to another standalone node, template copies, servers managed by Proxmox HA (power actions, suspension, termination), drift of a VM migrated by hand, snapshots, backups (manual, scheduled with retention, cancelled while running, restored while running or stopped), the console closed when its server is suspended, traffic counters after restarts and live migrations, the bundled Linux apps on Debian 13 (WordPress, OpenVPN and WireGuard with real clients, Portainer, Coolify, LAMP, LEMP, Node.js, HestiaCP, Pterodactyl), rDNS through PowerDNS, webhooks to a real receiver (signatures, retries, a slow receiver), email over SMTP with retries, and the native installer on a Debian 13 VM. Problems found there are fixed in 0.1.7: power actions of HA-managed VMs reported too early, *Apply again* did not restore cloud-init's own address, *Rebuild from scratch* of a moved server deleted its VM before a clone Proxmox refuses, and one form of curl's connect timeout was not retried.

**Checked again on 9 December 2026** (same cluster): isolation between servers of a pool and from the Proxmox nodes, anti-spoofing (ARP, router advertisements, DHCP offers, foreign source addresses and MACs dropped), linked clones on LVM-thin and ZFS (also of a Windows 10 template), snapshots on ZFS and on qcow2 directory disks, CPU, disk bandwidth and IOPS limits under load, `disk.ps1` and shutdowns right after a start on Windows 10, two servers created at once with one worker, generated hostnames, an app upgrade with its `upgrade.sh`, the native installer upgrading 0.1.6 to 0.1.7, and all migrations on MySQL 8.4 and MariaDB 10.11 (also with existing data). A TLS proxy in front of the local stack carried the pages, Reverb and the console WebSocket. One problem was found and fixed: a full clone onto a directory storage stayed a raw file, on which Proxmox takes no snapshots; such clones are now qcow2.

Later the same day: the server firewall under a *drop* policy (NDP, ping6, rules with IPv6 sources, ports of an installed app, 50 rules), anti-spoofing also with Proxmox's nftables firewall and for DHCPv6, `firewall=1` set again on a running VM, CPU weights (`cpuunits`), bandwidth and IOPS limits and port speed changed on running servers, snapshots growing their disk and rolled back, a backup on NFS restored after a reinstall, linked clones of qcow2 templates, an address of a second pool, guest script drafts with traces and overrides (also of the password reset), cancelled custom scripts, a Windows 10 app that restarts Windows and a cancelled Windows action, the disk space card on Windows, delayed runs on the database queue, a 5 MB app log, and that snippets cannot be uploaded through the API. Problems found and fixed: under the nftables firewall a server could not use the IPv6 link-local address of its MAC (now in its anti-spoofing IP set); a template disk larger than ordered was reported as drift; a backup could not be restored after a reinstall (Proxmox 9 asks for `allow-identity-mismatch`); a cancelled Windows script left the processes it had started running; Cloudbase-Init's restart was not recognised (it restarts through WMI); disks could not grow while snapshots existed, also where that works. The test token of these runs was root-equivalent, so they say nothing about a pool-limited token.

**Checked again that evening** (same cluster, 9 December 2026): every server operation with a pool-limited token (create, power, reinstall, resources, firewall, snapshots, backups and restores, a move within the cluster, termination, an unprivileged container), which found that the permission check must also ask for `Pool.Audit` on the pool; a move past its time limit (the migration now stopped by the panel); LXC containers (create, reboot, reinstall, console, archive states; created with `nesting=1` now); the native installer relaying the console and with `skip-name-resolve`; generated hostnames with their PTR through PowerDNS; Debian 12 templates made with `prepare-images.sh` and the API, with WireGuard, Docker and OpenVPN on them (OpenVPN fixed in 1.3.2 of `proxmotion-recipes`); upgrades of Docker and OpenVPN from 1.2.1; IIS and Chocolatey on Windows 10 (Chocolatey fixed in 1.0.1), cancelling during an MSI install and during a restart; live figures and `rrddata`; memory figures without the balloon device; Ubuntu 24.04 templates with WireGuard, OpenVPN and Docker, and AlmaLinux 9 templates with SELinux enforcing and aaPanel, which found that the runner of app scripts must leave the daemons an installer starts running (`KillMode=process` now) and that templates need the `x86-64-v2-AES` CPU type (set by `build-templates.sh` now).

**Checked on 10 December 2026** (same cluster, a clean start: every VM and template removed, templates rebuilt from cloud images): Debian 12 and 13, Ubuntu 22.04 and 24.04, AlmaLinux 9 and Rocky Linux 9 templates (cloud-init waited for, every check from inside passed); on them WireGuard, OpenVPN, Docker, WordPress, Node.js with PM2, Portainer, LAMP, Coolify, Pterodactyl, aaPanel, HestiaCP, CyberPanel, cPanel and Plesk; on AlmaLinux 9 the XFS root grown, an address kept across a restart, SSH keys under SELinux, hostname changes (a fix for RHEL's hosts lines and for names installers add to the localhost line), a 5 MB script log; storage health with a pool-limited token; the native installer upgraded from the published 0.1.7 to 0.1.8-rc.1.

Later on 10 December 2026: backups to a Proxmox Backup Server (take, restore, delete); a routed `/32` address inside a Debian 13 guest (only the guest side); a FreeBSD 14.4 template from the official cloud image (create, checks from inside, hostname, additional address, disk growth, password, SSH keys); a Windows Server 2022 template (create, disk growth, password reset, hostname change with a restart). Problems found and fixed: FreeBSD's guest agent stopped on writes longer than its terminal buffer (the panel now writes to FreeBSD in 1 KiB pieces), and the guest agent created the panel's guest scripts world-writable on Linux and FreeBSD, so a local user could have had them run as root (scripts are now staged in a private directory and installed with 0700, and the Windows folder is limited to SYSTEM and Administrators).

In the evening of 10 December 2026: a linked clone of the Windows Server 2022 template (with its EFI disk), FreeBSD 15.1 (also stopping a hanging script), cloud-init waited for on AlmaLinux 8, hostname changes and disk growth on openSUSE Leap 16 and Arch Linux, and the log of a 27-minute cPanel install copied while it ran. Fixed: checks from inside a Windows server right after its setup now get 180 seconds, and the hostname check also works without a `hostname` command (Arch).

Later the same night: additional and primary addresses through `netplan apply` (Ubuntu 24.04) and NetworkManager reapplies (AlmaLinux 9), SSH keys with mawk and a symlinked `authorized_keys`, an app ordered while apt was locked, a WireGuard client after an upgrade, CyberPanel on AlmaLinux 8, aaPanel on Debian 12, a Pterodactyl Wings node, an LVM root (Rocky Linux 9), and Ubuntu, AlmaLinux and Alpine containers with spoofing from a container dropped. Fixed: the network services dropped additional addresses when they set the interface up again, and a new server on an LVM root kept the template's root size.

On 11 December: the console through a TLS proxy to Proxmox, additional addresses with ifupdown (Debian 12, fixed: `ifup` dropped them), an OpenVPN client after an upgrade, a cancelled installer ending the daemon it started, a hanging Windows script stopped with its child processes, a cancelled Windows app leaving no scheduled task, a long Windows app log with UTF-8 text, a long job never handed to a second worker, a Windows server named from its address with a password Cloudbase-Init cannot take, IIS with ASP.NET Core and SQL Server Express on Windows Server 2022, a native install of 0.1.8-rc.4 with the database grants checked, a routed `/32` primary replaced, and a snapshot rollback after the panel had changed the server.

Later on 11 December: Windows Server 2022 folders a local user had taken over or replaced with a junction (fixed: the panel now makes SYSTEM their owner and drops other entries, and never writes through a link), snapshots and a backup with restore of a Windows server with a pool-limited token (which found that the permission check must also ask for `Datastore.Audit` on `/storage`), the checks from inside with a token holding only `VM.Audit` and `VM.GuestAgent.Audit`, cancelled Windows scripts hanging in `slmgr`, and Ubuntu 26.04 templates with Pterodactyl and HestiaCP (HestiaCP on 26.04 needs a CPU with AVX2, so `build-templates.sh` takes `CPU=x86-64-v3` on request). The plan for the next round and a readiness estimate are in [Remaining verification](../guides/remaining-verification.md).

In the evening of 11 December (0.1.8-rc.7): console links kept out of nginx's access log with `no-store` answers, the native upgrade closing the panel during its database dump (and reopening it after a failed dump, an administrator's own maintenance mode kept), operations started on one server at the same moment (one ran, the others were refused), a failed automatic suspension leaving the server active without a cause, a second move refused while one ran, a running backup cancelled, and a template copy past its deadline (fixed: a stopped clone left its VM locked, so the clone is now left to end before the VM is deleted) and a backup cancelled just as vzdump ended (fixed: its archive stayed on the storage and is now deleted).

On 13 December (0.1.8): moving a running Debian 13 server's disks between LVM-thin and ZFS (live, about 61 s each, old volumes deleted), its cloud-init drive included (instance ID, SSH host keys and hostname unchanged after a restart; the old copy the VM still held deleted by a restart through the panel), *Add to pool* for a VM outside the resource pool, and the physical disk of a server's storage on its page (with a token holding every privilege on `/`).

On 16 December (1.0.2): a three-node Proxmox VE 9.3.1 cluster with Ceph RBD, HA and ZFS replication next to a standalone node. Checked there: placement and moves on Ceph, moves between the cluster and the standalone node both ways (fixed: the cluster's root CA is accepted as the incoming fingerprint), a node failing under HA, Ceph and storage health, the dashboard's figures (fixed: guest traffic rates), reboots of guests that ignore them (fixed: stopped and started), disk moves with a pool-limited token (fixed: old copies deleted through the VM), syncs of several clusters, VMID reuse after termination and across moves, idempotent API writes, the console's keyboard layouts and the Harbor theme. Also fixed: a write pveproxy could not forward in time is treated as possibly received, a server on a node that is down is no longer shown stopped, and a container no longer inherits the firewall file a VM moved away left under its VMID.

On 16 December (1.0.3): a scale test on the same lab ordered up to 161 small servers through the billing API, 30 to 60 at once, and terminated them all. No VMID or address was given twice, Proxmox and the panel agreed on every server, and nothing was left behind. Fixed: clones failing on Proxmox's storage lock (at most three clones per storage now, and the stage runs again), a volume left by such a failed clone named with how to delete it, and a VM deletion failing while an RBD pool was listed sent again.

The [1.0.3 verification reconciliation](../guides/test-backlog.md#103-reconciliation)
counts 42 verified of 172 unique checks (24.4%) with the billing modules and their
dependent checks outside the scope. The scale run completed S1. On 18 December (1.0.4-beta.4, PVE 9.3.1),
the maintainer accepted the 15 h 15 min S2 scheduler run with 100 scale servers and zero failures.
S4 passed in the development stack with 108 active servers, a warm dashboard answering in 0.9–1.3 s
and 150 task rows. Docker Desktop bind-mount OPcache revalidation adds idle-request latency.
See [backlog §17](../guides/test-backlog.md#17-scale-and-long-runs) for the scope.

On 22 December (1.0.8-beta.4, PVE 9.3.1): servers with two network cards on different VLANs (Debian 13 and
FreeBSD 14.4, cards added and removed while running), guests kept off other VLANs on VLAN-aware and
traditional bridges, and backups replaced, downloaded, copied to OpenSSH and MinIO and restored with
`qmrestore` (fixed: copies to S3 never connected, and FreeBSD servers lost their guest agent). See
[backlog §20.2d and 20.2e](../guides/test-backlog.md#202e-customer-backups-108-beta4-adr-0074).

Later on 22 December (1.0.8-beta.5 candidate, PVE 9.3.1): panel backups, test restores, upgrades,
rollbacks and restores on native Debian 13 and Ubuntu 24.04 systems (in containers) and with Docker
Compose, also killed half way; unsigned and changed releases refused; each service stopped in turn
against *System health* and *Errors*; roles, resource scopes and the activity log; customer maintenance;
a pool-only token with a Proxmox Backup Server storage; bulk creation and termination; a server with
an EFI disk and TPM state on Ceph, LVM-thin and plain LVM. Fixed: backups of panels with servers could
not be restored, one cause raised several errors, a full backup storage was reported as *job errors*
and a disk move of a running server with a TPM stopped half way. See
[backlog §20.2a to 20.2g](../guides/test-backlog.md#202b-panel-backups-updates-and-recovery-107-and-108-adr-00680070-0072).

On 23 December (1.0.8-beta.6 candidate, Docker Compose on Docker Desktop and on a Docker Engine of its
own): upgrades with the button on *Updates*, one killed half way and repeated; a rollback refused
before anything changed; panel backups by email, one restored from its attachment, with a mail server
stopped and an archive over the limit; known vulnerabilities from OSV on *Updates*, in the bell and by
email. Fixed: every real check of the components failed. See
[backlog §20.2b and 20.2h](../guides/test-backlog.md#202h-component-vulnerabilities-108-beta6-adr-0079).

Later that day (1.0.8-beta.7 candidate, development Compose stack): the panel limited to one address,
also behind a proxy with forged headers; the mail server, S3 and SFTP targets set up in the browser,
with an encrypted panel backup copied to both; every admin route and API endpoint called without a
session, a permission, a CSRF token, a token or a scope; an administrator limited to one cluster on
every admin page. Fixed: a refused page listed alerts of the other clusters to that administrator. See
[backlog §20.2i](../guides/test-backlog.md#202i-panel-access-and-settings-out-of-env-108-adr-0080-0081).

In the night of 23 December (1.0.8-beta.7, PVE 9.3.1, a three-node cluster with Ceph and a standalone
node): moves to another location with lost answers, a taken target VMID and a new MAC address; growth of
a Ceph disk with a snapshot; backups on NFS restored on another node; HestiaCP, Pterodactyl, Plesk,
Docker, WireGuard, WordPress and Node.js on Debian 12 and 13 and Ubuntu 26.04, with Wings nodes; the
search and the usage history with 110 servers; upgrades from 1.0.7 and beta.6 on native and Compose
installs, killed half way, with a restart of the host, and rolled back; the console of a native install
through a TLS proxy. Fixed: a server stayed off when the panel refused a copy after the shutdown (#449),
repairs of the usage history were skipped (#450), and native hosts got the root-owned host agent
without asking for it (#452). The backlog counts 192 of 232 checks as verified.

On 24 December (1.0.9-beta.1 candidate, PVE 9.3.1): the lower port speed over the traffic quota with real
traffic, on two network cards, through a restart, a reinstall, a rollback, a restore and a live move, for
an adopted VM with a limit of its own, and after a failed change; IPv6 on a server without IPv4 and on
three Linux distributions with two cards; a detached node disk. Of three daily scheduled backups, two of them on
sped-up days, the third deleted the oldest once both slots were full. See
[backlog §20.2o](../guides/test-backlog.md#202o-lower-speed-over-the-traffic-quota-adr-0087).

Later that day (1.0.9-beta.2 candidate, PVE 9.3.1): the open Windows checks on Windows Server 2022, among them
additional addresses, two network cards and app logs (fixed: see the release notes); a node taken out of a
cluster of its own with a server left on it; and a VM made outside the panel adopted with a chosen address,
system and password, compared from inside, reset to its package and terminated, then the same with a Windows Server 2022 VM with IPv4 and IPv6 on two cards.
208 of 232 checks are verified. See
[backlog §20.2p](../guides/test-backlog.md#202p-server-administration-adr-00880092).

Later still (1.0.9-beta.5 candidate, PVE 9.3.1, a three-node cluster): servers moved, shut down and started
together, a node emptied with a pause, disks moved to Ceph with a cancel and a retry; an address taken over from
inside a server; an outage reported, reminded of and ended by email and webhook; advisories of the running
services. Fixed: a server without an address offered none seen inside, a shut-down server was reported at once,
and the images held an nginx out of support. On 28 December a node that had been switched off for good was removed with
its server, and a dead API host no longer slowed every request. The same day a storage with eleven servers was emptied
from the node's page, and 1.0.8 was upgraded to 1.0.9, rolled back and upgraded again on Debian 13. See
[backlog §20.2q](../guides/test-backlog.md#202q-many-servers-capacity-and-notifications-adr-00930097).

On 28 December (1.1.0-beta.1 candidate, PVE 9.3.1): what a node runs and how it was started, compared with the node's
own commands on two nodes. For 1.1.0-beta.2 the
pending updates and repositories of the same nodes were read and matched a simulated upgrade on each.
For 1.1.0-beta.3 a planned maintenance moved two running servers to the other node and checked the node before it took
servers again. For 1.1.0-beta.4 a virtual NVMe disk was added to a node, removed and added again. See
[backlog §20.2r](../guides/test-backlog.md#202r-infrastructure-and-storage-adr-00980101).
For 1.1.0-beta.5 the commands of *How to add a pool* created a directory, a volume group and a thin pool on a virtual
disk, see [backlog §20.2s](../guides/test-backlog.md#202s-storage-pools-adr-0102).

On 29 December (1.1.0-rc.1, PVE 9.3.1) one server went through snapshots, a backup, disk moves between LVM-thin, ZFS and
Ceph and live moves between two nodes. Upgrades from 1.0.8, 1.0.9 and a beta, cut off half way and rolled back, ran on
disposable installs. See [the release notes](../releases/1.1.0-rc.2.md).

On 30 December (1.1.0-rc.3, PVE 9.3.1) servers and backups on a real QNAP NAS, over NFS and through a Proxmox Backup
Server, also while the NAS was gone, and the upgrade button on a native Debian 13 install, also with the power cut during the
upgrade. See [the release notes](../releases/1.1.0-rc.4.md).

For [1.1.0-rc.5](../releases/1.1.0-rc.5.md), Chrome loaded a panel module behind nginx on Debian 13
and Docker Compose. On Compose a Vue module built with Vite read data through the frame.

Open scenarios include routed guest IPv6, provider-side routed IPv4, native Let's
Encrypt, certbot inside bundled apps, and published Docker images.
The [handoff](../guides/agent-handoff.md#2-next-in-order) tracks the remaining evacuation cases. E1, E2, E4, E5 and E6 passed on the PVE 9.3.1 lab.
On 18 December (1.0.4-beta.4, Proxmox VE 9.3.1), two successive guests used the same VMID on a standalone node. The new server showed no history until its first sample, then only its own measurements. On a FreeBSD 14.4 guest, the panel read the root volume through the guest agent and recovered all 12 missed measurements from a documented API outage without changing traffic totals. The 29-day outage and the queue limit were tested with simulated data. See the [beta.4 release notes](../releases/1.0.4-beta.4.md).

On 17 and 18 December (1.0.4-beta.1 to beta.3) a three-node cluster with Ceph RBD and a standalone node, driven through a pool-limited token, brought the backlog to 115 verified and 34 partly verified of 172 checks; the [backlog](../guides/test-backlog.md) records each run under `lab-17`.

---

## 18. Operations: commands, scheduler, settings, deployment

### 18.1 Artisan commands

| Command | Purpose |
|---|---|
| `php artisan infra:sync` | Sync clusters (scheduled every 5 minutes) |
| `php artisan apps:poll` | Follow running app installs, uninstalls, upgrades and actions; copy logs (every minute) |
| *Apps → Install package* | Install an app from its `.proxapp` package (`proxmotion-recipes/packages`); an update shows its changes first (ADR 0042) |
| `php artisan apps:validate --path=<repo>` | Validate the `<slug>/<slug>.proxapp` packages of a recipes repository |
| `php artisan apps:check-versions --base-path=<repo> --path=<repo>` | Require a higher version for changed packages (CI of `proxmotion-recipes`) |
| `php artisan apps:pack --path=<sources> --out=<repo>` | Validate recipe sources and pack them into a recipes repository (ADR 0042) |
| `php artisan apps:make <slug>` | Create a format 2 recipe skeleton |
| `php artisan extensions:check <directory>` | Check a panel extension while writing it, optionally with one reading of a device (ADR 0109) |
| `php artisan extensions:pack <directory> --key=<file> --out=<directory>` | Sign an extension and pack it as `.proxext` (ADR 0109 §7) |
| `php artisan servers:stats` | Send live figures of the servers whose page is open (every 10 seconds; only with `BROADCAST_CONNECTION=reverb`) |
| `php artisan servers:advance-operations` | Start the next servers of operations on many servers (every 10 seconds) |
| `php artisan capacity:record` | Today's capacity figures for the forecast (every 6 hours) |
| `php artisan advisories:check` | Security advisories and support periods of the host software (every 15 minutes when enabled) |
| `php artisan notifications:remind` | Remind of lasting troubles nobody took care of (every 10 minutes) |
| `php artisan reverb:start` | WebSocket server for live figures |

The **scheduler** and a **queue worker** must run; `composer dev` starts both locally.

### 18.2 Settings

**Panel settings** (*Admin → Panel settings*, [ADR 0038](../adr/0038-panel-settings.md)) take effect at once, also for queue workers, and changes are written to the audit log. Until the page is saved, each value comes from its `.env` variable, which is then only a default:

| Setting | `.env` default | Meaning |
|---|---|---|
| Allow moves to other clusters and locations | `PROXMOTION_CROSS_CLUSTER_MOVES` | Through Proxmox's experimental remote migration (default off) |
| Time limit / bandwidth limit of a move | `PROXMOTION_MOVE_DEADLINE_MINUTES`, `PROXMOTION_MOVE_BWLIMIT_KIB` | How long a move may take (default 720 minutes) and its bandwidth limit in KiB/s (empty: Proxmox's own) |
| Lowest VMID of new servers | `PROXMOTION_MIN_VMID` | 0: Proxmox's next free ID |
| Time limit of a creation or reinstall | `PROXMOTION_PROVISIONING_DEADLINE_MINUTES` | Default 120 minutes |
| DNS name checked from inside | `PROXMOTION_VERIFY_DNS_NAME` | Default `example.com`; empty: no DNS check |
| Protected networks | `PROXMOTION_PROTECTED_NETWORKS` | Networks servers of every location cannot reach |
| Report stopped servers after | `PROXMOTION_DRIFT_STOPPED_GRACE_MINUTES` | How long a VM may be unexpectedly stopped before it is reported as drift (default 60) |
| Console session limits | `CONSOLE_MAX_MINUTES`, `CONSOLE_IDLE_MINUTES` | Default 60 and 15 minutes |
| [Panel backups by email](../guides/panel-backups.md#31-email-copies) | `PROXMOTION_BACKUP_EMAIL`, `PROXMOTION_BACKUP_EMAIL_MAX_MB` | One optional recipient for verified encrypted manual and scheduled panel backups. Above 15 MiB by default, send one notice without an attachment. *Panel backups* shows delivery results and lets managers resend. |
| Session lifetime | `SESSION_LIFETIME` | Minutes without activity until an administrator has to sign in again (default 120) |
| Signed catalog of extensions | `PROXMOTION_EXTENSION_CATALOG` | On: downloaded from GitHub once a day; nothing about the panel is sent |
| Daily update check, internet time and its sources | `PROXMOTION_UPDATE_CHECKS`, `PROXMOTION_INTERNET_TIME`, `PROXMOTION_TIME_SOURCES` | What the panel asks on the internet by itself (all on by default) |
| Documentation address | `PROXMOTION_DOCS_URL` | Base URL of the published guides; *Help* links to them when set |
| Generated root passwords | `PROXMOTION_PASSWORD_LENGTH`, `PROXMOTION_PASSWORD_CHARACTERS`, `PROXMOTION_PASSWORD_PREFIX`, `PROXMOTION_PASSWORD_SUFFIX` | Format of the root passwords the panel makes up for new servers, reinstalls and resets: a random part of 20 mixed characters by default, with an optional prefix and suffix; at least three kinds of characters, as Windows requires |

**Connections** ([ADR 0081](../adr/0081-connections-and-settings-out-of-env.md)): Owners set up the mail server (*Notifications*) and the S3 and SFTP targets of the panel's own backups, and the account for copies in Google Drive ([ADR 0083](../adr/0083-google-drive.md)) (*Backups*) after confirming their password. Each page has a test. Passwords and keys are stored encrypted, never shown again, and never sent to a changed server or account. Until one is saved, its `.env` variables count.

**Webhook for notifications** ([ADR 0096](../adr/0096-notification-centre.md)): a third channel next to Telegram and Discord, one signed HTTPS address set up by Owners.

**Telegram and Discord** ([ADR 0082](../adr/0082-telegram-and-discord.md), [guide](../guides/chat-notifications.md)): Owners connect one Telegram chat and one Discord channel under *Panel settings → Notifications*. Each gets the events chosen for it in its own language, and optionally the activity log, collected once a minute. A test message shows the answer of the service.

**Only in `.env`** (they protect the panel or depend on the installation):

| Variable | Meaning |
|---|---|
| `PROXMOTION_REQUIRE_ADMIN_2FA` | Enforce TOTP for administrators (unset: `true` unless `APP_ENV=local`; turn off for local development only) |
| `CONSOLE_PROXY_SECRET`, `CONSOLE_WEBSOCKET_URL` | Shared secret and public address of the console proxy |
| `BROADCAST_CONNECTION`, `REVERB_*`, `REVERB_PUBLIC_*` | `reverb` and its settings push live server figures (`REVERB_PUBLIC_*`: where browsers reach it, sent with each page, ADR 0054); `log` makes the server page poll instead |

See `panel/.env.example` for the rest (keys, database, Redis, …).

### 18.3 Deployment

**Host software** (1.0.9, [ADR 0095](../adr/0095-host-software-advisories.md)). *Updates* also shows the versions of PHP, the database, Redis, nginx, Node.js, the operating system and Proxmox VE the panel can read, with published advisories and the end of their support. It scans nothing and updates nothing on the host.

**Known vulnerabilities** (1.0.8-beta.6, [ADR 0079](../adr/0079-component-vulnerabilities.md)).
Administrators with `updates.manage` can check production PHP and console proxy
packages on **Updates** and review the newest offered fix on their channel.
**Review upgrade** selects the target for the usual checks and signed native
upgrade or host instructions. A daily check sends package names, ecosystems
and versions to OSV. Turn it off under **Panel settings → Monitoring**.
The bell flags critical and high findings. Subscribe under **Settings →
Notifications** for one email per vulnerability. A failed check keeps the last
complete result for that version. Repeated failures appear in the error center.

- **Docker Compose for production** (`deploy/docker/production/`, ADR 0054): images on GHCR for the panel (roles web, worker, scheduler, reverb, migrate, install), nginx and the console proxy, with MariaDB and Redis; `docker compose run --rm migrate install` once, then `up -d`; upgrades by a new `PROXMOTION_VERSION`, `pull` and `up -d`. TLS ends at a proxy in front (`TRUSTED_PROXIES`). Guide: `docs/guides/docker-install.md`. Run on Docker Desktop with locally built images only.
- **Docker Compose for development** (`deploy/docker/compose.yml`): the source mounted into php-fpm, nginx, a queue worker, scheduler, Reverb, Vite, MariaDB, Redis, with every port published on 127.0.0.1 only. Not yet run end to end.
- **Local development**: SQLite works out of the box (WAL mode and immediate transactions so web, worker and scheduler can write at once). See the [README](../../README.md#development).
- **`proxmotion:install` / `proxmotion:upgrade`** (ADR 0052), shared by every install path. Install checks PHP, its extensions, the database and Redis, writes a missing application key, migrates, creates the first administrator (password asked for, or generated and shown once) and caches the configuration in production. Upgrade runs the new migrations in maintenance mode, which stays on when a migration fails, then tells queue workers and Reverb to restart before the panel opens again. Run against MariaDB 11.8 and Redis in the Docker images (ADR 0054), not yet on MySQL or a native install.
- **Branding** (ADR 0053): name, colour, logos, favicon and support contacts on *Panel settings → Branding*, shown in the panel, on the sign-in pages, on the customer console and in mail. Without it the panel is called `APP_NAME` and looks like Proxmotion.
- **Native installer** (`deploy/installer/install.sh`, ADR 0055): Debian 12/13 and Ubuntu 22.04/24.04 with nginx, PHP 8.4, MariaDB, Redis and Node.js 22; optional Let's Encrypt; releases under `/opt/proxmotion/releases` with a `current` link; running it again upgrades (maintenance mode, migrations, restarts). Guide: `docs/guides/native-install.md`. Run in containers only.

---

## 19. Roadmap

| Phase | Scope | State |
|---|---|---|
| 0 | Skeleton: auth, 2FA, i18n, CI, tooling | Done |
| 1 | Infrastructure management | Done |
| 2 | Provisioning engine, placement, adoption | Done |
| 3 | Server operations, console, reinstall, rDNS, drift | Done |
| 4 | Billing API, WHMCS and WISECP modules, webhooks | Done |
| 5 | App Marketplace: install, order-time apps, paid apps, uninstall/upgrade/actions, logs, editor, trials, import/export, 16 recipes | Mostly done; catalogs and signing (ADR 0017) open |
| 6 | Usage and quotas: traffic collection, graphs, throttle/suspend, `UsageUpdate` | Resource changes, guest scripts, primary address and hostname changes done early; traffic collection, quotas and usage limits with suspend/stop, WHMCS `UsageUpdate` and traffic in the billing modules done (ADR 0039); usage history with graphs in the admin panel, the API and the WHMCS client area done (ADR 0050); a lower speed over the quota instead of a suspension done (ADR 0087) |
| 7 | Snapshots and backups, Proxmox Backup Server | Snapshots, manual backups and restore, schedules and retention done (ADR 0051, phases 1–3); Proxmox Backup Server checked on 10 December 2026 |
| 8 | Virtualizor import, native installer, production images, branding | Install and upgrade commands (ADR 0052), branding (ADR 0053), production images (ADR 0054) and the native installer (ADR 0055) done; the Virtualizor import cancelled |
| 9 | LXC, ISO mount, rescue mode, customer firewall, moving servers (pulled forward, see 9.4), reseller system, more billing modules | Planned |

---

## 20. Further reading

- [AGENTS.md](../../AGENTS.md) — architecture, rules and the detailed roadmap
- [Architecture Decision Records](../adr/) — the reasoning behind each feature
- [OpenAPI reference](../api/openapi.yaml)
- Guides: [Compatibility](../guides/compatibility.md) · [OS templates](../guides/os-templates.md) · [ISO templates](../guides/iso-templates.md) · [Windows templates](../guides/windows-templates.md) · [Real Proxmox verification](../guides/real-proxmox-verification.md)
- [WHMCS module README](https://github.com/proxmotion-devs/proxmotion-WHMCS/blob/main/modules/servers/proxmotion/README.md) · [WISECP module README](https://github.com/proxmotion-devs/proxmotion-WISECP/blob/main/README.md)
- [CONTRIBUTING.md](../../CONTRIBUTING.md) · [SECURITY.md](../../SECURITY.md)

### Panel system health

The staff-only **System health** page requires `system_health.view` and unrestricted resource scope. It reports database sizing, cache and queue connectivity, worker and scheduler heartbeats, runtime requirements and disk usage, with dated observations and fix hints. It also compares the server's clock with internet time ([ADR 0077](../adr/0077-internet-time-and-time-zone.md)): the panel corrects its own time by the difference, so graphs, expiry times and two-factor codes stay right on a host with a wrong clock, and shows every date in the time zone of *Panel settings → General* (Europe/Istanbul by default). It refreshes every 30 seconds. Configuration checks do not establish host service readiness; the host agent of ADR 0072 is not installed by this feature. PHP cannot inspect proxy settings in a separate process environment. What needs attention comes first, then what could not be observed, what works and what is switched off. Each check shows more figures (answer times, jobs waiting, planned and running, which jobs failed and when, the largest tables, PHP's limits) and since when it fails or when its last problem ended, linked to the error.

### Error center (1.0.8)

*Admin → Errors* ([ADR 0073](../adr/0073-error-center.md)) shows every failure the panel notices in one place, down to the smallest: failed tasks and scripts, checks from inside a server, app installs, cluster syncs, template copies, webhooks, reverse DNS, mail, queue jobs and scheduled commands, web requests, errors in an administrator's browser, panel backups, installs and upgrades, stopped host services and missing required settings.

- **Explained**: each error has a stable code, what it means, the affected record and the steps to fix it, in English and Turkish. An unreachable gateway names the bridge and VLAN tag of its IP pool.
- **Counted once**: repeats raise a counter and keep a few samples; a state that lasts (an unreachable cluster) counts once until it recovers, and recovery is shown by itself.
- **Past problems**: what is over leaves the list and is kept at the bottom of the page, loaded further while scrolling, with when it ended, how long it lasted, the earlier times it was there, and how that is known: the same operation succeeded or a check passed (*Solved*), nothing confirmed it but it did not come back for 36 hours (*Not seen again*), or its record is gone (*Closed*).
- **Check now** looks at once whether a failed health check, a Redis or database outage, a check from inside a server or a cluster sync still fails; every open error says what closes it.
- **Resolved for me** hides an error for that administrator until it happens again. Resolving and reopening are in the activity log.
- **Who sees what**: `errors.view` and `errors.resolve`, plus the permission for the affected record and the administrator's resource scope. Errors of the panel itself need unrestricted scope.
- **Private**: request bodies, headers, passwords, tokens, app inputs and outputs are never recorded; messages are cleaned before they are stored.
- **Bell and mail**: unresolved errors show in the bell; serious ones no other notification reports are mailed (*An error was recorded*).
- **Reference numbers** on the panel's error page (500) can be searched on the Errors page.
- Samples are kept 30 days and errors 90 days since they were last seen (*Panel settings → General*). While the database is down, errors wait in a bounded file and are recorded afterwards.

Covered by automated tests; not yet checked against a real Proxmox, host agent or mail server.

### Network cards for additional VLANs (1.0.8)

Addresses on different bridge/VLAN pairs get separate network cards (at most four). net0 follows the primary network; card indices and MACs survive reinstall, rebuild, backup restore and snapshot rollback. Each card has its own anti-spoofing IP set and the package's port rate. The address editor and creation wizard offer pools across networks. Extra interfaces are configured by MAC through the guest agent without changing cloud-init identity. [IP pool guide](../guides/ip-pools.md), [ADR 0076](../adr/0076-network-cards-per-vlan.md). Automated fixtures cover the implementation; real multi-card hotplug and guest networking have not been verified.
