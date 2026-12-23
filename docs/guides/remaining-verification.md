# Remaining verification and production readiness (0.1.8-rc.7)

This is the plan for the next round of checks on real systems, written on 2026-12-11 before
the test Proxmox VE nodes are reinstalled (updated the same day for 0.1.8-rc.7), and an honest estimate of how ready the panel is
for production. The authoritative checklist stays in
[AGENTS.md §10](../../AGENTS.md#not-yet-verified-against-real-systems); the procedure for
preparing a node, a token and the panel is in [real-proxmox-verification.md](real-proxmox-verification.md); every open check with an ID, including those of 0.1.9-rc.2, is in [test-backlog.md](test-backlog.md).
Strike items through in AGENTS.md as they pass, as before.

**Contents**

1. [Readiness estimate](#1-readiness-estimate)
2. [What can go wrong in production today](#2-what-can-go-wrong-in-production-today)
3. [The next test lab](#3-the-next-test-lab)
4. [Remaining tests](#4-remaining-tests)
5. [Suggested order](#5-suggested-order)

## 1. Readiness estimate

The percentages are judgement, not measurement: how much of each area has run on real
systems, weighted by how often a provider depends on it. Everything is covered by automated
tests with faked Proxmox, WHMCS and WISECP; these numbers only count real runs.

| Area | Verified on real systems | Main gaps |
|---|---|---|
| Proxmox connection, sync, permissions (pool-limited token) | 95 % | — |
| Linux servers: create, reinstall, power, password, hostname, disk, addresses (IPv4) | 95 % | `pgrep` fallback without psmisc |
| Windows servers (Server 2022 counts for 2016–2025 and 10/11) | 85 % | SSH key login, `msiexec` children on cancel, cancel during a restart |
| FreeBSD servers | 80 % | ISO path |
| Networking: bridged and routed IPv4, firewall, isolation, anti-spoofing | 85 % | DHCP client under a *drop* policy, provider side of routed IPs |
| IPv6 (shared prefix) | 85 % | Windows, reachability from the internet; a routed /64 per server is not built |
| App Marketplace (Linux and Windows recipes) | 85 % | certbot in LAMP/LEMP/WordPress, WHMCS recipe, IPv6 through the VPN tunnels |
| Snapshots and backups (LVM-thin, ZFS, dir, NFS, PBS) | 85 % | Ceph RBD, plain LVM, PBS with a pool-limited token, very large servers |
| Moves (node, cluster, location) | 70 % | `remote_migrate` offline and on ZFS, unreachable target, a move to another location, three-node replication |
| Usage, traffic, limits, reports, live figures | 80 % | Scheduler cadence on a real install over days, `mem` without balloon on many guests |
| LXC pilot | 70 % | Opt-in pilot only |
| Native installer and upgrades | 70 % | Let's Encrypt, arm64, the new host upgrader (`proxmotion upgrade`, #87) on a real server |
| Docker production stack | 50 % | Images on GHCR are private; pull and upgrade between published versions |
| Billing API v1 (contract) | 70 % | Only through the admin panel's shared code and faked clients; no real billing system yet |
| WHMCS module | 0 % | Never run in a real WHMCS |
| WISECP module | 10 % | Server form and product tab only; deferred (WHMCS comes first) |
| Email, webhooks, rDNS (PowerDNS) | 80 % | A real mail provider |
| Scale and load | 10 % | At most about 25 servers at once so far |

**Overall:**

- **About 70 %** for the intended production use (customers ordering through WHMCS). The
  WHMCS module is the single largest gap: the system is sold through it, and it has never
  run in a real WHMCS.
- **About 85 %** for a controlled pilot run by administrators only: IPv4, Linux and Windows
  templates on LVM-thin/ZFS/NFS, servers created from the admin panel, no IPv6, cross-cluster
  moves left off.

0.1.8-rc.6 is a release candidate. It is not ready for production until the WHMCS module has
run end to end and the items in section 2 marked *blocker* are closed or consciously
accepted.

## 2. What can go wrong in production today

| # | Risk | Likely effect | Severity | Mitigation until verified |
|---|---|---|---|---|
| R1 | WHMCS module never ran in a real WHMCS (8.x or 9.x) | Orders not provisioned, wrong configurable option names, `ChangePackage` or suspensions from WHMCS's cron failing, the client area not rendering on the theme, passwords not stored on the service, webhooks not reaching `webhook.php` | **Blocker** | Run section 4.1 before taking orders |
| R2 | IPv6 tested on private (ULA) addresses only | Addresses, default route, PTR, firewall and VPN apps work on Linux and FreeBSD (V1, V3–V7, 2026-12-24); the provider's routing and Windows are untested | Check before selling | Try one server with the provider's IPv6 range first |
| R3 | Load beyond about 25 servers untested | `infra:sync`, `usage:collect` (every 5 min) and `servers:stats` (10 s) may overlap or lag with hundreds of servers; queue backlog during mass provisioning | High | Start with few servers, watch the queue and scheduler, run 4.10 |
| R4 | The host upgrader (`sudo proxmotion upgrade`, #87) is new | An upgrade could stop half-way and leave the panel in maintenance mode | High | Keep the database backup it takes; test 4.9 on a copy first |
| R5 | Let's Encrypt in the native installer untested | Certificate not issued or not renewed after 90 days | Medium | Use your own TLS proxy, or run 4.9 |
| R6 | Docker images on GHCR are private | `docs/guides/docker-install.md` fails at `docker pull` | Medium (Docker path only) | Use the native installer, or make the packages public |
| R7 | Ceph RBD and plain LVM untested | Clones, linked clones across nodes, snapshots or backups failing on those storages | Medium (only with Ceph/LVM) | Use LVM-thin, ZFS, directory or NFS storages |
| R8 | Cross-cluster and cross-location moves partly untested | A move failing half-way; *Finish the move* needed | Medium | Keep *Allow moves to other clusters and locations* off (default) |
| R9 | Provider side of routed/failover IPs (OVH, Hetzner) untested | Routed addresses unreachable although configured correctly inside the guest | Medium | Test one routed address with the real provider first |
| R10 | Real mail provider untested | Administrator alerts not delivered | Low | Send a test notification after configuring `MAIL_*` |
| R11 | Windows OpenSSH key login untested | Keys written but sshd not reading them | Low | Offer SSH keys on Windows only after 4.5 |
| R12 | No external security review | Unknown issues in an internet-facing panel | Medium | Keep the panel behind a VPN or an IP allow-list; 2FA is enforced |
| R13 | No Virtualizor import, no NAT VPS (both cancelled 2026-12-24) | Migrating customers is manual; NAT plans are not offered | Known limitation | Adopt existing VMs with the adoption wizard |

What is **not** a known risk any more (verified on 9–11 December 2026): least-privilege tokens,
the guest agent on Debian, Ubuntu, RHEL family, openSUSE, Arch, FreeBSD and Windows, all
bundled Linux recipes on at least one supported system, Windows apps, backups to PBS, HA
power actions, live moves within a cluster, firewall and isolation, the console through a
TLS proxy.

## 3. The next test lab

Reinstall Proxmox VE 9.x on each node from the ISO, one by one, then join them.

**Recommended: four nodes**

| Node | Role | Storage |
|---|---|---|
| A, B, C | One cluster (`pvecm create` on A, `pvecm add` on B and C) | A: LVM-thin + ZFS; B: ZFS + plain LVM; C: LVM-thin; on all three one empty extra disk for Ceph |
| D | Standalone node (its own "cluster" in the panel) | LVM-thin |
| — | Shared | One NFS export mounted on A, B, C; Proxmox Backup Server as a VM (on D or outside) |

Three cluster nodes give HA real quorum, allow Ceph (three OSDs), and a replication target
that is not the move target. Node D is the second cluster for `remote_migrate`. With only
three machines, use A + B as the cluster and C standalone; then skip Ceph, the HA quorum
items and the three-node replication test.

**Network:** the spare public IPv4 addresses as before, plus an IPv6 /64 (better /48 or /56)
routed to the bridge if possible. For the AVX2 checks, the nested hosts must pass AVX2
through (VMware: expose the host CPU's features).

**After the reinstall:**

1. In the panel, delete the old clusters (their nodes no longer exist), then add the new
   ones with new pool-limited tokens (section 2.3 of
   [real-proxmox-verification.md](real-proxmox-verification.md)); also an incoming move token
   on node D (ADR 0037).
2. Build the templates with `deploy/proxmox/build-templates.sh` on a node shell
   (administrators run it; agents never use SSH to hypervisors), once with the default CPU
   type and once with `CPU=x86-64-v3 ONLY="ubuntu-26.04"`; then the Windows Server 2022 and
   FreeBSD templates per their guides.
3. Locations, IP pools (one IPv4 bridged, one routed, one IPv6), packages, OS templates.

## 4. Remaining tests

Each item: what to do, what to expect. IDs are used in section 5.

### 4.0 Regression on the reinstalled lab (0.1.8-rc.7)

Everything verified so far ran on the old nodes. After the reinstall, run the main flows
once more on the new lab before the open items below, so a reinstall problem is not
mistaken for a new one. Items marked *rc.7* exercise the fixes of the 0.1.8-rc.6 audit.

| ID | Steps | Expected |
|---|---|---|
| G1 | Add the cluster and node D with new pool-limited tokens (also without `Pool.Audit` and without `Datastore.Audit` on `/storage` once, to see the warning); sync | Permission check lists nothing missing or excess with the right token, and names the missing privilege otherwise; nodes, storages, bridges, templates synced; storage health filled |
| G2 | Templates: `build-templates.sh` (Debian 12/13, Ubuntu 22.04/24.04/26.04, AlmaLinux 8/9, Rocky 9), Windows Server 2022, FreeBSD 14/15; *Copy to a node* of one template, and one copy to a storage of another type | Copies succeed; the refused one is refused before anything is cloned; a copy whose clone fails deletes only its clone (*rc.7*: the clone's task is waited for) |
| G3 | Create, reinstall and *Rebuild from scratch* one server of each template family (Debian, Ubuntu, AlmaLinux, Windows, FreeBSD), full and linked clone | *Active* after cloud-init / Windows setup; every check from inside passes |
| G4 | Power: start, shutdown (also a guest ignoring it), stop, reboot; suspend in *Shutdown* and *Pause* mode, unsuspend | States match Proxmox; shutdown timeout honoured |
| G5 | Root password, hostname, disk grow, *Edit IP addresses*, primary change, *Apply again*, SSH keys (Linux and Windows) | Applied inside the guest, kept across a restart |
| G6 | *rc.7*: start two operations on one server at once (e.g. power and reinstall from the API in parallel, or reinstall while a snapshot is taken) | One runs, the other answers `409`; nothing half-done |
| G7 | Firewall (*drop* with rules, rule set), isolation, anti-spoofing from a neighbour | As verified before |
| G8 | Admin console and customer console link, over plain HTTP and through a TLS proxy (*rc.7*) | Link works once; its API answer and redirect carry `Cache-Control: no-store, private`; the link is not in nginx's access log; the page's history is encrypted only over HTTPS |
| G9 | Snapshots (take, roll back, delete); backups (manual, daily, weekly, monthly, restore, delete, confirmed replacement when all slots hold scheduled backups); cancel a running backup from the task list (*rc.7*) | Cancelled backup ends *failed* once, no stage runs after the cancel, no VM lock left |
| G10 | Move a running server to another node, and try a second move while the first runs (*rc.7*) | First succeeds; second refused |
| G11 | Apps: install (post and with the order), action, upgrade, uninstall, retry, cancel on Linux; IIS or Chocolatey on Windows with a user-owned `C:\ProgramData\Proxmotion` and a junction in place of `apps` (*rc.7*) | Runs succeed; a retry or uninstall on an installation that changed meanwhile answers `409`; the Windows folders end owned by SYSTEM with nothing written through the junction |
| G12 | Usage: a small traffic quota with *suspend*; a usage limit with *stop*; let a suspend fail once (e.g. the node unreachable) (*rc.7*) | Suspended and unsuspended as configured; a failed suspension leaves the server *active* without a suspension cause |
| G13 | Drift: change cores by hand, migrate a VM by hand, delete a VM by hand | Reported, never repaired automatically |
| G14 | rDNS through PowerDNS, webhooks to a receiver, a test email | As verified before |
| G15 | LXC pilot: create, reboot, reinstall, console, terminate | As verified before |
| G16 | Native install of 0.1.8-rc.6 on a Debian server, then `sudo proxmotion upgrade` to 0.1.8-rc.7 (*rc.7*); once with MariaDB stopped during the backup | Panel closed (503) during the dump; a failed dump reopens the panel and changes nothing; the upgrade then finishes |

Already run on the old nodes before the reinstall (2026-12-11, PVE 9.3.1, Debian 13, from a
local Docker panel); repeat them on the new lab anyway:

- ~~G6: four operations (reboot, password reset, suspension, backup) started on one server at
  the same moment from four processes: one ran, three were refused (*Another task is still
  running*); on the suspended server reboot, start, password reset, SSH keys, reinstall and a
  second suspension were refused~~.
- ~~G9: a running backup cancelled from the task list: vzdump ended *interrupted by signal*, no
  archive and no row, no VM lock. A backup whose task was ended while vzdump went on to
  finish (`OK`) was neither recorded nor pruned~~. Finding: that archive stayed on the storage,
  unknown to the panel (the cancel's `StopProxmoxTask` came too late when vzdump had just
  ended). `StopProxmoxTask` now waits for vzdump to end and deletes an archive whose notes
  carry the backup's uuid while no backup records it, also after a backup task failed or
  passed its deadline; ~~a cancel landing 0.25 s after vzdump ended `OK` left no archive, and a
  normal backup afterwards was recorded as before~~ (verified the same day).
- ~~G10: three moves of one running server requested at the same moment: one live move to the
  other node ran and succeeded, two were refused; a move requested while the previous one was
  marked migrated but not recorded was refused (*Finish the move first*)~~ (that state was
  written by hand).
- ~~G12: a traffic quota of 1 byte with *suspend*: the suspension was queued with cause
  `traffic` and its reason, then failed (the cluster's address pointed to an unreachable host
  for the test); the server stayed *active* with no cause and no reason, and the violation was
  resolved once the quota was removed~~.
- ~~G2: a Windows Server 2022 template copy (40 GiB) past its deadline while Proxmox still
  cloned~~. Finding: the panel stopped the clone, and Proxmox left the half-made VM locked
  (`lock: clone`) with its disks, which only root may unlock, so the cleanup's destroy failed
  (*VM is locked (clone)*). A clone past its deadline is now left to end
  (`TemplateCopier::CLONE_GRACE_MINUTES`, 120) and its VM deleted afterwards: the copy then
  failed about 2.5 minutes later with the VM gone from both nodes and the template unlocked.
  A clone still running after that is stopped, and a lock it leaves is named in the copy's
  error with the `qm unlock` and `qm destroy` to run.

### 4.1 WHMCS (needs a WHMCS licence; the top priority)

| ID | Steps | Expected |
|---|---|---|
| W1 | Install the module from `proxmotion-WHMCS` into WHMCS 8.x (PHP 7.4) and 9.x; add a server with the panel address and token; *Test Connection* | Connection ok; token masked in the module log |
| W2 | Product with module settings (package, location, OS template); generate the configurable options (`app`, extra IPs, RAM, OS, location, snapshots, backups) | Options created with the names the module reads from `$params['configoptions']` |
| W3 | Order and pay as a client; let the module create the account | Server created; service *Active*; domain = hostname; root password on the service (WHMCS's when ≥ 12 characters) |
| W4 | Suspend, unsuspend, terminate from the admin area and through WHMCS's cron (overdue invoice) | Panel follows; `suspendreason` passed; termination audited |
| W5 | Upgrade the product (`ChangePackage`), with *Restart after upgrades* on and off | Resources changed; reboot only when set |
| W6 | Client area on the default themes: power, console link, reinstall (with an app), password, rDNS, firewall, snapshots, backups, SSH keys, apps (install, outputs, download, actions, upgrade, cancel), usage charts, reinstall limits | Every section works; CSRF `token` accepted; errors readable |
| W7 | Webhooks: set the access hash to the `whsec_…` secret; trigger provisioned, suspended, terminated, failed | `webhook.php` accepts signed events, refuses bad signatures and old timestamps, drops repeats; admin email on termination and failure |
| W8 | Paid apps: product addon mapped in setting 6; activate, cancel, terminate the addon | Entitlement granted and revoked; *Buy* shown without one |
| W9 | `UsageUpdate` from WHMCS's daily cron | `bwusage`/`bwlimit` of the services written; bandwidth shown on the client area |
| W10 | Two WHMCS installations against one panel with two billing systems | Each sees only its own servers |
| W11 | The WHMCS recipe (app) with a real licence key and download address | WHMCS installs; ionCube loaded; SystemURL set |

### 4.2 Proxmox topology (needs the new lab)

| ID | Steps | Expected |
|---|---|---|
| T1 | Ceph RBD pool on A–C, *Use for servers*; create servers on each node from one template on Ceph | Clones with `target` work; no template copy needed |
| T2 | Linked clone on Ceph across nodes | `full=0` used; server boots |
| T3 | Snapshot, rollback, backup and restore on Ceph and on plain LVM (B) | Ceph works; plain LVM refuses snapshots with a readable reason |
| T4 | HA with three nodes: power actions, suspension, termination, a node failure (power off B) | Panel reports the VM's real state; drift reports the node change; nothing deleted |
| T5 | Replicated server (ZFS, A→B) moved to C | Move succeeds or is refused with a reason; replication job state correct |
| T6 | `remote_migrate` from the cluster to D offline, and on ZFS | VM arrives, addresses kept, source deleted |
| T7 | Move to D with D's API port blocked | Move fails with a readable error; source VM untouched and running |
| T8 | Move to another location | New addresses applied inside the guest; old ones released; resolvers noted |
| T9 | Storage health with a degraded ZFS pool (detach a mirror disk) | Storage `warning`/`critical`; email `storage_unhealthy` |
| T10 | `build-templates.sh` with `CPU=x86-64-v3` on an AVX2 node and on a node without AVX2 | Template created on the first; refused with the message on the second |
| T11 | HestiaCP on Ubuntu 26.04 with a v2 template | Fails at once with the AVX2 message (hestiacp 1.0.5) |

### 4.3 IPv6 (needs a routed IPv6 range)

| ID | Steps | Expected |
|---|---|---|
| V1 | Bridged IPv6 pool; create Debian, Ubuntu, AlmaLinux, Windows and FreeBSD servers | Address and default route set; ping6 out; checks from inside pass |
| V2 | Routed /64 per server | Address from the /64; reachable from outside |
| V3 | IPv6 primary address change and additional IPv6 addresses | Applied inside the guest, kept across restarts |
| V4 | IPv6 PTR through PowerDNS | PTR published and removed |
| V5 | WireGuard and OpenVPN with IPv6 through the tunnel | Client gets IPv6 through the tunnel; no leak |
| V6 | Firewall rules with IPv6 sources under *drop*, isolation with IPv6 | As with IPv4 |

### 4.4 Networking and firewall

| ID | Steps | Expected |
|---|---|---|
| N1 | Server with *drop* policy on a pool served by DHCP inside the guest (a template using DHCP) | Lease obtained (DHCP client traffic allowed), DHCP server replies from other guests still dropped |
| N2 | Routed /32 with a real failover-IP provider | Reachable from the internet |
| N3 | VM tags with limited *user tag access* (`/cluster/options` `user-tag-access`) | Refused tags reported, server still created |
| N4 | Proxmox search for the address tag | VM found by its address |
| N5 | WHMCS/WISECP services taking a generated hostname | Domain set from the create answer |

### 4.5 Windows

| ID | Steps | Expected |
|---|---|---|
| M1 | Install OpenSSH Server on the Server 2022 template; add and delete keys from the panel | Added key logs in; deleted key refused |
| M2 | Cancel an app while `msiexec` or a setup child runs | Runner and children ended; Windows Installer service left |
| M3 | Cancel an app while its runner restarts Windows | Installation *failed*; scripts after the restart noted as left running |
| M4 | Windows setup wait during specialize, OOBE and Cloudbase-Init's restart on a fresh create | *Active* only after setup; no `WIN-…` name in the checks |

### 4.6 Linux guests and apps

| ID | Steps | Expected |
|---|---|---|
| L1 | Install an app on a template without psmisc (no `fuser`) while apt is locked | `pgrep` fallback waits, install succeeds |
| L2 | LAMP, LEMP, WordPress with Let's Encrypt (needs a domain pointing at the server) | Certificate issued; renewal timer present |
| L3 | cPanel and Plesk on the other supported systems (Rocky 8–9, Debian 12) | Installed, panel answers |
| L4 | FreeBSD from the ISO path of the guide | Same checks as the cloud image |
| L5 | CloudLinux 8 (needs a licence) | cloud-init wait correct |

### 4.7 Backups and snapshots

| ID | Steps | Expected |
|---|---|---|
| B1 | PBS with a pool-limited token: backup, restore, delete | Works without extra privileges |
| B2 | Backup and restore of a large server (≥ 200 GB) | Within the 6-hour deadline; progress visible |
| B3 | `GET …/storage/{storage}/content?content=backup&vmid=` on dir, NFS and PBS | Volume, notes, size and ctime listed |

### 4.8 Database

| ID | Steps | Expected |
|---|---|---|
| D1 | The OS template migrations (`distribution` NOT NULL, operating systems) on MariaDB 10.11 and MySQL 8 with existing templates | Data kept |
| D2 | Usage rollups `upsert` on MariaDB over a day | One row per server and hour; no duplicates |

### 4.9 Installation and upgrades

| ID | Steps | Expected |
|---|---|---|
| I1 | Native install with `--letsencrypt` on a domain | Certificate issued; `certbot renew --dry-run` passes and reloads nginx |
| I2 | `sudo proxmotion upgrade` (#87) from 0.1.8-rc.5 to rc.6, also interrupted and run again | Backup taken, maintenance mode, migrations, services and HTTP checks; an interrupted run recovers |
| I3 | `proxmotion upgrade --compose` | All images pulled with the target tag |
| I4 | Docker: pull the published images (after they are public), upgrade between two published versions | Works as the guide says |
| I5 | arm64 native install | Works |
| I6 | A real mail provider with `MAIL_*` | Notifications delivered in English and Turkish |

### 4.10 Scale

| ID | Steps | Expected |
|---|---|---|
| S1 | 100+ servers (small Linux) across the lab, created through the API in bursts | No duplicate VMIDs or addresses; queue drains; no stuck tasks |
| S2 | `usage:collect`, `infra:sync`, `servers:stats` over 24 hours with 100+ servers | Each run finishes before the next; no overlaps or gaps in usage history |
| S3 | Two queue workers and the scheduler on the native install for a week | No failed jobs other than expected ones |

### 4.11 Deferred

- WISECP module end to end (after WHMCS; WISECP is not in use yet).
- arm64 and CloudLinux if no hardware or licence is available.

## 5. Suggested order

1. Reinstall the lab (section 3), templates, panel setup.
2. The regression of section 4.0 (G1–G16).
3. T10, T11, then the topology items T1–T9.
4. IPv6 (V1–V6) if a range is available.
5. Networking, Windows, Linux leftovers (N1–N5, M1–M4, L1–L4), backups (B1–B3).
6. Scale (S1–S3) and installation (I1–I6).
7. WHMCS (W1–W11) as soon as a licence is available; this decides whether a production
   release is possible.
