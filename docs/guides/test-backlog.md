# Test backlog (1.0.3)

Real-system verification backlog, opened on 2026-12-14 for 0.1.9-rc.2, reconciled
against GitHub records through 1.0.3 and audited against every panel feature on
2026-12-18 ([§20](#20-coverage-audit-2026-12-18)).

- The authoritative list of what has been verified stays in
  [AGENTS.md §10](../../AGENTS.md#not-yet-verified-against-real-systems); strike an item
  through there with the date when it passes, and tick it here.
- How to prepare a node, a token and the panel: [real-proxmox-verification.md](real-proxmox-verification.md).
- Readiness estimate, risks and the planned test lab: [remaining-verification.md](remaining-verification.md).
- The status and evidence under each item record real-system coverage. Automated checks
  and adjacent scenarios provide context for open items.

**Contents**

1. [How to resume](#1-how-to-resume)
2. [Features and guards since 0.1.9-rc.2](#2-features-and-guards-since-019-rc2)
3. [Regression after a lab reinstall](#3-regression-after-a-lab-reinstall)
4. [WHMCS module](#4-whmcs-module)
5. [WISECP module](#5-wisecp-module)
6. [Proxmox topology, storage and moves](#6-proxmox-topology-storage-and-moves)
7. [IPv6](#7-ipv6)
8. [Networking and firewall](#8-networking-and-firewall)
9. [Windows guests](#9-windows-guests)
10. [Linux and FreeBSD guests](#10-linux-and-freebsd-guests)
11. [App Marketplace recipes](#11-app-marketplace-recipes)
12. [Snapshots and backups](#12-snapshots-and-backups)
13. [Usage, live figures and the dashboard](#13-usage-live-figures-and-the-dashboard)
14. [Database](#14-database)
15. [Installation, upgrades and Docker](#15-installation-upgrades-and-docker)
16. [Email, webhooks, rDNS](#16-email-webhooks-rdns)
17. [Scale and long runs](#17-scale-and-long-runs)
18. [Deferred or blocked](#18-deferred-or-blocked)
19. [Known environment notes](#19-known-environment-notes)
20. [Coverage audit (2026-12-18)](#20-coverage-audit-2026-12-18)

Each line: **ID** — what to do → what to expect. *Needs:* what must exist first.

## 1. How to resume

- **Repository state:** `main` holds 1.0.3 (tag `v1.0.3`). Where testing stands, what comes next and how agents share the lab: [agent-handoff.md](agent-handoff.md).
- **Checks before any commit:** `composer ci:check` inside `panel/` and `shellcheck` on
  changed scripts. Locally, four image tests (`ImageMetadataTest`, two in `BrandingTest`)
  fail without GD/Imagick support for WebP/JPEG metadata; CI passes them.
- **Never** run `php artisan test` inside the development `app` container without the
  in-memory SQLite settings: it migrates the development MariaDB from scratch.
- **Real Proxmox:** only the test lab, only when a maintainer asks. The panel never uses SSH
  (AGENTS.md §3.3 rule 8); an agent may use a node's shell only on the lab nodes and with the
  key the maintainers set up for it (see the local `.lab/LAB.md`).
- **Release steps:** `panel/VERSION`, `deploy/docker/production/.env.example`, the status
  line of `README.md` and `PRODUCT.md`, `docs/wiki/Features.md` §17 when something was
  verified, and `docs/releases/<version>.md`; then tag `v<version>` on `main`, which runs
  `.github/workflows/release.yml`.
- **Order of work:** follow [handoff §2](agent-handoff.md#2-next-in-order) and the
  [E1 selection checklist](agent-handoff.md#e1-selection-checklist).

### 1.0.3 reconciliation

This baseline uses GitHub evidence available through 2026-12-17 for the tagged 1.0.3
state and earlier runs, with the subsequent E1–E6 lab reconciliation. The evidence key gives each run's date and environment. A historical
pass retains the scope of its run. The reinstall regression requires evidence on the reinstalled lab.

- **VERIFIED** means the recorded real run meets the acceptance criteria. Its checkbox is checked.
- **PARTIALLY_VERIFIED** means at least one part of the scenario has real evidence and another part remains open.
- **NOT_TESTED** means the specified scenario lacks a documented real attempt. A setup attempt that never reached the target condition stays here.
- **BLOCKED** means a required environment, service, licence, artefact or maintainer decision is missing.
- **FAILED** means a recorded run reached the condition and missed the expected result.
- **DUPLICATE** points to the checklist entry that owns the same or encompassing scenario.

Each original checklist item is one counting unit, including items with several acceptance
criteria. Identifiers shared by two sections are qualified by section in references. The six
formerly unnamed topology checks use TM1–TM6. Deferred entries use X1–X6.
The totals omit §§4–5, §11 R4, H2 and the WISECP note in §18, including all module-dependent
scenarios. Generic panel API, webhook and console checks stay in scope. §19 provides environment
context. The percentage divides VERIFIED by unique in-scope checks. DUPLICATE rows are
outside the denominator. BLOCKED has its own column.

| Category | Unique | Verified | Partial | Untested | Blocked | Failed | Duplicates | Complete |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| §2 Features and guards | 72 | 29 | 18 | 24 | 0 | 1 | 1 | 40.3% |
| §3 Reinstalled-lab regression | 16 | 3 | 11 | 1 | 1 | 0 | 0 | 18.8% |
| §6 Topology, storage and moves | 23 | 9 | 6 | 7 | 0 | 1 | 0 | 39.1% |
| §7 IPv6 | 7 | 0 | 2 | 0 | 5 | 0 | 0 | 0.0% |
| §8 Networking and firewall | 6 | 0 | 2 | 3 | 1 | 0 | 0 | 0.0% |
| §9 Windows guests | 7 | 0 | 4 | 2 | 1 | 0 | 0 | 0.0% |
| §10 Linux and FreeBSD | 8 | 0 | 2 | 3 | 3 | 0 | 0 | 0.0% |
| §11 App recipes | 3 | 0 | 1 | 1 | 1 | 0 | 2 | 0.0% |
| §12 Snapshots and backups | 6 | 0 | 3 | 3 | 0 | 0 | 1 | 0.0% |
| §13 Usage and dashboard | 5 | 0 | 1 | 4 | 0 | 0 | 1 | 0.0% |
| §14 Database | 3 | 0 | 0 | 3 | 0 | 0 | 0 | 0.0% |
| §15 Installation and upgrades | 7 | 0 | 1 | 2 | 4 | 0 | 0 | 0.0% |
| §16 Email, webhooks and rDNS | 1 | 0 | 0 | 0 | 1 | 0 | 0 | 0.0% |
| §17 Scale and long runs | 4 | 1 | 2 | 1 | 0 | 0 | 0 | 25.0% |
| §18 Deferred checks | 4 | 0 | 0 | 0 | 4 | 0 | 2 | 0.0% |
| **Total** | 172 | 42 | 53 | 54 | 21 | 2 | 7 | 24.4% |

#### Remaining work and prerequisites

| Availability | Checks |
| --- | --- |
| Documented lab and existing fixtures | §2 open evacuation, dashboard, alert and data-safety cases, starting with E1. Console layout cases need the matching guest layouts and clipboard tools, and theme activation needs a built Harbor. G1–G5, G7, G9, G11–G14 as Linux parts and fixtures allow. §6 TM1–TM6, T12–T13 and T15–T17 as matching storage and disposable guests allow. NW1, NW3, NW4, L1, L4, L6, L8, L10, §11 R3, B2–B5, B7, U1–U2, U4–U5 and S2–S4. Multi-day runs and large disks need a reserved window and sufficient disposable capacity. |
| Lab preparation | B1 needs PBS with a pool-limited token. NW5 needs a PowerDNS reverse zone and its Windows portion follows the Windows-last order. NW6 needs an approved probe outside the guest network. §11 R1 and I1 need a test DNS name and ACME reachability. G8, K31, I7 and U3 need the specified native TLS or proxy configuration. I2 needs the historical installer artefacts and a disposable native install. V1–V7 and L7 need the lab IPv6 allocation. T10 needs an AVX2-capable and a non-AVX2 test environment. |
| Windows after eligible non-Windows lab work | M1–M5 and M7, plus the Windows portions of earlier groups. M6 also needs a gateway that drops ICMP. |
| External service, licence, hardware or maintainer decision | NW2 needs a provider-routed failover IP. M6 and L9 need an ICMP-dropping gateway. L5 needs a CloudLinux licence and image. §11 R2 needs usable cPanel/Plesk licences or trials. I5 needs arm64. I6 and H1 need real SMTP and test mail accounts. DB1–DB3 need isolated MariaDB/MySQL fixtures, and DB2 needs a full day. I3–I4 need accessible GHCR images. G16 needs the published 1.0.3 archive. X1, X2, X5 and X6 need maintainer decisions, and X5 also needs power telemetry. |

For production, prioritise ownership and reservation safety (K13–K22, K28–K30,
TM1–TM6), least-privilege operations (G1, E9, B1, B5, U1 and U4), lifecycle and recovery
(G3–G5, G9, G12–G13, B2 and B7), guest networking (V1–V7, NW1, NW2 and NW6), native upgrades
and public deployment (G16, I1–I4), TLS console and live authentication (G8, I7, U3),
Windows setup and apps (M4–M7), and data and scheduler behaviour (DB1–DB3, U2, S2–S3).

#### Evidence key


##### lab-17

2026-12-17 and 2026-12-18, PVE 9.3.1. Nested lab: a three-node cluster with Ceph RBD and a standalone node, the development stack on 1.0.4-beta.1 and 1.0.4-beta.2, a pool-limited panel token. Fixes found in these runs: [#163](https://github.com/proxmotion-devs/proxmotion/pull/163) to [#172](https://github.com/proxmotion-devs/proxmotion/pull/172) (in [1.0.4-beta.2](../releases/1.0.4-beta.2.md) where merged), [#175](https://github.com/proxmotion-devs/proxmotion/pull/175), [#176](https://github.com/proxmotion-devs/proxmotion/pull/176), [#177](https://github.com/proxmotion-devs/proxmotion/pull/177), and proxmotion-recipes [#3](https://github.com/proxmotion-devs/proxmotion-recipes/pull/3) and [#4](https://github.com/proxmotion-devs/proxmotion-recipes/pull/4).

##### lab-16

2026-12-16, PVE 9.3.1. Nested lab. [PR #137](https://github.com/proxmotion-devs/proxmotion/pull/137), [1.0.2 release notes](../releases/1.0.2.md) and [Features §17](../wiki/Features.md#17-verification-status).

##### scale-16

2026-12-16, PVE 9.3.1. Scale run. [PR #154](https://github.com/proxmotion-devs/proxmotion/pull/154) and [1.0.3 release notes](../releases/1.0.3.md); fixes [#152](https://github.com/proxmotion-devs/proxmotion/pull/152) and [#153](https://github.com/proxmotion-devs/proxmotion/pull/153).

##### lab-06

2026-12-06, PVE 9.3.1. Standalone and first cluster runs. [PR #79](https://github.com/proxmotion-devs/proxmotion/pull/79) and [real Proxmox verification §5.1](real-proxmox-verification.md#51-runs-so-far).

##### lab-07

2026-12-07, PVE 9.3.1. Two-node cluster. [PR #82](https://github.com/proxmotion-devs/proxmotion/pull/82) and [AGENTS §10](../../AGENTS.md#not-yet-verified-against-real-systems).

##### lab-08

2026-12-08, PVE 9.3.1 where applicable. Two-node cluster and supporting services. [PR #82](https://github.com/proxmotion-devs/proxmotion/pull/82) and [AGENTS §10](../../AGENTS.md#not-yet-verified-against-real-systems). SMTP and webhook results are service tests.

##### lab-09

2026-12-09, PVE 9.3.1 where applicable. Two-node cluster and database containers. [PR #83](https://github.com/proxmotion-devs/proxmotion/pull/83) and [AGENTS §10](../../AGENTS.md#not-yet-verified-against-real-systems). MySQL 8.4 and MariaDB 10.11 container results have no PVE dependency. Token scope varies by run.

##### lab-10

2026-12-10, PVE 9.3.1. Rebuilt templates, guests and apps. [PR #86](https://github.com/proxmotion-devs/proxmotion/pull/86), [0.1.8-rc.4 notes](../releases/0.1.8-rc.4.md) and [Features §17](../wiki/Features.md#17-verification-status).

##### lab-11

2026-12-11, PVE 9.3.1 where applicable. Windows, native install and backup runs. [PR #89](https://github.com/proxmotion-devs/proxmotion/pull/89), [0.1.8-rc.7 notes](../releases/0.1.8-rc.7.md) and [AGENTS §10](../../AGENTS.md#not-yet-verified-against-real-systems).

##### lab-oct

2026-10-16, PVE 9.2.2. Initial drift checks. [First integration run record](https://github.com/proxmotion-devs/proxmotion/commit/f985250d) and [AGENTS §10](../../AGENTS.md#not-yet-verified-against-real-systems).

##### tag-103

GitHub release status. v1.0.3 tag. [PR #155](https://github.com/proxmotion-devs/proxmotion/pull/155) and [release workflow run](https://github.com/proxmotion-devs/proxmotion/actions/runs/49896224955). The image build failed at Buildx setup and the archive job was skipped. The [1.0.2 release](https://github.com/proxmotion-devs/proxmotion/releases/tag/v1.0.2) has an archive.

##### deferred

Backlog §18 and handoff §2. Maintainer prerequisites. [PR #156](https://github.com/proxmotion-devs/proxmotion/pull/156) for the handoff and [AGENTS §10](../../AGENTS.md#10-roadmap) for deferred product work.

## 2. Features and guards since 0.1.9-rc.2

### 2.1 Node evacuation (*Move servers to another node*, node page)

*Needs:* a cluster of at least two nodes, three or more servers on node A, a storage of the
same type on node B.

- [x] **E1** — Open `/admin/nodes/{A}` → *Move servers to another node*; the dialog lists
  only A's servers that are not terminated → every running and stopped server listed, with
  its state. Verified 2026-12-16 UTC (2026-12-17 locally), PVE 9.3.1, 1.0.3 plus
  [PR #158](https://github.com/proxmotion-devs/proxmotion/pull/158). The patched controller
  returned three unique source guests with power states matching Proxmox: running,
  running and stopped. The peer guest and terminated records were excluded. The dialog
  uses the existing power badge for those values. The lab check exercised the controller
  and live Proxmox data. No browser screenshot or evacuation was made.
  - **VERIFIED** — Source membership and observed power matched on the real lab. See PR #158.
- [x] **E2** — Choose two running servers, target node B and its LVM-thin storage, leave
  *maintenance* off → two `move` tasks queued, each a live migration; both servers on B
  afterwards with the same VMID, addresses and MAC; A stays *active*. 2026-12-16 (PVE 9.3.1): one running and one stopped server moved from 127 to 129 (VMID kept) and a server on another node was refused (*The server is not on this node.*).
  Verified 2026-12-16 UTC (2026-12-17 locally), PVE 9.3.1, 1.0.3 with the
  [E1 follow-up, PR #158](https://github.com/proxmotion-devs/proxmotion/pull/158).
  The evacuation service queued two live moves together with maintenance off.
  Both running Debian guests reached the peer node on LVM-thin, with the same
  VMIDs, MAC addresses and assigned IPs. Both tasks succeeded. The source node
  stayed out of maintenance.
  - **VERIFIED** — Both live evacuation tasks passed on the real lab. See PR #158.
- [x] **E3** — Repeat with *Put the node into maintenance first* ticked → A shows
  *maintenance* before the moves start; new servers are no longer placed on A (create one
  through *Package* placement and check it lands elsewhere). Verified 2026-12-16 (PVE 9.3.1): with node 127 in maintenance a new server was placed on another node.
  - **VERIFIED** — Evacuation with maintenance and subsequent package placement off the source were recorded.
    [lab-16](#lab-16)
- [x] **E4** — Choose a server with snapshots on local storage and one HA-managed server →
  each refused with its own reason in the result list; the others still moved. 2026-12-16 (PVE 9.3.1): a server with a snapshot on LVM-thin was refused (*The VM has snapshots*).
  Verified in a further run on 2026-12-16 at 22:50 UTC (2026-12-17 locally), PVE 9.3.1,
  panel 1.0.3. One evacuation batch selected four running Debian guests on LVM-thin.
  The snapshot and HA guests got their respective refusal messages, had no move records
  and stayed running on the source. Both eligible guests completed live moves to the
  peer's LVM-thin with unchanged VMIDs, MACs and assigned addresses. One evacuation audit
  entry contained all four selections.
  - **VERIFIED** — Both controls were refused and both suitable guests moved. See PR #160.
- [x] **E5** — Choose a target storage of another type (ZFS from LVM-thin) → refused before
  any task starts (`Storage::copiesTo()`). Partial on 2026-12-16 UTC (PVE 9.3.1):
  LVM-thin → Ceph RBD was refused with the incompatible-storage reason before a move or
  task was created. The guest stayed on the source. ZFS was unavailable in the lab, so
  the original LVM-thin → ZFS case remains open.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: file-backed zpool 'zfs-test' (zfspool) added on node B/node
    C; node evacuation of l8.example.com (QEMU 103, disks on local-lvm lvmthin, running) from node B
    to node C storage zfs-test was refused before any move or task: 'Proxmox cannot copy the disks
    from local-lvm (lvmthin) to zfs-test (zfspool): choose a storage of the same type…' (0 new
    tasks, 0 new moves, guest stayed). LVM-thin -> Ceph RBD refused earlier (2026-12-16). Finding: a
    container (tm6, LXC 101) passed to the evacuation backend got the misleading 'The VM of this
    server is not on its node.' (the node page itself lists containers as not moved).
    [lab-17](#lab-17)
- [x] **E6** — Choose a server that already has a running task → refused for that server
  only (*Another task is still running*). Verified 2026-12-16 UTC (PVE 9.3.1). A real reboot task
  was running when the two-guest evacuation service request was sent. The busy guest
  received that refusal, completed its reboot and stayed on the source. The second guest
  completed its live move and was running on the peer.
  - **VERIFIED** — The busy guest alone was refused in the live batch. See PR #160.
- [x] **E7** — Ten servers at once → moves run one after another per server without
  overlapping locks; none stuck; the audit log has `node.evacuation_requested` with the list.
  - **VERIFIED** — 10 running Debian 13 (Ceph linked clones) on 129 evacuated to 128/cephvm in one
    request: 10 moves + 10 tasks, audit node.evacuation_requested with all 10 uuids; Proxmox ran the
    10 qmigrate in parallel (~20 s, all OK), panel tasks finished 36-211 s staggered by the single
    dev worker; all succeeded, none stuck, no VM lock left, all running on 128, VMIDs kept
    [lab-17](#lab-17)
- [x] **E8** — Stopped server in the selection → offline migration with `targetstorage`;
  stays stopped on B. Verified 2026-12-16 (PVE 9.3.1): a stopped server moved offline and stayed stopped.
  - **VERIFIED** — Selected stopped guest moved offline and stayed stopped. [lab-16](#lab-16)
- [x] **E9** — A pool-limited token (the permission check's exact privileges) → same as E2.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: permission check no missing/excess; UI evacuation c1a+c1b
    127→128 local-lvm live, VMID/MAC/IP kept, still in pool, source LVs gone, audit lists both
    [lab-17](#lab-17)

### 2.2 Dashboard totals and breakdowns

*Needs:* at least two online nodes with running guests.

- [x] **D1** — CPU card: total GHz = Σ(threads × `cpuinfo.mhz`) of the nodes shown; in use =
  that × CPU share. Compare with `lscpu` / *Summary* of each node (model and MHz). Run on 2026-12-16 (PVE 9.3.1): 192 threads × 2300 MHz = 441.6 GHz, as shown.
  - **VERIFIED** — 2026-12-17: total 441.6 GHz; used 1.5 GHz vs Σ(cpu×maxcpu×2.3 GHz)=1.18 cluster +
    solo within one refresh [lab-17](#lab-17)
- [ ] **D2** — CPU card on a node whose CPU scales its clock (`mhz` changes between reads) →
  figure moves with it, no error.
  - 2026-12-30, 1.1.0-rc.4. Two dashboard data snapshots 29 seconds apart showed
    2299.998 MHz on both nodes without errors. Used MHz changed from 2,502 to 1,104 on
    one node while its clock stayed fixed. The PVE 9.3.1 status read also gave 2299.998 MHz.
  - **BLOCKED** — nested ESXi lab reports a fixed 2299.998 MHz on every node; needs a host with
    frequency scaling [lab-17](#lab-17)
- [x] **D3** — Memory card: total and used equal the sum of the nodes' *Summary* figures
  (within one refresh). Run on 2026-12-16 (PVE 9.3.1): 251.5 GiB in all, the sum of the four nodes.
  - **VERIFIED** — 2026-12-17: used 15.7 GiB = 4.12+4.61+3.67 (pvesh /nodes) + 3.3 solo
    [lab-17](#lab-17)
- [x] **D4** — Storage card: total and used count a shared storage (NFS, PBS) once per
  cluster, local storages per node; compare with *Datacenter → Storage*.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1, 3-node cluster after infra:sync: Overview::storage() lists
    the shared Ceph RBD 'cephvm' once (node null; 60709725704 B total, 1110451720 B used = pvesm
    59286841/1084425 KiB on every node) and 'local'/'local-lvm' per node; totals 1640438441480 B =
    cephvm once + 3x local + 3x local-lvm, exactly pvesm. The four storages Proxmox reports inactive
    (zfs-test x3, plain-lvm) are left out of the totals. Shared storage was Ceph RBD; NFS/PBS not in
    the lab. [lab-17](#lab-17)
- [x] **D5** — Each card opens its per-node breakdown, closes on a second click; only one open
  at a time. Run on 2026-12-16 (PVE 9.3.1): the CPU and memory cards; opening one closes the other, a second click closes it.
  - **VERIFIED** — 2026-12-17: storage card opens its per-node table; opening CPU closed it; second
    click closes [lab-17](#lab-17)
- [x] **D6** — Storage cards folded under each node row, shared ones under their own row; the
  count of storages needing attention matches the warnings shown when unfolded.
  - **VERIFIED** — 2026-12-17: unfolded 127 (1 warning = zfs-test unavailable), 129 (2 = zfs-test +
    plain-lvm unavailable), shared row cephvm (1 = HEALTH_WARN); counts match [lab-17](#lab-17)
- [x] **D7** — Node page `/admin/nodes/{node}` still shows its own live figures and storages. Verified 2026-12-16 (PVE 9.3.1): the page of 45-15-41-129 shows its live figures, its storages with their servers and its tasks. Finding: panel tasks were listed under the server's current node, so a moved server's earlier tasks left the page of the node they ran on; tasks now record their node (PR #143).
  - **VERIFIED** — Node page showed its live figures, storages, servers and tasks. See [PR
    #143](https://github.com/proxmotion-devs/proxmotion/pull/143). [lab-16](#lab-16)

### 2.3 Dashboard network card and per-guest traffic

*Needs:* a running guest generating known traffic (`iperf3` to another host, or a 1 GB
download), and node shell access for the administrator to compare.

- [x] **N1** — Large figure = sum of the running guests' `netin`/`netout` per second. Start
  `iperf3 -c <host> -t 120` inside one guest → large figure within ±10 % of iperf3's rate
  after two refreshes. Verified 2026-12-16 (PVE 9.3.1) after the fix of the divisor (an iperf3 stream of 200 Mbit/s between two guests showed 259 Mbit/s before, 187–207 after).
  - **VERIFIED** — Measured traffic matched the tolerance after [PR
    #136](https://github.com/proxmotion-devs/proxmotion/pull/136). [lab-16](#lab-16)
- [x] **N2** — *Line* row = nodes' interface counters (Proxmox node RRD `netin`/`netout`) →
  compare with `ip -s link show <nic>` deltas over 30 s on the node.
  - **VERIFIED** — 2026-12-17: 128 ens192 240 s aligned: NIC rx 7609/tx 271 kbps vs RRD avg
    7668/271; dashboard line = latest RRD point (127 9.32/431, 128 9.28/363) [lab-17](#lab-17)
- [x] **N3** — *Nodes and local network* = max(0, line − servers); never negative, even while a
  guest bursts faster than the node RRD updates. Run on 2026-12-16 (PVE 9.3.1): line 350.5 Mbps, servers about 0.16, rest 350.3.
  - **VERIFIED** — 2026-12-17: iperf3 400M between two guests on 128: servers 380/422 Mbps > line
    8.3 Mbps → rest 0 bps (floored), never negative [lab-17](#lab-17)
- [x] **N4** — With all guests stopped → large figure `0 bps`; line equals the rest.
  - **VERIFIED** — 2026-12-17: all panel guests stopped: large figure 0 bps, line 26.7 Mbps = rest
    [lab-17](#lab-17)
- [x] **N5** — On the nested lab under ESXi (promiscuous vSwitch, see §19) → line high (flood),
  servers near 0, rest ≈ line. Verified 2026-12-16 (PVE 9.3.1): as N3, the line flooded by the promiscuous vSwitch.
  - **VERIFIED** — The real nested ESXi flood and the difference from guest traffic were recorded, including
    the environment explanation in §19. [lab-16](#lab-16)
- [x] **N6** — *Guests with the most traffic* list: the iperf3 guest first, its link opens
  the panel's server; a VM the panel does not manage is listed without a link; empty state
  when nothing runs. 2026-12-16 (PVE 9.3.1): the list is ordered by traffic and each panel server links to its page; the iperf3 case, an unmanaged VM and the empty state not tried.
  - **VERIFIED** — 2026-12-17: iperf3 guests first (c1a out 421, c1b in 379 Mbps); unmanaged VM 9500
    listed without a link; empty state shown when nothing runs (wording: finding F1)
    [lab-17](#lab-17)
- [x] **N7** — A guest restarted between two readings (counters reset) → no negative or huge
  spike; it simply reappears from the next reading. Verified 2026-12-16 (PVE 9.3.1): a guest restarted between two readings was missing from one reading and counted again from the next; no negative value or spike.
  - **VERIFIED** — Counter reset observed between readings without a negative delta or spike.
    [lab-16](#lab-16)
- [x] **N8** — Live migration of a busy guest → no double count across the two nodes. Verified 2026-12-16 (PVE 9.3.1): a live migration (129 → 127) under about 160 Mbit/s of guest traffic counted nothing twice; the traffic moved from the source node to the target after one empty reading.
  - **VERIFIED** — Busy live migration counted traffic once. [lab-16](#lab-16)
- [x] **N9** — Breakdown table columns *Line*, *Servers*, *Nodes and local network* add up per
  node.
  - **VERIFIED** — 2026-12-17: per node line = servers + rest (128: 9.3 = 0.11 + 9.2 Mbps; others
    servers 0) [lab-17](#lab-17)

### 2.4 Recent tasks

- [x] **T1** — Section folds and unfolds; the choice survives a reload (localStorage key
  `proxmotion.dashboard.tasks-open`). Verified 2026-12-16 (PVE 9.3.1).
  - **VERIFIED** — Fold state survived reload. [lab-16](#lab-16)
- [x] **T2** — Filters *Panel / Proxmox* and *Running / Succeeded / Failed*: each narrows the
  list; *Running* also lists queued panel tasks. 2026-12-16 (PVE 9.3.1): *Panel*, *Proxmox*, *Failed* and both together narrow the list as expected; *Running* not tried.
  - **VERIFIED** — 2026-12-17: Running lists a queued panel start (worker stopped) and a running
    root@pam vzdump; Succeeded narrows to succeeded rows [lab-17](#lab-17)
- [x] **T3** — *Show more* adds 15 rows each time, up to 150; disappears when there are no
  more. Verified 2026-12-16 (PVE 9.3.1) after a fix: a refresh in flight with the old `tasks_limit` answered after *Show more* and put the old list back, so the button vanished at 45 tasks (PR #142); then 15 → 150 in steps of 15, kept across refreshes.
  - **VERIFIED** — 15 to 150 and persistence across refreshes recorded in [PR
    #142](https://github.com/proxmotion-devs/proxmotion/pull/142); S4 adds load and a timing requirement.
    [lab-16](#lab-16)
- [x] **T4** — Open a row: user, UPID, start, end, duration or *Running for*, full error text. 2026-12-16 (PVE 9.3.1): a failed panel task opens with start, end, duration, the full error and a link to the server; a Proxmox row (user, UPID) not opened.
  - **VERIFIED** — 2026-12-17: running Proxmox vzdump row opens with user root@pam, UPID, start, end
    —, Çalışma süresi 55 s, server link [lab-17](#lab-17)
- [x] **T5** — Open a node shell (`vncshell`) from Proxmox's UI → row named *Shell on the
  node*, running while the window is open, with the console/shell note; ends when closed. Verified 2026-12-16 (PVE 9.3.1): a node shell opened through the API and kept open showed as *Shell on the node*, *Running*, with the console/shell note in its details; it ended when the websocket closed, and the dashboard showed it ended at its next reading of the node's tasks.
  - **VERIFIED** — The actual Proxmox shell task showed the expected name, running state, note and end on
    close. [lab-16](#lab-16)
- [x] **T6** — A Proxmox task of a panel server (e.g. `qmstart` from Proxmox's UI) links to
  that server; a terminated server's link says *(Terminated)* and still opens its page. 2026-12-16 (PVE 9.3.1): `qmstart` tasks of root@pam (live migration, restarts from the shell) link to their server; a terminated server's link not tried.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: with the 2026-12-16 links of current servers, the
    dashboard's panel task list (tasks_source=panel) shows the terminate task of the terminated
    c1a.example.com with 'Sunucuyu aç (Silindi)' (Open the server (Terminated)), href
    /admin/servers/<uuid>, and that page opens (200, status Silindi/Terminated, VMID 100, node B).
    Proxmox-side tasks deliberately link only servers that are not terminated (VMID may be reused).
    [lab-17](#lab-17)
- [x] **T7** — The running spinner turns with the OS's *reduce motion* on (slower) and off.
  - **PARTIALLY_VERIFIED** — 2026-12-17: browser pane has reduce motion ON: StatusBadge spinner
    computed animation spin, 2.5 s, infinite (base-layer animation:none overridden by the utility);
    motion-off state not switchable in the pane [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-24, 1.0.9-beta.1's built stylesheet in headless Chrome: a turn takes 2.5 s
    with *reduce motion* on and 1 s with it off.

### 2.5 Banner alerts and the terminated list window

- [x] **A1** — Dashboard banner: *Ignore* on one alert hides it for this administrator only
  (check with a second administrator); it returns when what it counts changes (e.g. a second
  node goes offline). 2026-12-16 (PVE 9.3.1): *Ignore* hid the failed-tasks alert and the bell count, and it came back with the next failed task; a second administrator not tried.
  - **VERIFIED** — 2026-12-17: Ignore failed-tasks as admin 1 → dismissed for admin 1 only; a second
    test admin still had both alerts (Attention::items); return-on-change verified 2026-12-16
    [lab-17](#lab-17)
- [x] **A2** — *Ignore all* hides every current alert; the bell shows the same state. 2026-12-16 (PVE 9.3.1): *Ignore all* hid the banner; the bell not compared.
  - **VERIFIED** — 2026-12-17: Ignore all cleared the banner and the bell went from 'Uyarılar: 1' to
    no count [lab-17](#lab-17)
- [x] **A3** — *Panel settings → Servers → Terminated servers*: set 1 day; a server
  terminated two days ago leaves *Show deleted servers*; its page, tasks and audit entries
  still open from direct links and the task list. 0 = always listed. Run on 2026-12-16 (PVE 9.3.1): with 1 day, a server terminated two days ago left *Show deleted servers* while servers terminated that day stayed; its page still opened from a direct link. 0 lists it again.
  - **VERIFIED** — 2026-12-17: 1 day + termination backdated 2 d: deb1 absent from terminated list
    (today's beta-rrd listed); its page and Görevler tab with step details open from a direct link.
    The panel has no audit-log page, so audit entries have no link to open; setting reset to unset
    afterwards [lab-17](#lab-17)
- [x] **A4** — `PROXMOTION_TERMINATED_LISTED_DAYS` in `.env` is the default when the setting
  was never saved. Verified 2026-12-16 (PVE 9.3.1): with no saved setting, `PanelSettings::get('terminated_listed_days')` returned the environment's value (3 with the variable set, 0 without).
  - **VERIFIED** — The unset panel setting used the environment value or the zero default. [lab-16](#lab-16)

### 2.6 Termination of a locked VM (PR #109)

- [x] **K1** — Lock a test VM (`qm set <vmid> --lock backup` by the administrator on the node),
  terminate it from the panel → the task fails with the message naming `qm unlock <vmid>`;
  nothing deleted; after `qm unlock` a retry terminates it. Verified 2026-12-16 (PVE 9.3.1).
  - **VERIFIED** — Backup-lock refusal and successful retry after unlocking. [PR
    #109](https://github.com/proxmotion-devs/proxmotion/pull/109) defines the expected refusal.
    [lab-16](#lab-16)
- [x] **K2** — Same with `lock: clone` left by a stopped template copy → message names both
  `qm unlock` and `qm destroy`. 2026-12-16 (PVE 9.3.1): the terminate failed naming only `qm unlock`; `qm destroy` is named only by the template copy's own error. After `qm unlock` a retry terminated the server.
  - **PARTIALLY_VERIFIED** — Termination of a VM with `lock: clone` names `qm unlock`, and a
    retry after the unlock deletes it (2026-12-16 and 2026-12-17). The destroy hint belongs to the
    template copy's own error; naming `qm destroy` for a server's VM is not wanted, since the panel
    deletes the VM itself after the unlock. [lab-16](#lab-16) [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-30, 1.1.0-rc.3, PVE 9.3.1: a termination of a server whose VM was locked by a clone
    named `qm unlock`; after the unlock a retry deleted the VM and released its address.

### 2.6a Data-safety guards (after 0.1.9-rc.2)

- [x] **K3** — Move a server's disks LVM-thin → ZFS while it runs (old cloud-init copy kept),
  restart it from Proxmox's UI, move back to LVM-thin, then restart through the panel → the
  live cloud-init drive stays; the old copy is forgotten, not deleted. Verified 2026-12-16 (PVE 9.3.1) after a fix: a restart from Proxmox's UI was not seen, so the old copy still counted as in use and the move back failed on `ide2`; old copies now record the QEMU pid they were left by (PR #140).
  - **VERIFIED** — The out-of-panel restart and return move passed after [PR
    #140](https://github.com/proxmotion-devs/proxmotion/pull/140). [lab-16](#lab-16)
- [x] **K4** — Write `Managed by Proxmotion. Server <another server's uuid>` into a test VM's
  notes, then reinstall and terminate it from the panel → both refused (*was not created by
  Proxmotion for this server*), the VM neither stopped nor deleted. Verified 2026-12-16 (PVE 9.3.1): reinstall and terminate both refused, the VM untouched; the server went to *error* and *Retry* brought it back.
  - **VERIFIED** — Both writes refused a guest carrying another server's UUID, with the guest untouched.
    [lab-16](#lab-16)
- [x] **K5** — Move a server's disks while it runs (an old cloud-init copy kept), then move the
  server to another node or cluster → `servers.stale_volumes` is empty after the move, and
  nothing is deleted on the new node at its next restart. Same after a reinstall. 2026-12-16 (PVE 9.3.1): after a move to another node `stale_volumes` was empty and a restart there deleted nothing; cloud-init done. The old copy on the source node was left (destroyed by hand). After a reinstall not tried. Finding: a server move with disks on two storage types (after a partial disk move) passed the panel's check, which looks at the boot disk only; Proxmox aborted it cleanly (*cannot migrate from storage type 'zfspool' to 'lvmthin'*).
  - **PARTIALLY_VERIFIED** — 2026-12-16 intra-cluster part passed. 2026-12-17: four live moves of
    c1b (cephvm→LVM-thin→dir→LVM-thin→dir) left no stale copy (Proxmox deleted each), so the
    reinstall-with-stale case could not be set up [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: a server reinstalled while an old
    cloud-init copy was still in use came back with `stale_volumes` empty and no volume left on the
    old storage.
- [x] **K6** — A server with a second data disk (`scsi1`) on a storage Proxmox refuses it for:
  move its disks → the move fails after the boot disk moved; the server page names the boot
  disk's new storage (`storage_id`). 2026-12-16 (PVE 9.3.1): not reproduced. A passed-through `scsi1` (`/dev/loop0`) is skipped by design (`MoveDiskPipeline::volumes()`): the move succeeded with the boot disk and cloud-init drive on the new storage. A volume Proxmox refuses was not found on the lab (`zfs-test` is sparse).
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: c1c (stopped, cephvm scsi0 20G + scsi1 15G) moved to 127
    local; once scsi0 landed, 'images' was removed from local's content: task failed 'storage local
    does not support vm images', servers.storage = local (boot disk's new storage), scsi1/ide2 left
    on cephvm; content restored, retry moved the rest, nothing left on cephvm [lab-17](#lab-17)
- [x] **K7** — Take a snapshot of an adopted VM in Proxmox's UI (not through the panel), then
  move its disks → refused at once (*The VM has snapshots on Proxmox*), no disk moved. Verified 2026-12-16 (PVE 9.3.1): refused when the task ran (not before it was queued), no disk moved.
  - **VERIFIED** — Proxmox-side snapshot prevented any disk move when the queued task executed.
    [lab-16](#lab-16)
- [x] **K8** — A disk move of a large disk with a low bandwidth limit: *Mark as failed* while it
  copies → refused with *The panel is stopping the move*, the `qmmove` task ends *interrupted*,
  the VM keeps using its old disk; marked failed a few minutes later. Same at the 6-hour deadline
  (lower it for the test): the stopped move leaves no volume on the target. Verified 2026-12-16 (PVE 9.3.1) on Ceph RBD with the datacenter `bwlimit: move=2048` and the deadline passed: *Mark as failed* was refused while the copy ran, `qmmove` ended *interrupted by signal*, the target RBD volume was removed, the VM kept its old disk and the task failed.
  - **VERIFIED** — Manual marking was refused during the copy; deadline handling stopped it, preserved the old
    disk and cleaned the target. [lab-16](#lab-16)
- [x] **K9** — *Retired 2026-12-21: the panel no longer has Add to pool ([ADR 0071](../adr/0071-pool-only-visibility.md)).* Was: *Add to pool* for a VM that is in another pool → reported failed
  (*already a pool member*), no `vm.added_to_pool` entry, the VM stays in its pool. 2026-12-16 (PVE 9.3.1): with the pool-limited token Proxmox refused it first with `403 … (/vms/199, Permissions.Modify|VM.Allocate)`, shown under the VM, which stayed in its pool; *already a pool member* cannot be reached with that token.
  - **BLOCKED** — pool-limited token is refused by Proxmox (Permissions.Modify/VM.Allocate) before
    the 'already a pool member' check (T14, 2026-12-16); needs a token with VM.Allocate on the VM
    [lab-17](#lab-17)
- [ ] **K10** — Move a running server's disks LVM-thin → `dir`, then back to LVM-thin, then once
  more to `dir` → the cloud-init drive left on `dir` by the first move (`<vmid>/vm-<vmid>-cloudinit.qcow2`)
  is found and deleted before the third move; nothing of another VM is touched. Run on 2026-12-16 (PVE 9.3.1): zfs → `dir` → zfs → `dir` with restarts from Proxmox passed. Proxmox itself deletes a `dir` copy in use (`delete=1`), so none became stale; LVM copies are sometimes deleted by Proxmox, sometimes left in use.
  - **PARTIALLY_VERIFIED** — 2026-12-17 PVE 9.3.1, pool-limited token, c1b running: LVM-thin→dir ok
    (old LVM cloud-init copy kept in stale_volumes); dir→LVM-thin failed on ide2 with the clear
    'restart then retry' message (stale copy still open); panel reboot deleted it, retry ok, Proxmox
    deleted the dir copy itself; LVM-thin→dir again ok, nothing stale, no other VM touched. A stale
    dir qcow2 copy never arose, so that branch is still unexercised [lab-17](#lab-17)
- [x] **K11** — Unsuspend a server suspended with *Shutdown* after a disk move left an old
  cloud-init copy → the copy is deleted once the VM started. Verified 2026-12-16 (PVE 9.3.1).
  - **VERIFIED** — Unsuspend after a shutdown cleared the stale copy. [lab-16](#lab-16)
- [x] **K12** — Dashboard storage card with two nodes each holding an empty `local-lvm` of the
  same size → both counted (total twice the size), each node shows its own. Verified 2026-12-16 (PVE 9.3.1): each node's local storages counted, 2.1 TiB in all.
  - **VERIFIED** — Same-named local storage counted per node. [lab-16](#lab-16)

### 2.6b VM ownership guards (0.1.9-rc.4)

Every task (except create, reinstall, terminate, adopt and backup deletion, which have their own
checks), the console, the app pollers and log reads, SSH key reads, the disk space card and the
OS release check first read the VM under the server's VMID and refuse one that is not the
server's (`App\Provisioning\VmOwnership`): a template, a VM whose notes name another server, or
(first run of a task only) a VM with another MAC address whose notes and name do not name the
server.

- [x] **K13** — Replace a test server's VM by hand in Proxmox (delete it, create another VM with
  the same VMID, a new MAC and another name) → *Stop*, *Reboot*, *Apply again*, a snapshot, a
  backup, a restore, *Change resources*, the console, *Read from the server* and terminate are
  all refused (*was not created by Proxmotion for this server*); the VM is untouched. 2026-12-16 (PVE 9.3.1): see K28 (same name); *Apply again*, a restore and *Read from the server* not tried.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: VM 103 replaced on 128 (name foreign-k13, new MAC, no
    notes): start/stop/reboot/snapshot/backup/restore/change resources/apply again/terminate tasks
    failed 'not created by Proxmotion'; console and Read from the server refused; foreign VM
    untouched [lab-17](#lab-17)
- [x] **K14** — A server adopted before 0.1.9-rc.4 (no Proxmotion notes): power, snapshot,
  console and app install still work (its MAC address matches).
  - **PARTIALLY_VERIFIED** — 2026-12-17 PVE 9.3.1: notes-less VM 105 adopted: start, snapshot,
    console, stop worked on main (MAC match); app install not tried (blank VM, no guest OS). Adopted
    VM with notes of a terminated server: refused on main, works with PR #165 [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: an adopted server is offered no apps while
    the panel does not know its operating system, and says so. That is by design, so the app part
    of this check does not apply.
- [x] **K15** — A server moved to another location (new MAC written by the move): later
  operations still work; a restore of a backup taken before the move still works.
  - **PARTIALLY_VERIFIED** — 2026-12-17 PVE 9.3.1: c1b backed up on 128 (pmx-test, loc Test), moved
    running to location Test B (pmx-solo, offline copy, new address .134, MAC kept: same bridge,
    pool without per-IP MAC, so the 'new MAC' branch is not exercised);
    stop/start/snapshot/console/key read worked; pre-move backup refused 'on another cluster than
    the server'; moved back to Test (new address .119) and the pre-move backup restored: guest has
    only .119, IP set .119 + link-local, every check from inside passed. Lab set-up undone (pool
    test-b-v4 deleted, solo back to Test) [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: moved to a location whose address has its
    own MAC address: the new MAC was written to the VM. Restart, snapshot, deletion of it and
    password reset worked, the earlier backup was refused there, and after the move back it was
    restored.
- [x] **K16** — Create a server, and before its clone starts create a VM with its VMID on the
  other node of the cluster → the create fails at the clone with nothing deleted; the other VM is
  untouched.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: worker stopped, c1e queued with VMID 103 on 127; foreign VM
    103 created on 128 in the pool; worker started: create failed at clone 'not created by
    Proxmotion', nothing created on 127, foreign VM untouched [lab-17](#lab-17)
- [x] **K17** — A move to another cluster whose target VMID is taken on the target cluster
  during the source's shutdown → the move fails before `remote_migrate` with *VMID … is no
  longer free on the target cluster*.
  - **PARTIALLY_VERIFIED** — 2026-12-17 PVE 9.3.1: worker stopped, cross-cluster move of running c1b
    (128 dir → 130 local) reserved target VMID 101; foreign VM 101 created on 130; worker started:
    move failed 'VMID 101 is no longer free on the target cluster' before remote_migrate, source
    running and unlocked, foreign VM untouched, no settling. The window during a shutdown
    (offline/cross-location) not reproduced [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: a VM was created with the target VMID
    while the source shut down. The copy was refused before it started and the foreign VM was
    untouched. Finding, fixed: the source stayed off (#449).
- [x] **K18** — Restore a backup over a server whose VM was deleted by hand while another VM now
  holds its VMID on another node → refused; nothing restored over the other VM.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: server VM 103 deleted on 128, foreign VM 103 created on 129
    in the pool: restore_backup failed 'not created by Proxmotion', nothing restored, foreign VM
    untouched [lab-17](#lab-17)
- [x] **K19** — Incoming move token with `Pool.Allocate` but without `Pool.Audit` → the
  permission check of the target cluster names `Pool.Audit` as missing; with both, *Finish the
  move* of a move whose VM is already in the pool succeeds.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: pmx-solo's incoming role without Pool.Audit → checkIncoming
    names Pool.Audit missing on /pool/proxmotion-test (only that); a move into solo still worked
    without it. With both: c1c moved 130→127 with the panel role missing VM.Config.Network so it
    failed after adopt (VM already in pool); privileges restored, Finish the move re-ran adopt
    ('Resource pool proxmotion-test.') and firewall and succeeded [lab-17](#lab-17)
- [x] **K20** — Two disk moves queued at once to one shared storage (Ceph or NFS) from two
  nodes → the second is refused when both together do not fit.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: worker stopped; c1c (127, 20G+15G) move to shared cephvm
    (54.5 GiB free) queued; vm-105 (128, 1G+30G, fits alone) then refused 'too little free room';
    c1c's move then ran [lab-17](#lab-17)
- [x] **K21** — Adopt a VM whose notes say `Managed by Proxmotion. Server <uuid>` of a server
  that still exists → refused; once that server is terminated, adopting it works.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: VM 104 in the pool with notes naming live server c1a:
    listed as candidate but adopt refused 'made by Proxmotion for another server'; c1a terminated,
    then adopt succeeded, VM untouched (notes kept) [lab-17](#lab-17)
- [x] **K22** — A template copy whose VMID was taken on the cluster before its clone → the copy
  fails, nothing is deleted.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: worker stopped, copy of 9001 to 128 local-lvm queued with
    VMID 9002; foreign VM 9002 created on 129; worker started: copy failed at clone 'VMID 9002 is no
    longer free on the cluster', nothing created, foreign VM untouched. (An unreferenced LV
    vm-9002-disk-0 on 127 dates from 2026-12-16, not this run.) [lab-17](#lab-17)

### 2.6c Outage retries, settling moves and clone notes (0.1.9-rc.5)

- [x] **K23** — Block Proxmox API traffic for ~20 s during a running server move (`migrate`
  stage) → the staged task retries after 15 s and finishes once Proxmox is reachable again;
  target VMID and addresses stay reserved throughout. Verified 2026-12-16 (PVE 9.3.1): the run during the block waited 23 s, the move finished.
  - **VERIFIED** — Running server move resumed after a brief API outage, with reservations retained.
    [lab-16](#lab-16)
- [x] **K24** — Block Proxmox API traffic for ~20 s during a running disk move (`move_disk`
  stage) → the staged task retries and finishes; `servers.storage_id` points to the target
  storage. Verified 2026-12-16 (PVE 9.3.1).
  - **VERIFIED** — Running disk move resumed after a brief API outage and retained the target storage
    assignment. [lab-16](#lab-16)
- [ ] **K25** — Force a permanent failure during a multi-disk `move_disk` after the boot disk
  moved → `servers.storage_id` is updated to the boot disk's new storage.
  - **DUPLICATE** — Same permanent secondary managed-disk failure and boot-storage invariant as K6.
    [lab-16](#lab-16)
- [x] **K26** — Fail a move task while Proxmox is still copying (`migrate` stage with UPID) →
  `server_moves.settling_at` is set, new tasks on the server are refused, target VMID and
  addresses stay held until `StopMoveMigration` confirms the outcome (`migrated_at` set for
  *Finish the move* if Proxmox finished, or released once stopped). Verified 2026-12-16 (PVE 9.3.1): a live move slowed to 10 MiB/s, failed during its copy; reboots refused while settling; `StopMoveMigration` stopped the migration within 5 s and nothing was left on the target; later tasks ran.
  - **VERIFIED** — Known-UPID stop path verified, including refusal of new work during settlement and no copy
    left at the target. [lab-16](#lab-16)
- [x] **K27** — Create and reinstall a server on PVE 9 with a pool-limited token (`VM.Clone` +
  `VM.Allocate`, no extra `VM.Config.*` on clone) → the clone carries `Managed by Proxmotion.
  Server <uuid>` in its notes immediately after cloning, before `configure` runs. Verified 2026-12-16 (PVE 9.3.1).
  - **VERIFIED** — Ownership notes present at clone time for create and reinstall with pool-limited
    privileges. [lab-16](#lab-16)
- [x] **K28** — Replace a test server's VM by hand in Proxmox with a VM that has the **same
  name** (`vmName`), a new MAC address and no Proxmotion notes → stop, power, configure,
  reinstall, rebuild and terminate are all refused; the foreign VM is untouched. Run on 2026-12-16 (PVE 9.3.1): stop, reboot, password reset, snapshot, backup, change resources, console, reinstall and terminate refused; the foreign VM untouched. *Rebuild from scratch* not tried.
  - **PARTIALLY_VERIFIED** — 2026-12-16 run + 2026-12-17: Rebuild from scratch over a foreign VM
    (different name, c1e) refused, foreign VM untouched; configure on same-name VM still not shown
    [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: a VM with the same name, a new MAC address
    and no notes: change resources, stop, apply addresses again and terminate were refused. Its
    configuration was unchanged and it kept running.

### 2.6d Continuation ownership, multi-disk moves, backup cancellation and host pinning (0.1.10-beta.4)

- [x] **K29** — Move a multi-disk VM (`scsi0` 40 GiB + `scsi1` 80 GiB) to a storage with
  50 GiB free → refused before queuing; with 150 GiB free → both disks move, ISO CD-ROMs
  whose filename contains `cloudinit` stay untouched.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1, scaled to the lab: c1b scsi0 20G + scsi1 60G to cephvm
    (55.6 GiB free) refused before queuing; with scsi1 30G both disks and the cloud-init drive moved
    live to cephvm; ISO local:iso/tools-cloudinit-k29.iso on ide0 untouched [lab-17](#lab-17)
- [x] **K30** — Cancel a running backup while `vzdump` is starting and block the first status
  poll → `StopProxmoxTask` stops `vzdump` and deletes any untracked archive.
  - **PARTIALLY_VERIFIED** — 2026-12-17 PVE 9.3.1: backup of running c1b to 128 local cancelled
    while vzdump was being started (stage backup, UPID not yet known): once known it was stopped,
    vzdump 'interrupted by signal', no archive (only the .log), no VM lock, no backup row. Blocking
    the first status poll not reproduced [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: cancelled while Proxmox could not be
    reached. `vzdump` ended OK in the meantime, and its archive was deleted once Proxmox answered
    again.
- [x] **K31** — Send `POST /forgot-password` with a forged `Host` header against a native
  HTTPS install → nginx closes the connection (`444`), and behind a proxy Laravel pins reset
  links to `APP_URL`, returns a uniform response for unknown emails, and throttles after
  5 requests/minute per IP.
  - **VERIFIED** — native 1.0.3 behind Caddy TLS: reset links always APP_URL host (forged
    Host/X-Forwarded-Host 0 hits, proxy and direct :80); unknown e-mail same answer; 429 per address
    after 5, per-user wait. Finding: empty MAIL_FROM_ADDRESS from installer gave 500 for known admin
    (enumeration) -> PR #177, verified on nw3 [lab-17](#lab-17)
- [x] **K32** — Run two `usage:collect` processes concurrently against a live cluster →
  traffic deltas are counted once and daily usage rollups weight partial-null hours by valid
  observation counts.
  - **PARTIALLY_VERIFIED** — 2026-12-17 PVE 9.3.1: two usage:collect run at once on MariaDB: both
    reported 'sampled 2 servers', c1b got one sample (22→23) and in_bytes rose by exactly the net_in
    counter delta (409759) — counted once. Weighted partial-null rollups not checked
    [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7: every daily figure of the development database
    compared with its hours weighted by their valid measurements: 2,286 figures, 1,472 of them with
    partly measured hours, no difference.

### 2.7 Cluster page template copies heading

- [x] **C1** — Cluster page with a template copy running, one failed and one done → heading
  and columns (source, nodes, storage, state, error) readable; the failed one shows its error. Verified 2026-12-16 (PVE 9.3.1): one copy running (*Cloning on the source node*, then *Moving to the target node*), one failed with its full error (*Proxmox left VM … locked …: delete it there with qm unlock … and qm destroy …*) and one done (*Copied*), with template, source node, target node and storage readable.
  - **VERIFIED** — Running, failed and copied rows displayed the required fields and error. [lab-16](#lab-16)

### 2.8 Features of 1.0.0 and 1.0.1

- [x] **R1** — VMID reuse (1.0.1): a VM made by hand with a VMID seven terminated servers had
  used is adopted as a new server; the old records keep their VMID, billing ids and tasks; a
  cross-cluster move keeps its VMID where the target cluster has only terminated servers with
  it; a second live server with the same cluster and VMID is refused by the unique index
  (`servers_cluster_id_live_vmid_unique`). Verified 2026-12-16 (PVE 9.3.1).
  - **VERIFIED** — VMID reuse, history, cross-cluster reuse and the live uniqueness check recorded.
    [lab-16](#lab-16)
- [x] **R2** — API idempotency (1.0.0): the same `Idempotency-Key` and body sent twice to
  `POST /servers/{id}/rdns` answers the same result and writes one audit entry; the same key
  with another body is refused (*already used for a different request*). Verified 2026-12-16.
  - **VERIFIED** — Same payload replay and changed payload refusal recorded with one audit entry; the API
    assertion does not depend on a Proxmox response. [lab-16](#lab-16)
- [x] **R3** — Console keyboard and clipboard (1.0.0): the customer console's paste panel lists
  the six layouts; text with letters the chosen layout lacks is refused before any key is sent;
  `root` typed into the login prompt with *English (US)*. 2026-12-16 (PVE 9.3.1); the Unicode
  clipboard (needs VNC clipboard in Proxmox and the guest's clipboard tools) and the Turkish,
  German and French layouts against a guest set to them not tried.
  - **VERIFIED** — 2026-12-18 PVE 9.3.1: Pterodactyl 1.0.3 recipe on Debian 13 (installed later,
    post). Wings 1.13.6 with Docker on a Debian 12 server (template from deploy/proxmox) and an
    Ubuntu 26.04.1 server (new template built with prepare-images.sh + build-templates.sh, CPU
    x86-64-v2-AES, created in 96 s): config from p:node:configuration, both fetched the server list
    from the panel (total_configs=0), and the panel's node token got 200 from /api/system on each
    (kernel 6.1 / 7.0), a wrong token 403. [lab-17](#lab-17)
- [x] **R4** — Themes (1.0.0): the Themes page lists Default (active) and Harbor; a Harbor
  build missing from the installation is reported and its *Activate* disabled. 2026-12-16;
  activating a built Harbor not tried.
  - **VERIFIED** — 2026-12-17: PANEL_THEME=harbor build in the dev container; Activate (confirm)
    switched every page to Harbor's top-nav layout; Default activated again afterwards
    [lab-17](#lab-17)

## 3. Regression after a lab reinstall

From [remaining-verification.md §4.0](remaining-verification.md#40-regression-on-the-reinstalled-lab-018-rc7).
Follow the handoff order. This group requires evidence from the reinstalled lab.

- [x] **G1** — Add the cluster and node D with pool-limited tokens; once without `Pool.Audit`
  and once without `Datastore.Audit` on `/storage` → the permission check names exactly the
  missing privilege; with the right token nothing missing or excess; nodes, storages,
  bridges, templates, storage health synced.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1 cluster: permission check with a temporary token
    g1test@pve!g1 (privsep 0) on an unsaved copy of the cluster: without Pool.Audit on the pool →
    missing exactly [Pool.Audit]; with only Datastore.AllocateSpace on /storage → missing exactly
    [Datastore.Audit]; the right ACLs → nothing missing or excess; PVEVMUser added on /vms → excess
    [VM.PowerMgmt] (only VM.Allocate/PowerMgmt/Config.Disk are flagged there, by design). User, role
    and token deleted. Sync of nodes, storages, bridges, templates and storage health runs every 5
    min on both clusters (G1 sync part seen throughout 2026-12-16/17). [lab-17](#lab-17)
- [ ] **G2** — Templates: `build-templates.sh` (Debian 12/13, Ubuntu 22.04/24.04/26.04,
  AlmaLinux 8/9, Rocky 9), Windows Server 2022, FreeBSD 14/15; *Copy to a node* of one
  template; a copy to a storage of another type refused before cloning; a copy whose clone
  fails deletes only its clone.
  - 2026-12-30, 1.1.0-rc.4, PVE 9.3.1. `build-templates.sh` imported ten checksum-verified
    upstream cloud images on local LVM-thin. Debian 12 and 13, Ubuntu 22.04, 24.04 and 26.04,
    AlmaLinux 8 and 9, Rocky 9 and FreeBSD 14.4 and 15.1 all had a base disk, a cloud-init
    drive and the template flag. Removed the ten trial templates after inspection. This covered
    import only. Guest customization, boot and Windows Server 2022 were outside this run.
    Against a live Ubuntu template and an available ZFS pool on another node, the initial
    eligibility check passed and TemplateCopier's storage check rejected LVM-thin to ZFS.
    Called the checks directly with read-only access. No clone was requested.
  - **PARTIALLY_VERIFIED** — 2026-12-17 PVE 9.3.1 cluster: Copy to a node of tpl-ubuntu-24.04 (9001,
    LVM-thin) to node B local-lvm succeeded (VM 9002 template, base-9002-disk-1); copy to the shared
    cephvm refused before cloning (needs no copy); a copy to node C whose migration was stopped
    (pvesh delete of the qmigrate task) failed with 'migration aborted', its clone VM 101 deleted,
    the source 9001 kept, nothing left on node C. FreeBSD 14.4 template built by hand from the
    official image (G3). Still open: build-templates.sh for the full set, a refusal by storage type
    (no second available type on the lab: zfs-test is unavailable). [lab-17](#lab-17)
  - 2026-12-30, 1.1.0-rc.3, PVE 9.3.1: a copy to the other node's LVM-thin storage took 74 s, a copy from LVM-thin to
    ZFS was refused before anything was cloned, and a copy whose clone failed (its template named a disk that no longer
    exists) ended with Proxmox's reason after 14 s, its own clone deleted and the template untouched. Still open:
    `build-templates.sh` for the full set.
- [x] **G3** — Create, reinstall and *Rebuild from scratch* one server of each family (Debian,
  Ubuntu, AlmaLinux, Windows, FreeBSD), full and linked clone → *Active* after cloud-init /
  Windows setup; all checks from inside pass. 2026-12-16 (PVE 9.3.1): Debian 12/13 and Ubuntu 22.04/24.04 created with every check passed, a reinstall as a linked clone (LVM-thin `base-9000-disk-0`) and a reinstall onto another OS; AlmaLinux, Windows, FreeBSD and *Rebuild from scratch* not tried. 2026-12-16 (PVE 9.3.1), later: AlmaLinux 9.9 (SELinux enforcing, template made with `virt-customize` and `build-templates.sh`) created with every check passed, reinstalled as a linked clone, and *Rebuild from scratch* from the server page (hostname typed) after a create forced to fail at `wait_agent` passed. Windows and FreeBSD not tried.
  - **PARTIALLY_VERIFIED** — 2026-12-17 PVE 9.3.1, FreeBSD 14.4 from the official BASIC-CLOUDINIT
    image (local pkg mirror): create as linked clone 107 s; reinstall linked (lvs origin
    base-9010-disk-0) 111 s; reinstall full clone (no origin) 129 s; Rebuild from scratch from error
    succeeded; all active, the fixed verifier script passes every check (panel's own run skipped by
    N-F7 → proxmotion#168). Debian/Ubuntu/AlmaLinux passed 2026-12-16. Only Windows left (Windows
    tests last). [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-24, 1.0.9-beta.1, PVE 9.3.1, Windows Server 2022, linked clones of a
    template without Sysprep: created in about 2 minutes, reinstalled, and rebuilt from scratch after a
    creation that failed half way; each *Active* only after Cloudbase-Init's restart. The full clone
    passed on 2026-12-10. Findings: a template whose card was left disconnected (`link_down=1`) gave
    servers without a network; fixed, and tried with Ubuntu 24.04 and Windows servers created from such
    templates and with a rebuild after a creation that failed before its configuration. One reinstall
    kept the template's `WIN-…` name, as Windows restarted by itself during Cloudbase-Init's first run.
    The lab's copy of the template caused it: its machine type had been changed for the nested lab. The
    maintainer's unchanged template had no pending update or restart, and Cloudbase-Init's own restart
    was the only one of its first boot.
- [x] **G4** — Power: start, shutdown (and a guest ignoring it), stop, reboot; suspend in
  *Shutdown* and *Pause*; unsuspend → states match Proxmox; shutdown timeout honoured. 2026-12-16 (PVE 9.3.1): start, stop, shutdown and reboot; a reboot right after a start (guest ignoring it) now stops and starts the VM after the shutdown timeout. Suspensions not tried.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: pause → qmpstatus paused, unsuspend kept uptime; shutdown
    mode stopped, unsuspend started; setting left at shutdown [lab-17](#lab-17)
- [x] **G5** — Root password, hostname, disk grow, *Edit IP addresses*, primary change, *Apply
  again*, SSH keys (Linux and Windows) → applied inside, kept across a restart. 2026-12-16 (PVE 9.3.1, Ubuntu 24.04): root password, hostname, disk grow, cores, SSH keys and a primary change from the pool applied and kept across a restart; Windows not tried. *Edit IP addresses* (2026-12-16, Debian 13): a specific address added, the primary changed to it and the old one removed; source address, IP set and `ipconfig0` as expected and kept across a restart. Finding: adding an address while the node's drift was not accepted failed with a clear error, but the IP set had already been written; *Apply again* after accepting applied it.
  - **PARTIALLY_VERIFIED** — Linux edits and reapply passed with the recorded drift finding. The Windows
    regression remains open. [lab-16](#lab-16)
  - **VERIFIED** — 2026-12-24, 1.0.9-beta.1, PVE 9.3.1, Windows Server 2022: root password, hostname
    with a restart, disk 50 → 60 GiB without one, an address added and removed, a primary swap and
    *Apply again*; kept across a restart. Findings, fixed: *Apply again* succeeded without bringing
    back a primary address deleted inside Windows; on a server with two cards the old primary stayed
    the source of outgoing traffic after a swap. `Find-NetRoute` still names the old address there,
    while connections leave from the new one.
- [x] **G6** — Two operations on one server at once (API in parallel) → one runs, the other
  `409`. Verified 2026-12-16 (PVE 9.3.1).
  - **VERIFIED** — Concurrent API operations produced one task and one conflict. [lab-16](#lab-16)
- [x] **G7** — Firewall *drop* with rules and a rule set, isolation, anti-spoofing from a
  neighbour → as verified before. 2026-12-16 (PVE 9.3.1): *drop* with rules (22, 8081 from one source, icmp) and isolation as before; rule sets and anti-spoofing not tried.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: rule set g7-web (drop; 22, 8080 from c1c only, icmp)
    replace on c1b → from c1c 22/8080 open, 8081/9090 closed, ping ok; from node 8080 closed.
    g7-extra append → 9090 open, policy stayed drop. Anti-spoofing from neighbour c1c (scapy): own
    ARP request and own TCP SYN arrived; ARP replies for gateway and another address, spoofed source
    IP, spoofed source MAC, DHCP offer and RA all dropped. Cleaned up. [lab-17](#lab-17)
- [x] **G8** — Admin console and customer console link over HTTP and through a TLS proxy →
  link works once; `Cache-Control: no-store, private`; link absent from nginx's access log. 2026-12-16 (PVE 9.3.1): over HTTP the customer link answered 302 with `Cache-Control: no-store, private`, a second use showed *already been used or has expired*, and nginx's access log held no `/console/` line; the admin console showed the guest's login. Through a TLS proxy not tried.
  - **PARTIALLY_VERIFIED** — 2026-12-16: over HTTP single-use link, Cache-Control no-store/private,
    no /console/ line in nginx log, admin console OK. TLS-proxy repeat deferred 2026-12-17: the dev
    stack has no TRUSTED_PROXIES and recreating its app container needs the stack's
    CONSOLE_PROXY_SECRET; TLS path itself verified 2026-12-09/11 (lab-09). [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7: behind an nginx with TLS: the customer link works
    once, a second use says so, `Cache-Control: no-store, private`. The admin console relayed
    Proxmox's greeting on a native install behind that proxy. A foreign origin got 403 and a used
    ticket 401.
- [x] **G9** — Snapshots take/rollback/delete; backups manual, scheduled, restore, delete;
  cancel a running backup → cancelled backup *failed* once, no lock, no stray archive. 2026-12-16 (PVE 9.3.1): snapshots and manual backups taken, restored and deleted, a running backup cancelled without a lock or stray archive; scheduled backups not tried.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: c1b daily schedule, 2 slots, window set to the current
    minutes: backups:schedule queued scheduled backup #9 (local on 128); in the next window
    scheduled #10 ran and its prune step deleted #9 ('Older scheduled backups deleted: 1.'), manual
    #8 kept, storage held only #8 and #10's archives; with slots=1 and one manual backup the
    schedule is blocked (manual slots full). Snapshots, manual backup/restore and cancel already
    repeated 2026-12-16. Settings restored (window 01:00-06:00, schedule none, slots 3).
    [lab-17](#lab-17)
- [x] **G10** — Move a running server to another node; a second move during the first →
  first succeeds, second refused. Verified 2026-12-16 (PVE 9.3.1).
  - **VERIFIED** — First live move succeeded and the overlapping move was refused. [lab-16](#lab-16)
- [x] **G11** — Apps on Linux (install post and with the order, action, upgrade, uninstall,
  retry, cancel); IIS or Chocolatey on Windows with a user-owned `C:\ProgramData\Proxmotion`
  and a junction in place of `apps` → as before; folders end owned by SYSTEM. 2026-12-16 (PVE 9.3.1, Debian 13): WireGuard 1.3.1 ordered with the server, `add_client` run and its tunnel used from another server, marked *removed* by a reinstall; upgrade, uninstall, retry, cancel and Windows not tried.
  - **PARTIALLY_VERIFIED** — 2026-12-17 PVE 9.3.1, Debian 13 c1b, Linux part PASS: Docker 1.3.1
    installed later (post), upgraded to a local 1.3.2 (upgrade.from widened; marker container kept,
    docker active); Node.js 1.0.1 cancelled while apt ran (installer unit and apt gone, dpkg --audit
    clean), retry installed it (node v24.24.0), uninstall removed it. Uninstall cancelled after the
    script had already finished in the guest → panel uninstall_failed while Docker was gone (N-F5 →
    proxmotion#167, lab-verified); uninstall again failed 'Unable to locate package
    docker-compose-plugin' (recipe not idempotent: F6 → proxmotion-recipes#3, verified with the
    fixed script packed as local 1.3.3: cancel mid-purge, second uninstall succeeded, removed, no
    package or repo left). Order-time install and action passed 2026-12-16. Windows part
    (IIS/Chocolatey with user-owned ProgramData and junction) with the Windows tests.
    [lab-17](#lab-17)
  - **PARTIALLY_VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: apps on Linux with the order,
    later and with a reinstall: Node.js, Docker (a late cancel kept as a success, uninstall),
    WireGuard with its actions, WordPress. The Windows part stays deferred.
  - **VERIFIED** — 2026-12-24, 1.0.9-beta.1, PVE 9.3.1, Windows Server 2022: Chocolatey installed over a
    `C:\ProgramData\Proxmotion` another user owned, with a junction in place of `apps`: a real folder
    replaced the junction, nothing was written to its target, and everything in it belongs to SYSTEM
    without the user's entries. A failed installation (no DNS) succeeded with *Retry*.
- [x] **G12** — Traffic quota with *suspend*, usage limit with *stop*, a suspension that fails
  once → configured actions; a failed one leaves the server *active* without a cause.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: c1b quota 1 MB, traffic_action suspend, VM locked by hand
    (qm set --lock backup): suspend task failed 'VM is locked (backup)', server stayed active with
    no cause, the next collection did not retry the acted violation. Unlocked, new violation →
    suspended with cause traffic, VM stopped; quota removed → panel unsuspended it (unsuspend task,
    VM running). Usage limit memory 1% over 15 min with stop: c1c (82.1%) shut down by the panel,
    status stays active; exempt c1b only recorded. Note: reason text shows '6.7 GB of 0 GB' for a 1
    MB quota (one-decimal GB rounding, cosmetic). Settings restored. [lab-17](#lab-17)
- [x] **G13** — Drift: cores changed by hand, VM migrated by hand, VM deleted by hand →
  reported, never repaired. 2026-12-16 (PVE 9.3.1): cores changed by hand reported as `resource_mismatch` (only once applied: a pending change is not reported); migrate and delete by hand not tried.
  - **VERIFIED** — 2026-12-17: qm migrate by hand → node_mismatch, qm destroy by hand → missing_vm,
    nothing repaired; c1b isolation_sets_differ was a lab artifact (firewall written while solo was
    in location 2), fixed by Apply again [lab-17](#lab-17)
- [x] **G14** — rDNS through PowerDNS, webhooks to a receiver, a test email → as before.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1 (reinstalled lab): PTR of a lab address set through the
    panel's ReverseDns into PowerDNS Auth 4.9 (pdnsutil showed it) and removed again; webhook ping
    delivered, receiver checked the signature (sig=ok, 200), real server.terminated/task.succeeded
    deliveries 2026-12-16 all 200; the panel's test email delivered to Mailpit ([Proxmotion] Test
    email). [lab-17](#lab-17)
- [x] **G15** — LXC pilot: create, reboot, reinstall, console, terminate. Verified 2026-12-16 (PVE 9.3.1): an unprivileged Debian 13 container created (nesting on), rebooted, its console opened, reinstalled with MAC and address kept, and deleted with its hostname typed, all from the admin UI.
  - **VERIFIED** — LXC create, reboot, console, reinstall and terminate on the reinstalled lab.
    [lab-16](#lab-16)
- [x] **G16** — Native install of the previous release, `sudo proxmotion upgrade` to this one;
  once with MariaDB stopped during the backup → panel 503 during the dump; a failed dump
  reopens the panel and changes nothing.
  - **VERIFIED** — nw3 Debian 13: native 1.0.3 from its published release, then proxmotion upgrade
    --version 1.0.4-beta.2. MariaDB stopped: maintenance 503 during the dump, mariadb-dump 2002,
    'panel is open again; nothing was upgraded', current stays 1.0.3, no partial backup (only the
    unpacked releases/1.0.4-beta.2 dir stays). Then the real upgrade succeeded (see I2)
    [lab-17](#lab-17)

## 4. WHMCS module

*Needs:* a WHMCS licence, WHMCS 8.x on PHP 7.4 and 9.x, the module from `proxmotion-WHMCS`.
This module section is outside the 1.0.3 reconciliation scope.

- [ ] **W1** — Install the module; add a server (panel address, token in the password field);
  *Test Connection* → ok; token masked in the module log.
- [ ] **W1a** — Module settings loaders list packages, locations, OS templates from the panel.
- [ ] **W2** — Generate the configurable options (`app`, extra IPs, RAM, OS, location,
  `snapshots`, `backups`, `extra_*`) → names match what `$params['configoptions']` reads.
- [ ] **W3** — Order and pay as a client → server created; service *Active*; domain =
  hostname; root password on the service (WHMCS's when ≥ 12 characters, otherwise
  Proxmotion's stored through `localAPI('UpdateClientProduct')`).
- [ ] **W3a** — Order without a domain in a location with a hostname template → generated
  name on the service; without a template → `vps<service id>`.
- [ ] **W3b** — Order with an app (configurable option `app`, custom fields `app_<key>`) → app
  installed after the first boot.
- [ ] **W4** — Suspend, unsuspend, terminate from the admin area and from the cron (overdue
  invoice) → panel follows; `suspendreason` passed; termination audited.
- [ ] **W5** — Upgrade (`ChangePackage`) with *Restart after upgrades* on and off → resources
  changed; reboot only when set.
- [ ] **W6** — Client area on the default themes (Six, Twenty-One, Lagom if used): power,
  console redirect, reinstall (with an app), password, rDNS, firewall (policy, add, delete,
  up, down, rule set), snapshots, backups, SSH keys, apps (install, outputs, file download,
  actions, upgrade, cancel, retry), usage charts (day, week, month, year), traffic bar,
  reinstall limits → each works; CSRF `token` accepted; errors readable.
- [ ] **W6a** — Admin service tab fields and custom buttons.
- [ ] **W6b** — `ChangePassword` from the admin area sets the root password.
- [ ] **W7** — Webhooks: access hash = `whsec_…`; provisioned, suspended, unsuspended,
  terminated, failed → `webhook.php` accepts signed events, refuses bad signatures and
  timestamps over 300 s, drops repeats; admin email on termination and failure; `503` when
  the panel is unreachable.
- [ ] **W8** — Paid apps: addon mapped in setting 6; activate, cancel, terminate the addon →
  entitlement granted and revoked; *Buy* shown without one; `hooks.php` loaded.
- [ ] **W9** — `UsageUpdate` from the daily cron → `bwusage`/`bwlimit`/`lastupdate` of the
  services; bandwidth shown; MB as 10⁶ bytes.
- [ ] **W10** — Two WHMCS installations, two billing systems, one panel → each sees only its
  own servers.
- [ ] **W11** — The WHMCS recipe (app) with a real licence key and download address → WHMCS
  installs; ionCube loaded; SystemURL set.

## 5. WISECP module

This module section is outside the 1.0.3 reconciliation scope. Deferred until WISECP is in use (WHMCS first). Verified so far: module listed, server form,
Test Connection, product Module tab.

- [ ] **P1** — Order answers (`requirement_params`): OS template, location, hostname, SSH key,
  root password, `app`, `app_inputs`.
- [ ] **P2** — Add-on values (`addon_params`): `extra_*`, `paid_app` (text value), whether
  `upgrade()` runs when add-ons change.
- [ ] **P3** — create, suspend, unsuspend, cancel, upgrade, change_password.
- [ ] **P4** — Server tools: power, password reset, reinstall, hostname, reverse DNS, console
  `redirect`; dashboard cards and the bandwidth gauge.
- [ ] **P5** — Added tools render (`add_tool`): Apps, Firewall, Snapshots, Backups, SSH keys.
- [ ] **P6** — Webhook route `POST /api/v1/proxmotion/webhook` reaches `api_webhook()`;
  `Services::change_status`; events table.

## 6. Proxmox topology, storage and moves

### 0.1.10-beta.3 regression checks

Use disposable guests in a test lab.

- [x] **TM1** — Interrupt the response to a cross-cluster migration. Check the 30-second delay, both clusters, and the target VMID, IP and capacity holds while the outcome is uncertain. Confirm that a completed copy can be finished exactly once.
  - **PARTIALLY_VERIFIED** — 2026-12-17 PVE 9.3.1: c1c the standalone node→node B with the
    standalone node's 8006 to the cluster blocked. Move 40 (blocked throughout): settled correctly,
    source untouched. Move 41 (unblocked after 24 s): Proxmox started qmigrate late,
    StopMoveMigration stopped it, but settled while node B kept VM 102 inmigrate/lock: migrate
    (root-only cleanup) → PR #170 keeps the hold until the target VMID is free; targetFree() on the
    real cluster false with the leftover, true after the root destroy. PASS once merged.
    [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: the answers of the source node were really
    dropped while it contacted the target. The panel said that the migration may have started and
    held the target. An aborted copy was settled and the server started again on its node. A
    completed copy was offered *Finish the move*, which ran once; a second request was refused.
- [x] **TM2** — Lose a settlement job and restart its worker. Confirm that the ten-minute sweep recovers the job and duplicate deliveries leave settled moves alone. After an hour, test the audited manual release only for a verified stopped migration with no copy. Confirm that cancellation keeps the reservations.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: move 44 (c1c, solo the standalone node -> cluster,
    remote_migrate) cut off by iptables DROP on 8006 both ways failed with 'did not answer while it
    contacted the target … the request may have been received' and settled (settling_at 18:21:52,
    VMID 102 held). While settling a start was refused ('The panel is still finding out whether
    Proxmox moved this server…'). After >1 h, verified VMID 102 absent from the cluster and VM 102
    running unlocked on the standalone node with no migrate process; 'php artisan moves:release
    <uuid>' asked to confirm, released VMID 102 and the held addresses (0 left), cleared
    settling_at, audited server.move_released. Rules removed; a reboot through the panel (task 873)
    then succeeded. [lab-17](#lab-17)
- [x] **TM3** — Compare placement on local and shared storage during queued and running disk copies and unsettled server moves. Verify that the destination is counted once after the boot disk moves.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: NodePlacer freeDiskMib counts queued/running move_disk
    once: shared cephvm 57932->47688 while l8 (10 GiB) queued/running, unchanged after boot disk
    landed (not double-counted), source local-lvm freed; non-shared dir 'local' dropped by 10244 MiB
    on queue and stayed after success. DiskMover checks Proxmox free bytes (37 GiB free on local)
    plus queued moves, so the booked view may go negative by over-commit. Finding: a return move
    onto a storage still holding the running VM's old cloud-init copy copied scsi0 and then failed
    on ide2 (task 868); refused up front by PR #171, verified in lab (refused, then passed after a
    reboot through the panel, task 871). [lab-17](#lab-17)
- [x] **TM4** — Lose a disk move response both before and after the copy completes. Check the active task, boot storage, old cloud-init volume and absence of a second copy. Check administrator recovery after a lost follow-up job.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1 l8 (VM 103, node B): move_disk answer dropped by a Guzzle
    middleware right after the POST (copy cephvm->local-lvm still running, 40 MiB/s bwlimit) and
    again only once Proxmox had finished the copy (local-lvm->cephvm): both tasks succeeded with
    exactly 2 qmmove tasks on Proxmox (scsi0, ide2), no second copy; the first followed the running
    qmmove by UPID, the second took the result from the config. Old cloud-init copy kept and deleted
    by the next reboot through the panel. A deleted continuation (task 867, Redis delayed job
    removed) was republished by tasks:redispatch at 18:36 and succeeded. Regression on 1.0.4-beta.2
    (2026-12-17): with l8's old cloud-init copy still open on local-lvm, a disk move back to
    local-lvm was refused at once ('An old copy of the server's cloud-init drive on local-lvm stays
    in use until the server restarts…'), nothing copied; after a reboot through the panel (task 875,
    stale_volumes cleared) the move (task 876) succeeded with every disk on local-lvm and no copy
    left on local. [lab-17](#lab-17)
- [x] **TM5** — Check a hand-created VM without notes or a network interface, an adopted VM with a matching MAC, and a reinstall clone with the server in its notes. Confirm that the foreign VM remains unchanged.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1 (the standalone node), VmOwnership::assertServer against
    real configs with copies of fb14's record: hand-made VM 120 without notes or NIC → refused;
    adopted record with the MAC of VM 121 → accepted, with another MAC → refused; VM 122 with
    another MAC but notes 'Server <uuid>' (reinstall clone) → accepted; the config digest of every
    VM unchanged. VMs deleted. [lab-17](#lab-17)
- [x] **TM6** — During an LXC reinstall, interrupt connectivity before the stop is sent. Confirm that the retry stops the container and waits for it to be off before rebuilding it.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1 (node C), unprivileged Debian 13 container tm6 (VMID 101):
    the API port 8006 of all three cluster nodes rejected from the panel (iptables) before the
    reinstall task started; for 50 s the task stayed at stage stop and the container kept running
    (no stop sent); after unblocking: one vzstop, then vzdestroy, vzcreate, vzstart; task succeeded,
    every step done, container running. [lab-17](#lab-17)

*Needs:* the four-node lab of [remaining-verification.md §3](remaining-verification.md#3-the-next-test-lab).

- [x] **T1** — Ceph RBD on A–C, *Use for servers*; servers on each node from one template on
  Ceph → clones with `target`, no template copy. Verified 2026-12-16 (PVE 9.3.1): servers on 128 and 129 cloned from template 9100 (Ceph, on 127) with `target`, no template copy.
  - **VERIFIED** — Ceph clones on the other nodes used target without a template copy. [lab-16](#lab-16)
- [x] **T2** — Linked clone on Ceph across nodes → `full=0`, boots. Verified 2026-12-16 (PVE 9.3.1): a reinstall as a linked clone on another node (`base-9100-disk-0@__base__` as parent), booted.
  - **VERIFIED** — Cross-node linked Ceph clone booted with its base parent. [lab-16](#lab-16)
- [x] **T3** — Snapshot, rollback, backup, restore on Ceph and on plain LVM → Ceph works; plain
  LVM refuses snapshots with a reason. Run on 2026-12-16 (PVE 9.3.1): on Ceph a snapshot was taken, rolled back (marker file restored) and deleted, and a backup to `local` restored (marker restored) and deleted; on plain LVM the snapshot was refused (*does not support snapshots*). A disk move Ceph → plain LVM → Ceph needed a restart through the panel in between (the documented stale cloud-init copy).
  - **PARTIALLY_VERIFIED** — Ceph snapshot/rollback/backup/restore and plain-LVM snapshot rejection passed.
    Plain-LVM backup/restore are not recorded. [lab-16](#lab-16)
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1: a Debian 13 server on plain LVM
  backed up to `local` and restored over itself: a file changed after the backup had its old
  content, and the EFI disk and TPM state came back with it; the snapshot was refused with the
  reason.
- [x] **T4** — HA with three nodes: power, suspension, termination, node B powered off → real
  state shown; drift reports the node change; nothing deleted. Verified 2026-12-16 (PVE 9.3.1): stop, start, shutdown, both suspension modes and unsuspend matched Proxmox; node 128 crashed, HA fenced it and started the VM on 127 in about 3 minutes, drift reported `node_mismatch` and accepting it fixed the node; terminating removed the HA resource and the Ceph volumes. Finding: a server on a dead node was shown *Off*; fixed in PR #145.
  - **VERIFIED** — HA fencing, drift, state and removal recorded; [PR
    #145](https://github.com/proxmotion-devs/proxmotion/pull/145) fixed the dead-node state. [lab-16](#lab-16)
- [x] **T5** — Replicated server (ZFS A→B) moved to C → succeeds or refused with a reason. Verified 2026-12-16 (PVE 9.3.1): Proxmox refused it (*Cannot live-migrate replicated VM … not a replication target*), shown as the move's error; the source untouched.
  - **VERIFIED** — Non-target replication move refused with the Proxmox reason and source intact.
    [lab-16](#lab-16)
- [x] **T6** — `remote_migrate` cluster → D offline, and on ZFS → VM arrives, addresses kept,
  source deleted. Verified 2026-12-16 (PVE 9.3.1): offline from the cluster to 130's LVM-thin (VMID 103 taken there, so it became 100; address kept, source deleted) and live on ZFS (130 → 128, a marker file, the address and the uptime kept, the source's volumes deleted). Finding: `remote_migrate` with `delete=1` leaves the source's `/etc/pve/firewall/<vmid>.fw`; a clone of that VMID later removes it, an LXC create does not (the panel prunes the anti-spoofing set anyway). Deleted by hand; not fixed.
  - **VERIFIED** — Offline cluster-to-standalone and live ZFS remote migration passed; the source VM and
    volumes were removed. [lab-16](#lab-16)
- [x] **T7** — Move to D with D's API port blocked → readable error; source untouched. Verified 2026-12-16 (PVE 9.3.1): a refusal reads *Proxmox on … could not start the migration to …:8006: Connection timed out*, source untouched. Finding: pveproxy answers 596 after 30 s while the node goes on handling the request, so a cut-off write was taken as refused; a write answered 596–599 is now handled as possibly received (the move settles until Proxmox says where the VM is), PR #146.
  - **VERIFIED** — Unreachable target yielded a readable reason with source data untouched. Uncertain-response
    recovery is tracked as TM1. [lab-16](#lab-16)
- [x] **T8** — Move to another location → new addresses applied inside; old ones released;
  resolvers noted. Verified 2026-12-16 (PVE 9.3.1): a server moved to location *Test B* offline on ZFS got its new address inside the guest (every check passed), the old one was released, `ipconfig0` untouched; the resolvers stayed cloud-init's. Finding: the cluster form let a cluster's location change while it had servers; refused since PR #147.
  - **VERIFIED** — Cross-location move applied new addresses, released old addresses and recorded unchanged
    resolvers. [lab-16](#lab-16)
- [x] **T9** — Degraded ZFS pool → storage `warning`/`critical`; email `storage_unhealthy`. Verified 2026-12-16 (PVE 9.3.1): a degraded mirror (`tank` on 128, one file vdev offline) marked `zfs-test` *warning* (*Its ZFS pool is DEGRADED*) and generated the `storage_unhealthy` mail (log mailer); back to *ok* once the pool was restored.
  - **VERIFIED** — Degraded ZFS detected, log mail generated and storage returned to OK. [lab-16](#lab-16)
- [ ] **T10** — `build-templates.sh` with `CPU=x86-64-v3` on an AVX2 node and on one without
  → created / refused with the message.
  - 2026-12-30, 1.1.0-rc.4. On an AVX2 PVE 9.3.1 node the script built a Debian 13
    cloud template on local LVM-thin. The config showed `cpu: x86-64-v3`, the cloud-init
    drive, the agent flag and `template: 1`. In a separate QEMU guest with a Nehalem CPU
    the script's unmodified `check_cpu` function exited 1 with “This node's CPU has no avx2”.
    Only that function ran there. The complete script on a non-AVX2 PVE node remains open.
  - **PARTIALLY_VERIFIED** — 2026-12-17 PVE 9.3.1 (node A, Xeon E5-2697 v4: AVX2, no AVX-512):
    build-templates.sh with CPU=x86-64-v3 built tpl-t10test (cpu x86-64-v3, agent, cloud-init drive,
    template); a linked clone booted and its guest saw avx2. The refusal path checked with
    CPU=x86-64-v4 (same check, flag avx512f): refused with 'This node's CPU has no avx512f…' before
    anything was created. Not possible here: a node without AVX2 (all four have it). Cleaned up.
    [lab-17](#lab-17)
- [x] **T11** — HestiaCP on Ubuntu 26.04 with a v2 template → fails at once with the AVX2
  message.
  - **FAILED** — The first v2 run failed during nginx setup with an upstream ISA error. The evidence does not
    show immediate recipe refusal with the expected message. Not re-run on the 2026-12-17 lab, whose
    nodes all have AVX2. [lab-11](#lab-11) [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: HestiaCP 1.0.5 on an `x86-64-v2` template
    failed after 16 s with the message that it needs AVX2.
- [x] **T12** — `/cluster/firewall/options` on a standalone node with ebtables changed from its
  default → read correctly.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1 standalone the standalone node (pmx-solo), panel's token:
    /cluster/firewall/options with ebtables 0 → sync firewall_ebtables=false; with the key deleted
    (default, left out of the answer) → true; set back to 1 → true. [lab-17](#lab-17)
- [x] **T13** — Disk moves with a pool-limited token, onto qcow2 file storages, onto shared
  storages, of a stopped server; EFI disk and TPM state of a real VM.
  - **PARTIALLY_VERIFIED** — PR #134: limited-token qcow2 moves (2026-12-16). 2026-12-17 PVE 9.3.1,
    panel's pool-limited token: stopped c1c (2 disks + cloud-init on local qcow2) moved to the
    shared Ceph RBD cephvm in 100 s (all three volumes, old qcow2 files deleted, server stayed
    stopped, no stale volumes), started from Ceph (both disks, address, cloud-init done), stopped
    and moved back to local as qcow2, nothing left in the RBD pool. Still open: EFI disk and TPM
    state of a real VM (Windows, last). [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1: a server with an EFI disk and
  TPM state (Debian 13, OVMF), a linked clone on Ceph: moved off, to LVM-thin and to plain LVM,
  with both; migrated live to another node with both, `/dev/tpm0` and the uptime kept. Finding,
  fixed: Proxmox moves a TPM state only while the VM is off, so a move of the running server
  stopped half way; it is refused before anything is copied now (#432).
- [x] **T14** — *Add to pool* with a pool-limited token → refusal shown next to the VM
  (believed: `VM.Allocate` missing).
  - **VERIFIED** — [PR #139](https://github.com/proxmotion-devs/proxmotion/pull/139) confirms the
    limited-token 403 next to the VM and the unchanged resource pool. [lab-16](#lab-16)
- [x] **T15** — Linked clone across nodes on Ceph with `target`; a template with
  `tpmstate0`.
  - **PARTIALLY_VERIFIED** — Ceph linked clone across nodes with target covered by T2 (2026-12-16).
    tpmstate0 template open: Windows 11 template, Windows tests last. [lab-17](#lab-17)
  - **VERIFIED** — The Ceph part (T2). The TPM part was dropped on 2026-12-24 (maintainers' decision): their
    templates have no TPM.
- [x] **T16** — The source copy after `delete=0` locked for non-root tokens (reason for
  `delete=1`).
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: offline remote_migrate of a 1 GiB VM 130 (cluster node A)
    to pmx-solo the standalone node as 131 with delete=0 through the panel's pool-limited token and
    the solo's incoming token: task OK, the copy on the standalone node; the source kept 'lock:
    migrate'; the panel token's DELETE was accepted as a task but ended 'TASK ERROR: VM is locked
    (migrate)', and PUT config delete=lock answered 'only root can set lock config'. Backs delete=1.
    Cleaned up as root. [lab-17](#lab-17)
- [x] **T17** — Template copy past its deadline on the new lab → no locked VM left.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1 cluster: copy of 9001 to node C local-lvm, deadline_at moved
    into the past while the clone ran → failed 'The copy did not finish in time.'; clone VM 103 gone
    from every node, no qemu-server config with a lock left. [lab-17](#lab-17)

## 7. IPv6

*Needs:* a routed IPv6 range (/64, better /48 or /56).

- [ ] **V1** — Bridged IPv6 pool; Debian, Ubuntu, AlmaLinux, Windows, FreeBSD servers →
  address and default route; ping6 out; checks from inside pass.
  - **PARTIALLY_VERIFIED** — 2026-12-17 PVE 9.3.1, lab ULA pool lab-ula-v6 fd42:1::/64 on vmbr0,
    gateway fd42:1::1 on node B (no IPv6 uplink in the lab): Debian 13 v6a (VMID 102 on node A)
    created with 1 IPv4 + 2 IPv6: ipconfig0 ip6=fd42:1::2/64,gw6=fd42:1::1, fd42:1::3 added by the
    guest script, both plus the MAC's link-local in ipfilter-net0, every check from inside passed
    incl. the IPv6 gateway, both reachable from node B; a self-added fd42:1::99 source was dropped
    by the firewall. [lab-17](#lab-17)
  - 2026-12-21 PVE 9.3.1, same pool on the standalone node, dev panel at main 701d0d1a
    (1.0.6-beta.5): Ubuntu 24.04, AlmaLinux 9.9 and FreeBSD 14.4 each created with 1 IPv4 (lab
    pool 10.251.1.0/24) + 2 IPv6: ipconfig0 carried the first IPv6 address with gw6=fd42:1::1, the
    guest script added the second, ipfilter-net0 held both plus the MAC's link-local, all six
    IPv6 and three IPv4 addresses answered from node B, the second address reached the gateway
    and a self-added fd42:1::99 source was dropped (100% loss). Addresses, both gateways and the
    hostname passed inside; DNS failed as expected (no resolver on the private network). Finding:
    the disk check failed on the 10 GiB Ubuntu and 12 GiB AlmaLinux servers although root was
    grown, because their separate /boot and EFI file systems (about 1.0-1.2 GB) were not counted;
    fixed in [PR #367](https://github.com/proxmotion-devs/proxmotion/pull/367). Open: Windows
    (deferred) and reachability from the internet (no IPv6 uplink).
  - 2026-12-23 PVE 9.3.1, panel 1.0.8, IPv4 on net0 (vmbr99) and IPv6 on net1 (vmbr0), with a
    router and a host in another ULA network (fd42:ee::/64) as a stand-in for the internet:
    Debian 13, Debian 12, Ubuntu 26.04, AlmaLinux 9.9 and FreeBSD 14.4, two IPv6 addresses each.
    Finding: Linux servers got no IPv6 default route, since the kernel refuses a new address as a
    source while its duplicate check runs (`Error: Invalid source address.`), and the address
    script stopped there; it waits for the check now. With the fixed script run in the guests
    every address answered from the other network, every server reached it, addresses and routes
    came back after a restart, and a source address not assigned was dropped.
  - 2026-12-23 PVE 9.3.1, main with [PR #453](https://github.com/proxmotion-devs/proxmotion/pull/453):
    new Debian 13 and AlmaLinux 9.9 servers with the same two cards got the IPv6 default route
    from the create task itself.
  - 2026-12-24 PVE 9.3.1, main at 3bfed1d2 plus ADR 0087: an IPv6-only Debian 13 server (one card,
    no IPv4) and Ubuntu 22.04, Ubuntu 24.04 and AlmaLinux 9.9 with IPv4 on net0 and IPv6 on net1,
    two IPv6 addresses each. All eight addresses answered from a host in another ULA network behind
    a router, every server reached that host with the route from its create task, and an unassigned
    source address was dropped. DNS failed inside as expected (no resolver on the private network).
  - 2026-12-24 PVE 9.3.1, panel 1.0.9-beta.2: Windows Server 2022 with IPv4 on net0 and IPv6 on net1, two
    IPv6 addresses, set up by a reinstall from the panel: both addresses reached the gateway, the default
    route was there, the IPv6 checks from inside passed and an unassigned source address was dropped.
    **Closed for the lab:** only reachability from the internet (no IPv6 uplink) is left.
- [ ] **V2** — Routed /64 per server → address from the /64; reachable from outside.
  - **BLOCKED** — 2026-12-18: not implemented in the panel. IpAllocator gives single IPv6 addresses
    (next offset) from the pool's shared prefix, and NetworkConfig writes ip6=<address>/<pool
    prefix>; nothing delegates or routes a /64 per server (AGENTS §3.7 lists 'routed /64 per VPS' as
    the design). Needs a feature (ADR) before it can be tested; a routed prefix from the provider is
    needed as well. [lab-17](#lab-17)
- [x] **V3** — IPv6 primary change and additional IPv6 addresses → applied inside, kept across
  restarts.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1, Debian 13 v6a: one change_addresses task (880) removed the
    primary fd42:1::2, added the specific fd42:1::50 and made fd42:1::3 primary: inside the guest
    ::2 gone, ::3 and ::50 present, default route via fd42:1::1 src fd42:1::3; IP set exactly ::3,
    ::50 and link-local; ::2 unreachable, ::3/::50 reachable from node B; ipconfig0 unchanged (by
    design). Kept across a reboot through the panel (task 881). [lab-17](#lab-17)
- [x] **V4** — IPv6 PTR through PowerDNS → published and removed.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1, PowerDNS Authoritative 4.9 (local container): reverse zone
    0.0.0.0.0.0.0.0.1.0.0.0.2.4.d.f.ip6.arpa on pool lab-ula-v6; the PTR of v6a's primary fd42:1::3
    set through ReverseDns appeared as the nibble record 3.0.…ip6.arpa PTR v6a.example.com, and was
    removed again (no PTR left in the zone). [lab-17](#lab-17)
- [x] **V5** — WireGuard and OpenVPN with IPv6 through the tunnel → no leak.
  - **VERIFIED** — 2026-12-17/18 PVE 9.3.1, ULA lab pool: WireGuard 1.3.2 on v6a (Debian 13) with
    client l8: IPv6 to fd42:99::1 (beyond both) left with v6a's fd42:1::3 through the tunnel, with
    the client's own fd42:1::2 without it. OpenVPN 1.3.2 LEAKED: with the tunnel up IPv6 left with
    the client's fd42:1::2 (only redirect-gateway def1). Fixed in OpenVPN 1.3.3 (proxmotion-recipes
    PR #4: server-ipv6 fd42:8::/64, redirect-gateway ipv6, NAT66): upgrade 1.3.2->1.3.3 (run 12) and
    the old profile then sent IPv6 out as fd42:1::3; fresh 1.3.3 on IPv4-only nw3: IPv4 through
    tun0, IPv6 ended in the tunnel, nothing reached the node. [lab-17](#lab-17)
- [x] **V6** — Firewall IPv6 sources under *drop*, isolation with IPv6 → as IPv4.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1, ULA pool fd42:1::/64: v6a (Debian 13, node A) policy drop
    with tcp 22, tcp 8081 from fd42:1::1 and icmp from fd42:1::1 (task 886): from node B port 8081
    answered 200 from fd42:1::1 and timed out from fd42:1::5, 8082 timed out, ping6 passed from ::1
    and was dropped from ::5. Isolation: with isolate_guests on the IPv6 pool and Apply again on v6a
    and l8 (fd42:1::2 on node B), pm-isolated held fd42:1::/64; ping6 l8 -> v6a and v6a -> l8
    dropped, both reached the gateway fd42:1::1, IPv4 between them (pool not isolated) still open.
    Reverted afterwards. [lab-17](#lab-17)
- [x] **V7** — A location without an IPv6 pool → servers get IPv4 only; an exhausted IPv6
  pool fails the operation.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: with the location's only IPv6 pool inactive, v7a (Debian
    13, ipv6_count 1) was created with IPv4 only (a lab address), task 882 succeeded. With a tiny
    pool fd42:2::/126 (gateway ::1) as the only IPv6 pool, a create asking for 4 IPv6 addresses was
    refused before anything was reserved ('No free IPv6 addresses are left in this location…', 0
    tasks, no server, the IPv4 address stayed free), while one asking for 2 with the same IPv4
    availability succeeded with fd42:2::2 and ::3. Both test servers terminated, the tiny pool
    deactivated. [lab-17](#lab-17)

## 8. Networking and firewall

- [x] **NW1** — *drop* policy on a template using DHCP inside → lease obtained; DHCP server
  replies from other guests dropped.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: nw3 (Debian 13, node A) under policy drop with only tcp 22
    (task 894; ping from node B dropped, 22 open): a DHCPDISCOVER broadcast from the guest's eth0
    got the unicast DHCPOFFER of a one-MAC Python responder on the node (node A:67 -> a lab
    address:68, not matched by conntrack since the discover went to 255.255.255.255) — Proxmox's VM
    firewall option dhcp=1, which the panel leaves on, lets DHCP in under drop. Spoofed DHCP server
    replies from guests were dropped earlier (2026-12-09). Policy back to accept. [lab-17](#lab-17)
- [ ] **NW2** — Routed /32 with a real failover-IP provider (OVH/Hetzner) → reachable from the
  internet.
  - **BLOCKED** — Guest-side /32 passed. A provider failover address and external reachability are required.
    [lab-10](#lab-10)
- [x] **NW3** — VM tags with limited `user-tag-access` → refused tags reported, server created.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: datacenter user-tag-access set to user-allow=none,
    pool-limited panel token (no Sys.Modify on /): nw3 (Debian 13, VMID 104 on node A) created
    successfully (task 893, every step done, checks passed); the configure step noted 'The address
    tags were not set: Permission check failed (/, Sys.Modify for modifying tag a lab address)', the
    VM got no tags but its notes with the primary address. Option removed again afterwards.
    [lab-17](#lab-17)
- [x] **NW4** — Proxmox search by the address tag → VM found.
  - **VERIFIED** — PVE 9.3.1 GlobalSearchField.customFilter splits tags on [;, ] and
    substring-matches; /cluster/resources tags: VM104 'a lab address', VM102 'a lab
    address;fd42-0001-...-0003' -> search by IPv4 finds VM; IPv6 only in dashed form (ADR 0031,
    documented). UI not logged in (no password auth). [lab-17](#lab-17)
- [x] **NW5** — Generated hostname PTR published through PowerDNS right after creation (Windows
  too).
  - **PARTIALLY_VERIFIED** — Immediate generated PTR passed on Debian. The Windows generated hostname and tag
    were tested without evidence of its immediate PTR. [lab-09](#lab-09) [lab-11](#lab-11)
  - **VERIFIED** — 2026-12-24, 1.0.9-beta.1, PVE 9.3.1, Windows Server 2022: ordered without a hostname,
    the server got `ip-<address>.example.com`, and its PTR was in PowerDNS right after creation.
- [x] **NW6** — Reachability of firewall rules from outside the server's own network.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: probes from the workstation over the internet (outside a
    lab address/24) to nw3 (Debian 13, a lab address): with policy accept 8082/8083 answered 200;
    after policy drop with tcp 22, tcp 8081 and tcp 8083 from 203.0.113.0/24 (task 896), 8081
    answered 200, 8082 and the source-restricted 8083 timed out, ICMP 100% lost. Back to accept
    afterwards. [lab-17](#lab-17)

## 9. Windows guests

- [x] **M1** — OpenSSH Server on the Server 2022 template; add and delete keys → added key logs
  in, deleted refused (CRLF, `icacls` by SID).
  - **NOT_TESTED** — No Windows SSH add/delete login result is recorded. [lab-11](#lab-11)
  - **VERIFIED** — 2026-12-24, 1.0.9-beta.1, PVE 9.3.1, Windows Server 2022, OpenSSH from Microsoft's MSI:
    two added keys log in, the deleted one is refused, a line of the administrator's own is kept. The
    MSI's firewall rule covers the *Private* profile only, so port 22 needs a rule for *Public*.
- [x] **M2** — Cancel an app while `msiexec` or a setup child runs → runner and children ended;
  Windows Installer service left.
  - **PARTIALLY_VERIFIED** — The Windows 10 MSI client and child cleanup give partial historical evidence. The
    planned Server 2022 installer/service assertions remain open. [lab-09](#lab-09) [lab-11](#lab-11)
  - **VERIFIED** — 2026-12-24, 1.0.9-beta.1, PVE 9.3.1, Windows Server 2022: a Chocolatey action cancelled
    while `msiexec` installed Node.js: the runner, `choco.exe` and the `msiexec` client ended, only the
    Windows Installer service stayed, and no scheduled task was left.
- [x] **M3** — Cancel an app while its runner restarts Windows → *failed*; what ran after the
  restart noted.
  - **PARTIALLY_VERIFIED** — Windows 10 stayed failed but the startup task resumed the script before
    cancellation could stop it. The Server 2022 run is open. [lab-09](#lab-09)
  - **VERIFIED** — 2026-12-24, 1.0.9-beta.1, PVE 9.3.1, Windows Server 2022: an upgrade cancelled while its
    runner restarted Windows stayed *failed*. The start-up task ran the script again for about 50
    seconds, until the panel's second stop ended it and removed the tasks.
- [x] **M4** — Windows setup wait during specialize, OOBE and Cloudbase-Init's restart on a
  fresh create → *Active* only after setup; no `WIN-…` name.
  - **PARTIALLY_VERIFIED** — Setup and restart behavior was observed, including a WMI restart finding. The
    Server 2022 specialize, OOBE and reboot sequence was not recorded end to end. [lab-09](#lab-09)
    [lab-11](#lab-11)
  - **VERIFIED** — 2026-12-24, 1.0.9-beta.1, PVE 9.3.1, Windows Server 2022, three creates and two reinstalls
    without Sysprep (no specialize pass): the agent first answered under the template's `WIN-…` name
    with Cloudbase-Init running, and the servers became *Active* after its restart with their own
    names. For a template with a pending restart of its own, see G3.
- [x] **M5** — The `config-2` CD having a drive letter when the agent first answers; the
  64-bit registry view for Cloudbase-Init's x64 installer.
  - **NOT_TESTED** — No evidence records both config-drive letter timing and the x64 registry view.
    [lab-11](#lab-11)
  - **VERIFIED** — 2026-12-24, 1.0.9-beta.1, PVE 9.3.1, Windows Server 2022: `config-2` had a drive letter
    (D: or E:) at the agent's first answer, and Cloudbase-Init's key is in the 64-bit view only.
- [x] **M6** — Checks from inside (`Get-Volume`, `Test-Connection`, `Resolve-DnsName`) on a
  provider whose gateway drops ICMP → warns, does not fail.
  - **BLOCKED** — Normal guest checks are recorded. Needs an approved gateway that drops ICMP.
    [lab-11](#lab-11)
  - **VERIFIED** — 2026-12-24, 1.0.9-beta.1, PVE 9.3.1, Windows Server 2022, a lab gateway dropping echo
    requests: the server stayed *Active*, *Failed checks: gateway …* was the only warning, and the
    others passed. The run right after the installation was skipped once, as the agent did not answer
    for a moment.
- [x] **M7** — App upgrade, order-time app and exit 3010 restart on Windows end to end with a
  bundled package from `proxmotion-recipes`.
  - **PARTIALLY_VERIFIED** — A fixture recipe proved exit 3010/resume and separate bundled installs passed. A
    bundled order-time install with restart and upgrade remains open. [lab-09](#lab-09) [lab-11](#lab-11)
  - **VERIFIED** — 2026-12-24, 1.0.9-beta.1, PVE 9.3.1, Windows Server 2022: IIS 1.0.0 with ASP.NET Core 8
    ordered with the server; upgraded to a local 1.0.1 whose script asks for a restart (3010): run
    again as SYSTEM after it and finished. No bundled Windows package has an upgrade script yet.
    Finding: programs that write in the system's code page (`net.exe`) garbled every Turkish letter
    in the log; fixed and tried with the real runner.

## 10. Linux and FreeBSD guests

- [x] **L1** — App on a template without psmisc (no `fuser`) while apt is locked → `pgrep`
  fallback waits; install succeeds.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1, nw3 (Debian 13) with psmisc removed (no fuser): a process
    named apt-get (copy of sleep, systemd-run, 90 s) running when WireGuard was installed
    (installation 11): run.log shows 'Waiting for the system to finish starting' at 23:07:10 and the
    next step at 23:08:25, when the fake apt-get ended (journal 23:08:25.257); installed. pgrep -x
    fallback of pm_package_lock_held works. psmisc reinstalled afterwards. [lab-17](#lab-17)
- [x] **L4** — FreeBSD from the ISO path of the guide → same checks as the cloud image.
  - **VERIFIED** — 2026-12-18 PVE 9.3.1, standalone node: FreeBSD 14.4 disc1 installed by bsdinstall
    with Auto (UFS) on GPT and no swap partition (scripted), then steps 3–8 of the guide (packages
    from a local mirror; `freebsd-update` skipped because the lab cuts every TCP connection after
    about 11 MB). The node-side agent checks of step 5 all passed (`cloud-init` on the agent's
    PATH). A server reinstalled onto the template in 87 s: addresses, IPv4 gateway, DNS, hostname
    and disk checks passed, UFS grown to 12 GiB, no swap, user `freebsd` absent, new host keys and
    host ID, `cloud-init status` `degraded done` only for Proxmox's `user` deprecation.
    [lab-17](#lab-17)
- [ ] **L5** — CloudLinux 8 (licence) → cloud-init wait correct; which status string it prints.
  - **BLOCKED** — Left out of 1.0.8 by the maintainers (2026-12-22). It needs a CloudLinux licence and image; cloud-init <24.1 status strings already
    covered on AlmaLinux 8.10 (23.4) [lab-17](#lab-17)
- [x] **L6** — Root SSH login on templates from `deploy/proxmox` and from the ISO guide
  (`disable_root`, password SSH).
  - **VERIFIED** — deploy/proxmox Debian 13 template: root key login OK; password SSH was refused
    (publickey only) - fixed in PR #176 (cloud-init + sshd drop-ins), verified on nw3:
    publickey,password offered, kept across reboot [lab-17](#lab-17)
- [x] **L7** — FreeBSD IPv6 (`fe80::1%<if>`, addresses at boot).
  - **VERIFIED** — 2026-12-17 PVE 9.3.1, fb14 (FreeBSD 14.4 cloud image, the standalone node):
    fd42:1::4 added by Edit IP addresses (task 902): on eth0 with prefixlen 64 and default route via
    fd42:1::1, both ways reachable, kept across a panel reboot (903). Pool gateway fe80::1 (on node
    B vmbr0): Apply again (904) set default fe80::1%eth0, ping beyond the gateway (fd42:99::1) OK,
    kept across reboot (905). Checks from inside: gateways passed; disk wrongly failed because of
    the image's 1 GiB swap partition before root, fixed in proxmotion#175 (swap partitions counted)
    and verified on fb14 and Debian v6a. [lab-17](#lab-17)
- [x] **L8** — Full clone on shared storage and cloning to another node of a cluster
  (`target`).
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: OS template 'Debian 13 (Ceph)' (9100 on node A, cephvm RBD)
    → server l8 on node B: linked mode gave a linked clone across nodes (parent
    base-9100-disk-0@__base__); with clone_mode full a reinstall full-cloned it to node B on cephvm
    (no parent) in 54 s, every check from inside passed. Mode set back to linked. [lab-17](#lab-17)
- [x] **L9** — Checks from inside on a provider whose gateways drop ICMP (Linux).
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: a gateway that drops ICMP echo simulated on the IPv6
    gateway host (node B: ip6tables DROP icmpv6 echo-request to fd42:1::1, 3 probes dropped). Checks
    from inside on v6a (Debian 13): IPv4 gateway passed, IPv6 gateway reported failed (only a
    warning), addresses/dns/hostname/disk passed; the guest's route still worked (NDP REACHABLE,
    ping beyond the gateway OK). The check cannot tell an ICMP-dropping gateway from a dead one; a
    real provider gateway was not tried. Rule removed. [lab-17](#lab-17)
- [x] **L10** — `mem` without the balloon driver on many guests (memory limits read high; only
  documented).
  - **VERIFIED** — 5 Debian/Ubuntu guests with balloon:0 (2 nodes+solo): mem==memhost (QEMU RSS)
    332-367 MiB vs guest used 83-235 MiB (1.5-4x); with balloon device mem 171-508. FreeBSD 14.4
    (vtballoon in kernel, no stats) reads mem=memhost=100% of maxmem. Matches ADR 0039 (memory limit
    off by default). Configs reverted. [lab-17](#lab-17)

## 11. App Marketplace recipes

- [ ] **R1** — LAMP, LEMP, WordPress with Let's Encrypt (domain pointing at the server) →
  certificate issued; renewal timer present.
  - **NOT_TESTED** — Recipe installs without certificates do not cover issuance and renewal; requires a lab
    domain. [lab-10](#lab-10)
- [ ] **R2** — cPanel and Plesk on the other supported systems (Rocky 8–9, Debian 12) →
  installed; panel answers.
  - **BLOCKED** — Earlier cPanel/AlmaLinux and Plesk/Ubuntu runs used different OSes. Needs usable
    licences/trials for the requested OS matrix. [lab-10](#lab-10)
  - **PARTIALLY_VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: Plesk 1.0.2 (Obsidian 18.0.83)
    ordered with a Debian 12 server: installed in 32 minutes, the panel answering on 8443. cPanel on
    Rocky Linux remains open.
- [x] **R3** — Pterodactyl 2.0 beta: a Wings node connecting on Ubuntu 26.04 and Debian 12.
  - **PARTIALLY_VERIFIED** — Both target OSes hosted the panel, and Wings connected from Ubuntu 24.04.
    Connections from Ubuntu 26.04 and Debian 12 remain open. [lab-10](#lab-10) [lab-11](#lab-11)
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: Wings 1.13.6 on Ubuntu 26.04 and on Debian
    12 fetched its configuration from the panel and answered its token; a wrong token got 403.
- [ ] **R4** — WHMCS recipe (see W11). Outside the reconciliation scope.
- [ ] **R5** — IPv6 through the VPN tunnels (see V5).
  - **DUPLICATE** — Same dual-tunnel IPv6 case as V5. [lab-16](#lab-16)
- [ ] **R6** — `stop.ps1` ending `msiexec` and setup children (see M2).
  - **DUPLICATE** — Same Windows installer-child cancellation as M2. [lab-09](#lab-09)

## 12. Snapshots and backups

- [x] **B1** — PBS with a pool-limited token: backup, restore, delete → no extra privileges.
  - **VERIFIED** — 2026-12-18 PVE 9.3.1, PBS 4 datastore on a lab guest added as storage lab-pbs
    (content backup, PBS token with DatastoreAdmin on the datastore). Panel cluster token
    pool-limited (only Datastore.AllocateSpace/Audit on /storage). v6a (VMID 102, Debian 13): manual
    backup to lab-pbs in 70 s (volume lab-pbs:backup/vm/102/..., row recorded), restore over the
    running VM in 60 s (a file written after the backup gone, VM still in pool proxmotion-test, MAC
    kept), delete_backup succeeded and the snapshot is gone from the datastore. No extra privileges
    needed. [lab-17](#lab-17)
- [x] **B2** — Backup and restore of a server ≥ 200 GB → within the 6-hour deadline; progress
  visible.
  - **VERIFIED** — 2026-12-18 PVE 9.3.1, 1.0.4-beta.4: a Debian 12 server with a 200 GiB
    LVM-thin disk and 10 GiB of random data (the `local` directory storage had about 20 GiB
    free). The backup took 4 minutes (vzdump read 200 GiB in 204 s, a 10.3 GB zstd archive),
    the restore 2.5 minutes with every step and check from inside passed; the data's checksum
    matched and a file written after the backup was gone. [lab-17](#lab-17)
- [x] **B3** — `GET …/storage/{storage}/content?content=backup&vmid=` on dir, NFS and PBS →
  volume, notes, size, ctime listed.
  - **PARTIALLY_VERIFIED** — 2026-12-17: dir lists volid/notes/size/ctime with pool-limited token;
    no NFS/PBS in lab [lab-17](#lab-17)
  - **PARTIALLY_VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1: a Proxmox Backup
  Server storage lists volume, notes, size and time with a pool-only token. NFS remains open.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: an NFS storage lists volume, notes, size
    and time. A backup made on one node was restored from it on another after a live move, and
    deleted.
- [x] **B4** — `DELETE …/content/{volume}` with the volume id URL-encoded → UPID answered.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: DELETE content/local%3Abackup%2F… with pool-limited token
    answered UPID imgdel (dir) [lab-17](#lab-17)
- [x] **B5** — Restore `POST /nodes/{node}/qemu` with `archive`, `force=1`, `unique=0`: the
  privileges without `pool`; VM kept in the pool; MAC kept; snapshots gone; firewall file and
  cloud-init drive afterwards.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: pool-limited token, qmrestore archive/force=1/unique=0
    without pool over stopped VM 102: still in pool, MAC kept, snapshot gone (Proxmox+panel),
    firewall file with ipsets, ide2 cloudinit present, stays stopped [lab-17](#lab-17)
- [ ] **B6** — Snapshots on Ceph RBD and plain LVM (see T3).
  - **DUPLICATE** — The snapshot portion of §6 T3 passed on Ceph and plain LVM. It is counted under §6 T3.
    [lab-16](#lab-16)
- [x] **B7** — Daily rotation on the development panel, 2027-01-01, 1.1.0-rc.4. Three nights
  succeeded on each of two servers at 02:20 and 02:30 Istanbul time. Both kept the last two
  scheduled copies and dropped the first. The next storage inventory found all four. See DN2.
- [ ] **B7 follow-up** — Scheduled backups over several days on the native install (window, per-node and
  per-storage limits, pruning). Check daily, weekly and monthly schedules. For monthly backups,
  verify day 1 + (server ID mod 28) in panel time, once in the window's start month, with no
  catch-up. Verify that a manual request names and deletes only the oldest scheduled backup
  when all slots hold scheduled copies. These ADR 0074 checks remain open on real systems.
  - **PARTIALLY_VERIFIED** — Window, prune and manual-backup retention ran in the older lab. Multi-day native
    execution and per-node/per-storage limits remain open. [lab-08](#lab-08)
  - **PARTIALLY_VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1: five servers due at
  once. With one backup per node and two per storage, one was queued on each of two nodes; with
  five per node, two on each storage and the fifth only once one had ended; nothing was queued
  twice in the window. A monthly server took its one backup on its day and is next due on that
  day of the next month. Several days on a native install remain open.
  - The earlier December trial ended when the node was switched off. The first weekly run
    of the new trial is due on 5 January 2027.

## 13. Usage, live figures and the dashboard

- [x] **U1** — `/cluster/resources` fields with a pool-limited token after a remote migration.
  - **VERIFIED** — 2026-12-17 PVE 9.3.1: c1c remote_migrate cluster(node A, dir qcow2) -> solo the
    standalone node local via panel (task 856 ok); panel pool-limited token
    /cluster/resources?type=vm lists pool=proxmotion-test, tags, maxcpu 1, maxmem 1 GiB, maxdisk 20
    GiB (= config) stopped and running; after panel start: cpu, mem, memhost, netin/netout,
    diskread/diskwrite, uptime present [lab-17](#lab-17)
- [ ] **U2** — The scheduler running `usage:collect` every 5 min, `servers:stats` every 10 s,
  `nodes:stats` every 10 s on a real install over days → no gaps in usage history.
  - **Gaps observed** in a 2026-12-30 review of the development stack on 1.1.0-rc.4. Each of three trial servers
    had 354 raw samples in 353 five-minute slots from Dec 29 17:10 to Dec 30 22:35 (panel time).
    The scheduler log jumps from 01:51:37 to 02:00:07 for usage collection. The 01:55 slot
    was still marked `paused` and unrecovered, with a retry pending. Two samples fell in
    the 02:00 slot. The longest interval was 510 s. In a separate 30-minute log window
    6 usage, 159 server stats and 166 node stats runs finished. Continuous coverage remains open.
  - **Cause traced on 2026-12-31** (panel timestamps, UTC). The 510 s gap on Dec 30
    preceded rc.4 and the slow-node fix in #539. During a NAS cable change both PVE nodes
    logged NFS timeouts. Their status updates took about 133 s. Scheduler heartbeats
    continued every minute. The 01:55 sync took 5 min 35 s, compared with 6 s at 01:45 and
    02:20. The scheduler runs `infra:sync` before `usage:collect` in the same foreground
    sequence. At 02:00 the overlap lock let the next run skip the busy sync and record a
    sample at 02:00:08, after the previous sample at 01:51:38. The delayed run recorded
    another at 02:02:02. The cluster API answered the VM resource requests with HTTP 200.
    Thus the storage outage exposed a scheduling delay. The `paused` label records a missed
    slot and does not establish a host shutdown. After recovery, all three servers had one
    sample in each of 537 five-minute slots from Dec 30 02:20 through Dec 31 23:00
    (maximum interval 341 s). No outage was repeated on rc.4.
  - **Isolated scheduler check, 2026-12-31** — With #549 and an empty SQLite database,
    an eight-second delay before the sync let the scheduled `usage:collect` finish in 0.46 s
    while the sync lock was held. A second sync attempt was suppressed. The first finished
    and released the lock. This checks process scheduling only. The rc.4 observations above
    predate deployment of the fix.
  - **PARTIALLY_VERIFIED** — 2026-12-17 dev stack on Docker Desktop: in 12 min the scheduler ran
    nodes:stats 144×, servers:stats 140× (every 5 s slot of the 10 s runs), usage:collect 4×,
    infra:sync 4×, apps:poll 24×; c1b had 194 usage samples 12-16 23:50..12-17 15:15 with no gap
    over 7 min. Multi-day run on a real install goes with S2 (long tests). [lab-17](#lab-17)
- [x] **U3** — Reverb `wss://` behind nginx with the session cookie, `X-XSRF-TOKEN` and 2FA on
  the native install.
  - **VERIFIED** — native 1.0.3 behind Caddy TLS (wss via nginx /app/): 101 +
    connection_established; foreign Origin 4009; /broadcasting/auth no session 401, session without
    2FA 302 to /settings/security, 2FA session unknown server 403, 2FA session 200 +
    subscription_succeeded + stats.updated received. Note: Laravel exempts broadcasting/auth from
    CSRF by design; SameSite=Lax keeps cross-site POSTs cookie-less [lab-17](#lab-17)
- [x] **U4** — `agent/get-fsinfo` on Linux guests with a pool-limited token (*Disk space*
  card).
  - **VERIFIED** — 2026-12-17 PVE 9.3.1, panel's pool-limited token, Debian 13 l8 (Ceph):
    DiskSpace::refresh() through agent/get-fsinfo listed / (ext4) and /boot/efi (vfat); used_bytes
    equal to df's Used; total_bytes = df Used+Avail (root-reserved blocks left out, 9.88 of 10.36
    GB), so the card's percentage is the one df shows. [lab-17](#lab-17)
- [x] **U5** — `status/current` `cpu` on a Proxmox worker's first request.
  - **PARTIALLY_VERIFIED** — PVE 9.3.1: after pveproxy restart status/current cpu read 0,0 then ~1.0
    under 100% load (cluster/resources 0.995); panel showed 0. Fix PR #169 (exact 0 of running VM =
    previous figure of the run or null); branch class tried in lab: real values pass (99.7-99.9),
    exact 0 not re-hit (intermittent); unit test covers it. PASS once merged. [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7: closed: #169, which leaves out a first reading of
    exactly 0, has been part of every release since.
- [ ] **U6** — Dashboard items of section 2.2–2.4 on a cluster of 3+ nodes.
  - **DUPLICATE** — Aggregate of the dashboard checks in §§2.2–2.4 on the same three-node cluster; refer to
    the individual rows for coverage. S4 carries the separate performance condition. [lab-16](#lab-16)

## 14. Database

- [x] **DB1** — OS template migrations (`distribution` NOT NULL, operating systems) on
  MariaDB 10.11 and MySQL 8 with existing templates → data kept.
  - **VERIFIED** — 2026-12-17, throwaway MariaDB 10.11 and MySQL 8.4.13: migrated to 2026_11_13,
    seeded 7 old-style os_templates (Ubuntu 24.04 x2, derivative Pardus 23 on debian 12, Windows
    2022, rocky 9, opensuse 15.6, unknown 'gentoo'), then the remaining 54 migrations ran without
    error on both. Every template kept (name, is_active) and pointed to an operating_system_version:
    ubuntu/debian 24.04 (the two share one version), pardus/debian 23, windows 2022, rocky/rhel 9
    (os-release slug 'Rocky Linux'), opensuse-leap/suse 15.6, unknown -> linux/other 'rolling'; 6
    systems, 6 versions; distribution NOT NULL; distribution_version, compatible_with,
    compatible_version dropped. Identical on both engines. [lab-17](#lab-17)
- [x] **DB2** — Usage rollups `upsert` on MariaDB over a day → one row per server and hour.
  - **VERIFIED** — 2026-12-17, MariaDB 12.2.2 (dev stack), usage:collect every 5 min over
    2026-12-16/17: unique (server_id,resolution,starts_at) holds, 0 duplicate rows; 351 closed hours
    compared with usage_samples: samples equal in all 351, in/out bytes equal in all once a server's
    first sample (NULL bytes, no previous counter) is read as 0; 8 day rows equal the sum of their
    hour rows' samples. MariaDB 10.11 itself not run. [lab-17](#lab-17)
- [x] **DB3** — `insertOrIgnore` and `in_bytes + n` updates of traffic periods on MySQL 8.
  - **VERIFIED** — 2026-12-17, throwaway MySQL 8.4.13: every migration up on an empty database; then
    UsageCollector's traffic writes (insertOrIgnore of the period row, incrementEach
    in_bytes/out_bytes via whereDate(period_start)) inside a transaction that first lockForUpdate's
    the server row, as the collector does, run by 3 concurrent PHP processes x 500: one row, exactly
    1500000/10500 bytes, no error. Without the server-row lock MySQL reported a deadlock (1213) on
    the update and rolled that transaction back cleanly (509 of 509 committed increments counted,
    nothing doubled); the collector always takes that lock. [lab-17](#lab-17)

## 15. Installation, upgrades and Docker

- [ ] **I1** — Native install with `--letsencrypt` → certificate issued; `certbot renew
  --dry-run` passes and reloads nginx.
  - **NOT_TESTED** — Native install on HTTP passed. Certificate issuance, renewal and nginx reload require a
    test domain. [lab-11](#lab-11)
- [x] **I2** — `sudo proxmotion upgrade` from 0.1.8 to 0.1.9-rc.2, also interrupted and run
  again → backup, maintenance, migrations, service and HTTP checks; an interrupted run
  recovers.
  - **VERIFIED** — 1.0.3 -> 1.0.4-beta.2 (pair moved from the outdated 0.1.8/0.1.9-rc.2): run 1
    SIGKILLed right after 'Database backup saved' left the panel 503; run 2 reused the pending
    marker (no second backup), requirement checks, Nothing to migrate, caches, queue/Reverb restart
    signals, panel live, current -> 1.0.4-beta.2, all six units active (worker restarted once),
    HTTPS 200 via the TLS proxy [lab-17](#lab-17)
- [x] **I3** — `proxmotion upgrade --compose` → all images pulled with the target tag.
  - 2026-12-30, isolated production Compose project, local registry, 1.1.0-rc.3 to 1.1.0-rc.4.
    The CLI pulled the panel, nginx, console proxy and updater with the rc.4 tag. All four ran
    with that tag, the web container reported rc.4 and nginx returned 200 for `/up`. Images were
    built locally from the release archives. Published GHCR images remain under I4.
- [ ] **I4** — Docker: pull the published images (once public on GHCR) and upgrade between two
  published versions.
  - **BLOCKED** — Public pull access and two published image versions are required. Local builds are a
    different path. [tag-103](#tag-103)
- [ ] **I5** — arm64 native install.
  - **BLOCKED** — Left out of 1.0.8 by the maintainers (2026-12-22). Requires an arm64 test machine. [lab-11](#lab-11)
- [ ] **I6** — A real mail provider with `MAIL_*` → notifications in English and Turkish.
  - **BLOCKED** — English and Turkish were proven on Mailpit. A real mail provider is required.
    [lab-08](#lab-08)
- [x] **I7** — The console through a TLS proxy and nginx's `/console-ws` on the native
  install with default timeouts.
  - **PARTIALLY_VERIFIED** — Native nginx console relay and TLS proxy through a different setup have evidence.
    Native TLS with default timeouts together is open: a native install inside a lab guest cannot
    reach Proxmox, because ADR 0034 isolation keeps guests from the nodes by design.
    [lab-09](#lab-09) [lab-11](#lab-11) [lab-17](#lab-17)
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: a native install behind an nginx with TLS,
    default ticket lifetime and timeouts: Proxmox's greeting arrived 1.6 s after the page asked for
    it. The install ran in a container that can reach the nodes.

## 16. Email, webhooks, rDNS

- [ ] **H1** — Markdown mail on common mail clients (Gmail, Outlook).
  - **BLOCKED** — needs real SMTP and Gmail/Outlook test accounts; SMTP delivery and TR/EN rendering
    verified with Mailpit [lab-17](#lab-17)
- [ ] **H2** — The WHMCS receiver in a real WHMCS (see W7). Outside the reconciliation scope.

## 17. Scale and long runs

- [x] ~~**S1** — 100+ small Linux servers created through the API in bursts → no duplicate
  VMIDs or addresses; queue drains; no stuck tasks.~~ (verified 2026-12-16, PVE 9.3.1, three
  cluster nodes and a standalone node, development stack with four workers: 161 servers at
  peak in waves of 30–60 requests at once, 1 vCPU / 512 MiB, linked clones from a private pool
  on an isolated bridge. No VMID or address was given twice, Proxmox and the panel agreed on
  every server, and no drift was reported. A create took about 2 minutes in the median and
  7 minutes at most with 60 at once. Two waves of 161 and 60 terminations left no VM or
  volume.) Findings: many clones onto one LVM-thin storage failed on Proxmox's storage lock
  (`can't lock file … pve-storage-local-lvm' - got timeout`, 21 of 60 at 30 at once), and a
  failed clone could leave its cloud-init volume, which failed every later clone under that
  VMID. The panel now runs at most three of its clones onto one storage at once and runs such a
  stage again (#152). 1 of 161 terminations failed with `rbd: listing images failed`; the
  deletion is now sent again (#153). After both fixes, 30 and then 60 servers at once all
  became active without a retry.
  - **VERIFIED** — 161 peak, unique VMIDs/IPs, drained queue and cleanup. The 30/60 post-fix waves passed. [PR
    #152](https://github.com/proxmotion-devs/proxmotion/pull/152)/153 document findings; the real Ceph retry
    trigger was not forced again. [scale-16](#scale-16)
- [x] **S2** — `usage:collect`, `infra:sync`, `servers:stats`, `nodes:stats` over 24 h with
  100+ servers → each run finishes before the next. Single runs with 161 servers on the
  development stack (2026-12-16, about 2 s of it artisan's start on Docker Desktop):
  `usage:collect` 4.7 s, `infra:sync` 9.1 s, `nodes:stats` 3.1 s, `servers:stats` 2.2 s;
  the subsequent continuous run is recorded below.
  - **VERIFIED (maintainer accepted shorter duration)** — 2026-12-18, 1.0.4-beta.4, PVE 9.3.1 nested lab, 15 h 15 min with 100 scale servers (108 live in total). 17,181 scheduler runs completed, zero failures, zero failed jobs. All 100 scale servers were sampled by 183 usage collections. The largest collection interval was 5 min 32 s. Docker Desktop development stack; this is a shorter run than the original 24-hour target.
- [ ] **S3** — Two queue workers and the scheduler on the native install for a week → no
  unexpected failed jobs.
  - **NOT_TESTED** — Two workers handled one older job without duplicate execution. The week-long native
    scheduler run is unrecorded. [lab-11](#lab-11)
  - **PARTIALLY_VERIFIED** — 2026-12-23, 1.0.8-beta.6: one day on a native install with two
    workers and the scheduler: no restart of a service but the planned ones, no new failed job. The
    full week remains open.
- [x] **S4** — Dashboard with 100+ servers and 50 Proxmox tasks per cluster → page answers in
  under 2 s; *Show more* up to 150.
  With 161 servers (2026-12-16, development stack): the dashboard answered in 1.4–1.7 s
  (45 queries), the server list in 1.5–1.8 s (23 queries), a server page in about 2.3 s (120
  queries, some repeated per storage).
  - **VERIFIED (development-stack caveat)** — 2026-12-18, 1.0.4-beta.4, PVE 9.3.1, 108 active servers and an idle queue: warm dashboard 0.9–1.3 s, server list 1.0–1.1 s and task expansion to 150 rows. Proxmox listed 75 cluster/60 standalone recent tasks during the create run; panel-owned tasks are shown as panel tasks. Bind-mounted code on Docker Desktop adds about 1.2 s when OPcache revalidates after idle; this does not measure production image performance.

## 18. Deferred or blocked

- [ ] **X1** — Virtualizor importer (on hold by the maintainers since 2026-11-03).
  - **BLOCKED** — Virtualizor remains on maintainer hold as of 2026-11-03. [deferred](#deferred)
- [ ] **X2** — NAT VPS (needs an ADR first).
  - **CANCELLED** — 2026-12-24: NAT VPS is not planned (maintainers' decision).
- WISECP end to end (after WHMCS). Outside the reconciliation scope.
- [ ] **X3** — arm64 and CloudLinux without hardware or a licence.
  - **DUPLICATE** — Hardware/licence note repeats I5 and L5. [deferred](#deferred)
- [ ] **X4** — Docker path until the GHCR packages are public.
  - **DUPLICATE** — Publication blocker repeats I3 and I4. [tag-103](#tag-103)
- [ ] **X5** — Power use (kWh) on the dashboard: Proxmox reports none; it would need IPMI/Redfish or a PDU
  and an ADR.
  - **BLOCKED** — Power use requires an ADR and power telemetry through IPMI/Redfish or a metered PDU.
    [deferred](#deferred)
- [ ] **X6** — Separating flooded frames from a node's own traffic: needs host-side packet data, which the
  panel cannot read without SSH (rule 8); a node agent would need the maintainers' decision
  and an ADR.
  - **BLOCKED** — Traffic separation needs host-side packet data and an approved design; the observed flood is
    covered by N5. [deferred](#deferred)

## 19. Known environment notes

- The nested test nodes run under ESXi 8.0U3 on one uplink (`vmnic1`, 1 Gbps). The port group
  inherits *Promiscuous*, *MAC changes* and *Forged transmits* = Accept from `vSwitch0`, so
  every frame of the /24 is copied to the nested nodes (about 17–47 Mbps of flood seen with
  `tcpdump`). These copies stay inside the host and are not billed by the provider. The
  dashboard's *Line* figure includes them; the large *Servers* figure does not.
- A vDS migration with MAC learning was tried on 2026-12-14 and rolled back automatically by
  vCenter (one uplink carrying vmk0, vCenter and the guests at once). Doing it again needs a
  second uplink (`vmnic0` cabled) or routed networking on the nested nodes.
- Command used to summarise a node's traffic for 30 s (administrator on the node):
  `timeout --foreground 30 tcpdump -l -i <nic> -nn -e -q` piped into a per-destination
  summary; `--foreground` keeps `timeout` from killing the summary.

## 20. Coverage audit (2026-12-18)

The checklist in §§2–18 grew from release scenarios, so it did not list every feature the
panel has. This audit compared it, on 1.0.4-beta.4, with:

- the routes in `panel/routes/` (270 application routes, plus the Fortify account routes);
- the controllers, domain services, pipelines, jobs and the scheduled commands in
  `panel/routes/console.php`;
- the 65 ADRs, `docs/api/openapi.yaml` and the admin screens of both themes;
- the 206 PHP test files and 91 Vitest files;
- `docs/wiki/Features.md`, AGENTS.md §10 and the lab notes of the 2026-12 runs.

Each feature has one status:

| Status | Meaning |
| --- | --- |
| **VERIFIED** | Passed in a recorded real run. |
| **PARTIALLY_VERIFIED** | Part of it passed in a real run; the rest is open. |
| **AUTOMATED_ONLY** | Covered only by automated tests with faked Proxmox, HTTP or mail. |
| **NOT_TESTED** | No real run and no automated test found. |
| **BLOCKED** | Needs a system, licence, hardware or decision that is missing. |
| **NOT_APPLICABLE** | No real-system check is needed, or the feature does not exist. |

The *Automated* column names the test files that cover a feature. *Sufficient* means the
behaviour is pure panel logic that faked tests prove completely, so no real run is planned.

### 20.1 Feature matrix

#### Administration and security

| Feature | Status | Existing IDs | Automated | New ID |
| --- | --- | --- | --- | --- |
| Creating an administrator (`CreateAdministrator`, audited, `new_admin` mail) | VERIFIED | 2026-12-18, development log transport | `PostAuditRegressionsTest`, `AdminNotificationTest` | AD1 |
| Editing or deleting administrators | NOT_APPLICABLE | — | No such routes; users cannot delete themselves (AGENTS.md §7 rule 10) | — |
| Enforced 2FA before admin pages | VERIFIED | U3; 2026-12-19, 1.0.6-beta.3 | `TwoFactorChallengeTest`, `FirstSignInTest` | AD2 |
| 2FA recovery codes (show, regenerate, sign in with one) | VERIFIED | 2026-12-19, 1.0.6-beta.3 | none | AD3 |
| Turning 2FA off with password confirmation | VERIFIED | 2026-12-19, 1.0.6-beta.3 | `SecurityTest` (confirmation only) | AD4 |
| Passkeys: register, sign in, delete, confirm a password | VERIFIED | 2026-12-19, 1.0.6-beta.3, Chrome virtual authenticator | `FirstSignInTest`, `SecurityTest` | AD5 |
| Profile and password change | VERIFIED | 2026-12-19, 1.0.6-beta.3 | `ProfileUpdateTest`, `SecurityTest` | AD6 |
| Sessions: cookie flags, logout, expiry | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `AuthenticationTest` | AD7 |
| Login and password-reset throttling | VERIFIED | K31 (reset sender); 2026-12-19, 1.0.6-beta.3 (login) | `AuthenticationTest`, `PasswordResetTest`, `RateLimitPerRouteTest` | AD8 |
| Audit log page, actors and masking of secrets | PARTIALLY_VERIFIED | E7, K-items (single events) | `SensitiveParametersTest` | AD9 |
| Email verification of an administrator | VERIFIED | 2026-12-19, 1.0.6-beta.3, development log transport | `EmailVerificationTest` | AD10 |
| Security headers; Inertia devtools absent outside `local` | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `SecurityHeadersTest` | AD11 |
| Forgot-password response independent of the account | VERIFIED | K31 | `PasswordResetTest` | — |

#### Billing API

| Feature | Status | Existing IDs | Automated | New ID |
| --- | --- | --- | --- | --- |
| Billing systems and token creation (shown once, hashed, scoped) | VERIFIED | 2026-12-19, 1.0.6-beta.3 | `BillingSystemManagementTest`, `AuthenticationTest` | AP1 |
| Token revocation and expiry | VERIFIED | 2026-12-19, 1.0.6-beta.3 | `AuthenticationTest` | AP2 |
| Token IP/CIDR restriction behind a TLS proxy | VERIFIED | 2026-12-19, 1.0.6-beta.3 | `BillingSystemManagementTest`, `TrustedProxiesTest` | AP3 |
| Rate limits per token and per address | VERIFIED | 2026-12-19, 1.0.6-beta.3 | `AuthenticationTest`, `RateLimitPerRouteTest` | AP4 |
| Scopes | AUTOMATED_ONLY (sufficient) | — | `ScopeTest` | — |
| Isolation between billing systems | AUTOMATED_ONLY (sufficient) | — | `BillingSystemIsolationTest` | — |
| Idempotency keys | VERIFIED | R2 (§2.8) | `CreateServerTest` | — |
| Every write endpoint against a real Proxmox | VERIFIED | 2026-12-19, 1.0.6-beta.3, PVE 9.3.1; S1, R2 | API feature tests | AP5 |
| Root password fetched once, then `410` | VERIFIED | 2026-12-19, 1.0.6-beta.3 | `ServerOperationsTest` | AP6 |
| Console links | VERIFIED | R3 (§2.8), G8 | `ConsoleLinkTest` | — |
| Webhook delivery, signature, retries | VERIFIED | G14 | `WebhookDeliveryTest`, `WebhookEventsTest` | — |
| Webhook admin: test event, log, send again, secret | VERIFIED | G14; 2026-12-19, 1.0.6-beta.3 + b48be58a | `WebhookManagementTest` | AP7 |
| OpenAPI contract | NOT_APPLICABLE | — | `OpenApiContractTest`, `OpenApiSpecTest` | — |

#### Server management

| Feature | Status | Existing IDs | Automated | New ID |
| --- | --- | --- | --- | --- |
| Bulk creation: preview, run, retry a failed row | PARTIALLY_VERIFIED | 2026-12-20, 1.0.6-beta.5 | `BulkProvisioningTest` (13 cases) | SV1 |
| Bulk termination | AUTOMATED_ONLY | — | `ServerManagementTest`, `AdminAccessTest` | SV2 |
| Placement groups and their storages | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `PlacementGroupTest`, `NodePlacerTest`, `PlacementGroupManagementTest` | SV3 |
| OS templates allowed per package | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `PackageOsTemplateTest`, `PackageOsTemplateCatalogTest` | SV4 |
| Reinstall limits | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `ReinstallLimitTest`, `CatalogManagementTest` | SV5 |
| VMID reuse without the old server's data | VERIFIED | R1 (§2.8); usage on reuse 2026-12-18 | `CreateServerTest`, `LiveStatsTest` | — |
| Server search and global search (ADR 0062, 0063) | PARTIALLY_VERIFIED | 2026-12-20, 1.0.6-beta.5 | `ServerSearchTest`, `GlobalSearchTest` | SV6 |
| Operating systems and versions page (ADR 0026) | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `OperatingSystemManagementTest` | SV7 |
| *Check against a server* (os-release) | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `OsReleaseCheckTest` | SV8 |
| IP pools: generate, reserve, per-address MAC, search | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `IpPoolManagementTest`, `GenerateIpAddressesTest` | SV9 |
| Removing a node Proxmox no longer lists (ADR 0057) | VERIFIED | 2026-12-24 | `NodeRemovalTest` | SV10 |
| Deleting a node disk Proxmox no longer reports | AUTOMATED_ONLY | — | `StorageHealthTest` | SV11 |
| Console session limits (one per server, idle, cap) | VERIFIED | 2026-12-22, 1.0.8-beta.5 candidate | `deploy/console-proxy` `proxy.test.js` | SV12 |
| Create wizard: custom placement, maintenance node, inactive template | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `ServerManagementTest` | SV13 |
| Stuck task *Mark as failed* | VERIFIED | K8 | `StuckTaskTest` | — |
| Adoption and *Add to pool* | VERIFIED | K14, K21, T14 | `ServerManagementTest` | — |

#### Reports and monitoring

| Feature | Status | Existing IDs | Automated | New ID |
| --- | --- | --- | --- | --- |
| Capacity report | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `ReportsTest` | RP1 |
| Traffic and usage report of a period | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `ReportsTest` | RP2 |
| Inventory and operations reports, CSV export | PARTIALLY_VERIFIED | 2026-12-20, 1.0.6-beta.5 | `ReportsTest` | RP3 |
| CSV formula escaping | AUTOMATED_ONLY (sufficient) | — | `ReportsTest` | — |
| Usage history ranges and gap notes | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `UsageHistoryTest` | RP4 |
| Readings missed while the panel was down, recovered from RRD | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `UsageHistoryTest` | RP5 |
| RRD recovery limits (30 days, 50 per collection, retries) | AUTOMATED_ONLY | — | `UsageHistoryTest` | RP6 |
| *Disk space* per operating system | PARTIALLY_VERIFIED | U4 (Linux); FreeBSD 2026-12-18 | `DiskSpaceTest` | RP7 |
| Notification preferences and alert thresholds | PARTIALLY_VERIFIED | G14, T9; 2026-12-20, 1.0.6-beta.5 | `NotificationSettingsTest`, `AdminNotificationTest` | RP8 |
| Dashboard alerts, banner and bell | VERIFIED | A1, A2 | `AlertsTest` | — |

#### App Marketplace

| Feature | Status | Existing IDs | Automated | New ID |
| --- | --- | --- | --- | --- |
| Custom app in the recipe editor, draft and publish | VERIFIED | 2026-12-19, 1.0.6-beta.3, PVE 9.3.1 | `RecipeEditorTest` | MP1 |
| Trial runs of drafts and *Reset after trial* | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `AppTrialTest` | MP2 |
| Editing a bundled app in place, *Back to bundled version* | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `RecipeEditorTest`, `AppPackageTest` | MP3 |
| `.proxapp` install with diff, zip import and export | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `AppPackageTest`, `RecipeArchiveTest` | MP4 |
| Archive refusals (size, paths) | AUTOMATED_ONLY (sufficient) | — | `RecipeArchiveTest` | — |
| Paid apps and entitlements | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `AppEntitlementTest`, `AppEntitlementApiTest` | MP5 |
| *Choose systems* and unavailable apps with reasons | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `AppManagementTest` | MP6 |
| Custom guest scripts, manual and on events | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `CustomScriptsTest`, `CancelScriptTest` | MP7 |
| Guest script drafts and run logs | VERIFIED | AGENTS.md §10 *Guest scripts* (2026-12-09) | `GuestScriptsTest` | — |
| Masking secrets in app logs | PARTIALLY_VERIFIED | Windows run 2026-12-06 | `AppLogTest` | MP8 |
| App cancel and late finishes | VERIFIED | G11 | `AppCancelTest` | — |

#### Panel settings and interface

| Feature | Status | Existing IDs | Automated | New ID |
| --- | --- | --- | --- | --- |
| Every *Panel settings* category, applied without a restart | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `PanelSettingsTest` | PS1 |
| Branding: logos, favicon, colour, name | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `BrandingTest`, `BrandedMailViewsTest`, `ImageMetadataTest` | PS2 |
| Updates page and release channels (ADR 0061) | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `UpdatesTest` | PS3 |
| Help page and setup progress | PARTIALLY_VERIFIED | 2026-12-20, 1.0.6-beta.5 | `HelpPageTest` | PS4 |
| Turkish and English | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `LocaleTest`, `TranslationsTest` | PS5 |
| Default and Harbor parity, signed theme packages | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `ThemesTest`, `ThemeBuildTest` | PS6 |
| Narrow screens (phone, tablet) | VERIFIED | 2026-12-20, 1.0.6-beta.5 | none | PS7 |
| Unsaved-changes guard, pending visits, guide boxes | AUTOMATED_ONLY (sufficient) | — | Vitest | — |
| Error pages | AUTOMATED_ONLY (sufficient) | — | `ErrorPagesTest` | — |

#### Background work

| Feature | Status | Existing IDs | Automated | New ID |
| --- | --- | --- | --- | --- |
| Redis outage and reconnection | VERIFIED | 2026-12-20, 1.0.6-beta.5 | none | BG1 |
| Worker killed during a task | VERIFIED | 2026-12-20, 1.0.6-beta.4 | `StagedTaskTest` | BG2 |
| Scheduler stopped and restarted | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `UsageHistoryTest` | BG3 |
| `tasks:redispatch` of a lost job | AUTOMATED_ONLY | — | `StagedTaskTest` | BG4 |
| Retention and pruning | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `UsageAdminTest`, `AppLogTest`, `BackupScheduleTest` | BG5 |
| `moves:recheck` and `moves:release` | VERIFIED | 2026-12-20, 1.0.6-beta.5 | `ServerMoveTest` | BG6 |
| Webhook and mail retries | VERIFIED | G14 | `WebhookDeliveryTest` | — |
| Half-finished operations resumed or failed cleanly | VERIFIED | K16–K26, TM2–TM6 | pipeline tests | — |

### 20.2 New checks

Each line: **ID** — what to do → what to expect. *Needs:* what must exist first. Every
check also covers its refusals: a wrong value, a missing right or a second request at the
same time must fail with a readable message and change nothing.

#### Administration and security

- [x] **AD1** — Create an administrator under *Administrators* → audited `user.created`, the
  existing administrators get `new_admin` mail, the new one signs in and is led to set up
  2FA; a duplicate email is refused. *Needs:* Mailpit or SMTP.
  - **VERIFIED (development mail transport)** — 2026-12-18, 1.0.4-beta.4: administrator creation was audited without a password; duplicate email and weak password refused. The queued new-administrator notice was delivered to all three administrators after provisioning drained, using the log mail transport. External SMTP delivery remains a separate check. Automated: `PostAuditRegressionsTest`, `AdminNotificationTest`.
- [x] **AD2** — Turn on 2FA with an authenticator app → a wrong code is refused, the right
  code confirms it, the next login asks for a code, admin pages stay closed until it is given.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3: an independent RFC 6238 authenticator generated
    codes against a disposable administrator over the live Docker HTTP routes. Invalid enrollment
    and login codes returned 422; the valid enrollment and challenged login succeeded, and admin
    access changed from 401 during the challenge to 200 afterwards. U3 covers the mandatory setup gate.
- [x] **AD3** — Show the recovery codes, sign in with one, use the same code again, then
  regenerate → the code works once, the old set stops working after regeneration.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3: recovery codes were fetched over HTTP, the first
    login using one returned 204, replay returned 422, regeneration yielded a disjoint set,
    and an unused code from the old set returned 422. The disposable account was removed.
- [x] **AD4** — Turn 2FA off → the password is asked for first; with
  `PROXMOTION_REQUIRE_ADMIN_2FA=true` the next admin page leads back to the security page.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3: password-confirmed disable returned 200.
    A separate production-mode Docker PHP-FPM/nginx listener with required 2FA redirected
    a non-enrolled administrator to security (302), and an expired password confirmation
    blocked the disable route (423).
- [x] **AD5** — Register a passkey, sign in with it, confirm a password with it, delete it →
  each works; a deleted passkey no longer signs in. *Needs:* a browser with a platform or
  virtual authenticator.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3: a dedicated Chrome test profile with a CTAP2
    virtual authenticator performed the browser WebAuthn create/get operations and sent their
    real credentials to the live HTTP routes. Registration, passwordless admin sign-in,
    password confirmation and deletion succeeded, the database credential was removed, and
    the same authenticator's later sign-in was refused. The disposable account was removed.
- [x] **AD6** — Change the name, the email (verification asked again) and the password (the
  current one required) → saved; a wrong current password is refused.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3: wrong current password returned 422, valid change
    returned 302, and the name, new email, password hash and cleared verification timestamp were
    confirmed in MariaDB. Admin access returned 403 until email verification; explicit resend
    returned 202. The disposable account was removed. Automated: `ProfileUpdateTest`, `SecurityTest`.
- [x] **AD7** — On the native install: session cookies `Secure`, `HttpOnly`, `SameSite=Lax`;
  logout ends the session; an idle session expires after `SESSION_LIFETIME`; a password change
  ends the other sessions of that administrator.
  - **Prior partial evidence** — cookie flags through the TLS proxy (G8, U3). On 2026-12-19,
    1.0.6-beta.3, an independently authenticated second Redis session was rejected with 401
    after the disposable administrator changed its password. A separate production-mode Docker
    listener with a one-minute session lifetime also returned 401 after 65 seconds idle.
    A separate TLS proxy also confirmed `Secure`, `HttpOnly` and `SameSite=Lax` for its session
    cookie. Native idle expiry remains open.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5 (`29ff1c2f`): the published native
    archive installed on a disposable Debian 13 guest. HTTPS through its native nginx with a
    temporary trusted certificate confirmed Secure, HttpOnly and SameSite=Lax. Logout revoked
    admin access, a one-minute idle session expired after 65 seconds, and a password change
    rejected an independently authenticated session. The native guest was terminated.
    Chromium exposed cached admin data via Back after logout before PR #346. After the fix
    (`642c6fab`), Back returned the login page without the admin heading or server data.
- [x] **AD8** — Five wrong logins from one address behind the TLS proxy → `429` for that
  client only, keyed on the forwarded address from `TRUSTED_PROXIES`, never on the proxy's.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3: via a dedicated TLS nginx proxy trusted by a
    production-mode Docker panel, five wrong logins returned 422 and the sixth returned 429.
    The same login name from a different forwarded documentation-range address still returned
    422. The proxy used a temporary certificate trusted by the test HTTP client.
- [x] **AD9** — Open *Audit log* after a token creation, a cluster save, a DNS provider save, a
  root password reset and *Show details* of app outputs → each entry names the actor (user or
  token) and address; no secret, token, password or output value appears; filters narrow the list.
  - **PARTIALLY_VERIFIED** — single events checked during E7 and the K-items. On 2026-12-19,
    1.0.6-beta.3, token creation and API password retrieval produced audit records with the
    expected IP and only non-secret property keys; the still-existing API actor was recorded.
    The standalone audit log page and filters are not present in this release (the append-only
    audit trail and actor snapshots are planned in 1.1.0). The page-based assertion remains open.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: *Activity log* with filters and the actor
  of each entry; no secret in any entry. Finding, fixed: saving a cluster, a placement group or
  an OS template was not recorded (#431).
- [x] **AD10** — A new administrator whose email is not verified → verification mail, link
  works once, admin pages wait for it.
  - **VERIFIED (development mail transport)** — 2026-12-19, 1.0.6-beta.3: the unverified
    disposable account received 403 on admin routes. The resend endpoint returned 202, a signed
    link appeared in the development mail log, following it returned 204 and unlocked admin
    access (200). Repeating the link left the verification timestamp unchanged. External SMTP
    is a separate check. The disposable account was removed.
- [x] **AD11** — On the native and the Docker install: the security headers of
  `SecurityHeadersTest` are present through nginx, and `/_inertia/devtools/entries` answers
  `404` (devtools register only in `local`).
  - **Prior partial evidence** — 2026-12-19, 1.0.6-beta.3 (37b6c6e8), PVE 9.3.1:
    Composer and npm dependencies installed, Default assets rebuilt, workers, scheduler,
    Reverb, app and console proxy restarted. `/up` and `/login` returned 200, migrations
    were current, and a Debian 13 QEMU VM and an unprivileged Debian 13 LXC became active.
    All six baseline security headers matched through development nginx; HSTS was absent over HTTP
    as expected. Chrome displayed the Debian login prompts through noVNC and xterm.js, and
    the proxy logged two opened and closed sessions. Monaco rendered the YAML editor with
    editable text and 44 lines; private Reverb authorization returned 200 and the live server
    graphs populated CPU, RAM, network and disk figures. No CSP errors were observed on these
    browser pages. With the allowlist configured with a trailing slash, the allowed origin
    reached ticket validation (401 for a dummy ticket); an unlisted origin and a missing
    origin got 403. The local devtools route returned 200. A separate Docker PHP-FPM listener
    in production mode behind nginx returned 404 on the devtools route and the expected CSP on
    the login page; the dedicated TLS proxy returned the expected HSTS header. Native nginx
    remains open.
  - **GA hardening regression smoke** — 2026-12-19, 1.0.6-beta.3 with merged GA
    hardening through `b48be58a` (PRs #321–#329), PVE 9.3.1. Fresh npm dependencies,
    both Default and Harbor assets, app, workers, scheduler, Reverb, nginx and the
    console proxy were refreshed. The HTTP login returned 200 with all six enforced
    headers and the nonce-based CSP Report-Only header. The proxy ran in production
    mode with its origin allowlist: allowed origin with an invalid ticket → 401,
    unlisted or missing origin → 403. In a real Chromium browser, noVNC connected
    to the disposable QEMU guest, xterm.js connected to the unprivileged LXC guest,
    and live server CPU and network readings changed. The YAML and shell recipe
    editors and six guest-script editors rendered, including token coloring in the
    four populated guest editors. Harbor also rendered the YAML and guest-script
    editors with the expected token coloring. No browser console errors, warnings
    or CSP violations were captured across those pages. Default was restored.
    The development Redis returned PONG and the queue had no waiting jobs. A
    separate disposable production Compose Redis required authentication and its
    healthcheck passed. Native installation remains untested.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5 (`29ff1c2f`): the disposable native
    Debian 13 install served all six exact baseline security headers, HSTS and nonce-based
    Report-Only CSP through nginx over HTTPS; `/_inertia/devtools/entries` returned 404.
    The development panel applied the performance-index migration, rebuilt both themes and
    restarted services. Redis returned PONG. Earlier Docker and real-browser evidence above
    remains valid.

#### Billing API

- [x] **AP1** — Create a billing system and a token with two scopes → the secret is shown once
  and only its hash is stored; the token can use its scopes and gets `403` on the others.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3: real admin HTTP created a disposable billing
    system and token. The secret appeared once in the Inertia response and disappeared on
    refresh. MariaDB held the matching SHA-256 and the two intended scopes; catalog and server
    list returned 200, requests needing write or server-secret scope returned 403.
- [x] **AP2** — Revoke a token while a client polls with it; let another expire → both get
  `401` at once.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3: a working token was revoked through the admin
    HTTP endpoint and the next API poll returned 401. A second short-lived token returned
    200 before expiration and 401 afterwards. The disposable billing system was removed.
- [x] **AP3** — Restrict a token to one address behind the TLS proxy → the allowed client
  works; another client is refused; a forged `X-Forwarded-For` from an untrusted address does
  not help.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3: a documentation-range source address allowed
    through the trusted TLS proxy got 200, another got 403, and a direct request with a forged
    forwarded address from outside the trust boundary also got 403.
- [x] **AP4** — Exceed a token's rate limit through two php-fpm workers → `429` with
  `Retry-After`, counted in Redis across workers; repeated bad tokens from one address are
  throttled.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3: 135 requests with 16 concurrent clients through
    production-mode Docker nginx/php-fpm completed in 21.6 seconds (120 HTTP 200, 15 HTTP 429),
    and all throttled responses supplied `Retry-After`. Of 25 concurrent invalid-token requests
    from one other address, 22 got 401 and three got 429 with `Retry-After`.
- [x] **AP5** — With a real token, call each write endpoint once against the lab: power,
  reinstall, password reset, hostname, primary address, package change, rDNS, firewall and rule
  set, snapshots, backups, SSH keys, apps (install, action, upgrade, cancel, uninstall),
  entitlements, suspend and unsuspend → `202` with a task that succeeds; `409` while another task
  runs; `GET /tasks/{id}` reports the result.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3, PVE 9.3.1: direct billing API on a
    disposable Debian 13 VM returned 202 and a successful polled task for create, reboot,
    password reset, hostname, primary address, resource change, firewall and ruleset, SSH keys,
    suspend, unsuspend, snapshot create/rollback/delete, backup create/restore/delete and
    reinstall. A concurrent password reset while create was busy returned 409. The rDNS
    update returned 200 as defined by its API. A disposable paid Linux app then installed,
    ran an action, cancelled a running action, upgraded and uninstalled (202 followed by their
    expected installation/run states). An install without a right returned 422, granting the
    right returned 201 and revoking returned 200 without removing the installed app. Earlier
    S1 covers API termination. These synchronous entitlement operations use their API-specific
    status codes.
- [x] **AP6** — Reset a password through the API and fetch it → returned once, then `410`;
  without `servers:secrets` → `403`.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3, PVE 9.3.1: the reset of a disposable Debian 13
    VM returned 202 and its task succeeded. The token without `servers:secrets` got 403, the
    full-scope token fetched a password once with 200 and `Cache-Control: no-store`, then got 410.
    No password value was retained in the verification evidence.
- [x] **AP7** — In *Billing systems*: send a test event, read the delivery log, *Send again*,
  disable an endpoint, replace the secret → the receiver sees the test event, a disabled
  endpoint gets nothing, the new secret signs the next delivery.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3 + `b48be58a`, PVE 9.3.1. The regression
    from the Guzzle upgrade (streaming handler rejected cURL options) was fixed in
    [PR #321](https://github.com/proxmotion-devs/proxmotion/pull/321). The fixed candidate
    delivered a 32 MiB receiver response without increasing PHP's reported allocator peak.
    On merged main the full live administrator workflow passed: creation and one-time
    secret reveal, test event HTTP 200 with independently verified HMAC, successful
    delivery log, redelivery with the same event ID, secret rotation (only the new
    secret validated the next event), and disabling the endpoint. A real reboot task
    on the disposable API guest succeeded while disabled without creating a delivery.
    The receiver, endpoint and administrator were removed; the test token was revoked.

#### Server management

- [x] **SV1** — *Bulk create* ten servers with a package: preview, then submit; make one row
  fail (hostname taken or pool empty), fix it and *Retry* that row; start a second batch on the
  same cluster → the preview matches the result, the failed row retries alone, the second batch
  waits, no VMID or address is shared.
  - **PARTIALLY_VERIFIED** — 2026-12-20, v1.0.6-beta.5: live admin bulk-create preview
    returned 200 and showed only three placeable IPv4 addresses for ten requested servers.
    The ten-row submission, failed-row retry and concurrent-batch assertions need additional
    eligible test addresses. Automated: `BulkProvisioningTest`.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1: five servers in one batch,
  spread over both clusters as the preview said (*four addresses fit*); the row without an
  address failed with that reason and passed on *Retry* once one was free. Of a second batch
  started meanwhile, the server for the busy cluster waited until the first batch's was ready: no two
  creations of a cluster overlapped. No VMID or address was given twice. Ten rows were not tried, for
  want of addresses.
- [x] **SV2** — *Bulk terminate* five servers, one of them busy → hostnames confirmed, the busy
  one refused, the others terminated and audited one by one.
  - **AUTOMATED_ONLY** — `ServerManagementTest`.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1: five servers, a wrong phrase
  refused; the one restarting was skipped and recorded, the other four terminated and audited one
  by one.
- [x] **SV3** — A package with a placement group of one node and one storage → its servers
  land only there; a node of the group in maintenance is skipped; deleting the group while the
  package names it is refused.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, PVE 9.3.1: a dedicated group named
    one node and one storage. Deletion was refused while assigned to the test package, API
    create returned 422 while the node was in maintenance, and a real successful provision
    used the exact selected node and storage. Fixtures were cleaned up.
- [x] **SV4** — A package allowing two OS templates → the wizard, `GET /os-templates?package=`,
  API create and reinstall offer or accept only those two; another one gets `422`.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, PVE 9.3.1: Chromium's create wizard
    offered exactly Debian 13 and Ubuntu 24.04 LTS for the test package. The direct catalog
    returned those two UUIDs; a third Linux template returned 422 for both create and reinstall.
    Two allowed templates were used for a real provision and reinstall.
- [x] **SV5** — Reinstall limit 1 per day on the package; a server with its own limit → the
  second API reinstall gets `409 reinstall_limit_reached` with `available_at`; the server's own
  limit wins; the admin reset allows the next one.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, PVE 9.3.1: a first real reinstall
    succeeded, a second was rejected with `409 reinstall_limit_reached` and `available_at`.
    An administrator-set server limit of zero overrode the package limit of one. A limit of one
    allowed one reinstall and refused the next; the admin reset allowed another successful
    reinstall. Disposable guests were terminated and their API tokens revoked.
- [x] **SV6** — Search for a server by hostname, address, UUID, VMID and external id, with `%`
  and `_` typed, and open results with the keyboard → right matches, wildcards literal,
  terminated servers as designed, answers within a second at 100+ servers.
  - **PARTIALLY_VERIFIED** — 2026-12-20, v1.0.6-beta.5: live admin hostname and
    address searches returned the correct disposable guest. UUID search returned no result;
    PR #347 (`82123ac4`) adds escaped UUID matching for terms of eight or more hex/hyphen
    characters. On `7288acd9`, direct HTTP verified full and prefix UUID, VMID, external ID,
    global UUID and literal wildcard searches; the two-digit query returned zero matches.
    Requests took 3.5–3.7 s with four active guests on Docker Desktop. Keyboard navigation,
    terminated filtering and 100+ active-server timing remain open. Automated:
    `ServerSearchTest`, `GlobalSearchTest`.
  - **PARTIALLY_VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: UUID (also in capitals, fixed in
  #430), VMID, hostname, address and literal wildcards again. Keyboard navigation and 100+
  servers remain open.
  - **PARTIALLY_VERIFIED** — 2026-12-23, 1.0.8-beta.7 candidate: UUID, prefix, VMID, external ID, address and literal wildcards in 0.6–2.2 s on
  Docker Desktop, terminated servers only when asked for, a result opened with the arrow keys and
  Enter. Open: the time of a search with 100+ servers.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7: 98 active servers on a native install: the server
    list and the search in the header answered in 0.04–0.1 s for hostname, UUID, VMID and literal
    wildcards. With 110 more on the Docker Desktop development stack 1.3–4.4 s. A result was opened
    with the arrow keys and Enter.
- [x] **SV7** — On the OS templates page: add a system and a version, map a template through
  the form, delete an unused version → the confirmation shows how many apps lose it, and the audit names them.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5: Chromium created a disposable system
    and two versions, mapped an inactive panel template to a real Proxmox template, and
    confirmed that deleting the unused version affects one app. The audit recorded the app's
    name and administrator. The synthetic OS, versions and template mapping were removed.
- [x] **SV8** — *Check against a server* on a template with an active server → the server's
  `/etc/os-release` shown next to the template; nothing saved.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, PVE 9.3.1: the real active Debian 13
    guest returned `/etc/os-release` via the admin endpoint; the distribution and version
    matched the template and its saved values and update timestamp remained unchanged.
- [x] **SV9** — On an IP pool: generate addresses, reserve one, set a MAC on another, search
  with `%` → the reserved address is never allocated, the MAC reaches `net0`, the search is literal.
  - **Prior partial evidence** — pools in daily use; reservation and MAC open.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, PVE 9.3.1: an inactive documentation-range
    pool generated five usable addresses. A create naming a reserved address was refused with
    422, and the reserved address stayed unassigned. An address with a per-address MAC was
    assigned to a real guest, and Proxmox's `net0` carried that MAC. A `%` search matched
    literally. The fixtures were removed.
- [x] **SV10** — A node leaves its cluster → *Not reported*; *Delete* is refused while a live
  server is on it and allowed after; a later sync restores it if Proxmox lists it again.
  *Needs:* a disposable node (the current lab must be kept).
  - **AUTOMATED_ONLY** — `NodeRemovalTest`.
  - **VERIFIED** — 2026-12-24, PVE 9.3.1, on a disposable nested two-node cluster: a switched-off node
    stayed *offline* and was not removable; after `pvecm delnode` it became *Not reported*, and *Delete*
    was refused while its adopted server was live. Finding, fixed: that server could not be terminated
    (`hostname lookup … failed`), so the node could never be deleted either; a server whose node has
    left the cluster can be terminated now. Then the node was deleted, and once it had joined again the
    sync restored the same record with its storage.
- [x] **SV11** — Detach a physical disk from a node → the disk is kept as not present until an
  administrator deletes it. *Needs:* a node disk that can be detached.
  - **VERIFIED** — 2026-12-24, PVE 9.3.1, with a disk made by the kernel module `scsi_debug` on the
    standalone node: listed after a sync, *Delete* refused while Proxmox reported it; once detached it
    stayed as not present over two syncs, until it was deleted.
- [x] **SV12** — Open a second console for a server while one is open, leave one idle for 15
  minutes, keep one open past 60 minutes → the limits close them as designed.
  - **VERIFIED** — 2026-12-20 and 2026-12-22, PVE 9.3.1. On v1.0.6-beta.5, two real noVNC browser tabs
    opened for one disposable guest; the first disconnected and the second remained connected.
    After the default idle interval, both unattended tabs displayed “Disconnected after inactivity.”
    On the 1.0.8-beta.5 candidate, a console in use closed with “Session expired” after an hour. Automated:
    `deploy/console-proxy` tests.
- [x] **SV13** — The create wizard with custom resources on a single node in maintenance and a
  storage not marked *Use for servers*, and with an inactive template → created where chosen,
  the capacity note warns when it does not fit, the server is a test server.
  - **Prior partial evidence** — many creates through the wizard (G3); these choices open.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, PVE 9.3.1: the wizard's capacity note warned
    for an oversized custom server. A custom server with an inactive template was then created
    on a single node in maintenance and a storage not marked *Use for servers*. It became
    active there as a test server. The node and storage flags were restored and the guest
    terminated.

#### Reports and monitoring

- [x] **RP1** — *Reports → Capacity* for a location → node, storage and pool figures match
  Proxmox and the placement's free capacity after over-commit.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, PVE 9.3.1: four nodes, five storages and four
    IP pools on the capacity report matched live Proxmox sizes, the placement's free capacity
    after over-commit, and the pool counts in MariaDB.
- [x] **RP2** — *Traffic* for the current period → per-server bytes match `traffic_periods` and
  the period follows the reset day.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5: the period followed the configured reset day.
    The 100 rows on the page and all 293 per-server rows of its CSV matched `traffic_periods`
    in MariaDB.
- [x] **RP3** — *Inventory* and *Operations* for 7, 30 and 365 days, each table as CSV → the CSV
  has the page's filters, opens in a spreadsheet, formula-like text stays text.
  - **PARTIALLY_VERIFIED** — 2026-12-20, v1.0.6-beta.5: the *Operations* page for 7, 30 and
    365 days and the *Inventory* page linked CSVs carrying the page's filter. Each of the 15
    tables parsed as quoted CSV (`text/csv`, UTF-8) with one column count per file and the
    page's rows plus its total row. Formula-like failure text was escaped in all three ranges.
    Opening the files in a spreadsheet application remains open. Automated: `ReportsTest`.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: all 17 tables of the four reports and two
  with a billing system named `=1+1` opened in LibreOffice Calc 26.8: one sheet each, numbers as
  numbers, no cell became a formula.
- [x] **RP4** — The *Usage* tab over a day, week, month and year on a server with a reinstall and
  a move → one series, gaps marked with their reason.
  - **Prior partial evidence** — fb14 ranges and gap notes, 2026-12-18.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5: Chromium showed all four ranges for a guest
    that had been reinstalled and moved, as one ordered series without duplicate points.
    The ranges of a guest with recovered readings marked those gaps with their reason (*paused*).
- [x] **RP5** — Stop the scheduler and workers for two hours, then start them → the gap is
  recorded and filled from Proxmox's RRD; traffic counters do not change.
  - **VERIFIED** (2026-12-20, 1.0.6-beta.5, PVE 9.3.1) — the development scheduler and worker
    were stopped from 20:11 to 22:11 UTC with one running guest. The first collection after the
    restart recorded one interruption for the gap (20:15–22:15) and recovered it from RRD:
    24 samples on the five-minute marks filled the hour rollups (12 in 21:00). No task or job was
    left behind. The month's traffic still equalled the day rollup: the counter delta of the gap
    was added once, to the first hour after the restart, never doubled or lost. RRD recovery
    fills averages only, so the gap's bytes are not spread over its hours.
  - Prior partial evidence — the TM2 gap was recorded and filled by an explicit repair.
- [x] **RP6** — More than 50 guests to recover, and a gap older than 30 days → 50 per
  collection, retries after 15 minutes and 6 hours, nothing older than 30 days. *Needs:* S2's
  guests.
  - **AUTOMATED_ONLY** — `UsageHistoryTest`.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: 110 guests and a gap of 40 days: one range
    of 30 days each, 50 repairs per collection, the next try after 15 minutes and then after 6
    hours. Finding, fixed: about every second repair found the start gate still closed and waited
    for the next collection (#450).
- [x] **RP7** — *Disk space* on Linux, FreeBSD and Windows guests → one system disk against its
  allocation; other volumes listed apart.
  - **PARTIALLY_VERIFIED** — Linux (U4) and FreeBSD (2026-12-18). Windows deferred.
  - **VERIFIED** — 2026-12-24, 1.0.9-beta.1, PVE 9.3.1, Windows Server 2022: `C:\` with the size and use of
    `Get-Volume`, *System Reserved* listed apart.
- [x] **RP8** — Untick an event under *Settings → Notifications*, trigger it and another →
  only the ticked one mails; a repeat is throttled; a changed threshold on *Panel settings*
  raises or clears the alert.
  - **Prior partial evidence** — delivery in both languages (G14), storage alert (T9).
  - **PARTIALLY_VERIFIED** — 2026-12-20, v1.0.6-beta.5: a disposable administrator with one
    event ticked received only that event; the unticked one sent nothing, and a repeat was
    throttled. A live node-memory alert was raised and cleared when the threshold was set
    directly to 1 % and back. The form allows 50–100 % and the lab nodes use about 7–9 %, so
    crossing the threshold from the form remains open.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7, PVE 9.3.1: a node filled to 58 % of its memory raised
    the alert once the form's threshold was 50 %, and it went away at 85 %. 49 % is refused.

#### App Marketplace

- [x] **MP1** — Create a custom app in the editor, go through the five tabs, save a draft and
  publish it → the draft remains hidden from the Marketplace until published; publication
  validates it, records an audit diff and makes the version available on the selected systems.
  The administrator can deactivate it afterwards (ADR 0018 §3).
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3, PVE 9.3.1: Chrome opened all five editor tabs
    without console errors. Live admin HTTP created, saved, validated and published a
    disposable draft; the API catalog hid it before publication, offered it afterwards on
    the selected Debian 13 system and hid it again after deactivation. The draft save and
    publication both recorded audit diffs. A published custom app also installed successfully
    on a disposable Debian 13 guest via the billing API.
- [x] **MP2** — Try the draft on a test server, read its log, *Reset after trial* → the trial
  runs a frozen copy, is hidden from the API, the reset rolls back to `trial base`.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, PVE 9.3.1: a real `trial base` snapshot was
    taken before the trial. The trial installed the frozen copy, not a later edit of the
    draft. Its log was readable on the admin page. The trial and the test server stayed
    hidden from the billing API (404). *Reset after trial* rolled back to `trial base`,
    removed the guest's marker file and was audited.
- [x] **MP3** — Edit a bundled app in place, install a newer package of it, compare, then *Back
  to bundled version* → `-local.N` versions, the new bundled version stored unpublished.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5: a synthetic bundled app was edited in place
    and published as a `-local.N` version. A newer package of it was stored without being
    published or replacing the local version. The editor compared both, and *Back to bundled
    version* restored the package's version.
- [x] **MP4** — Export a version as zip and import it as a new custom app; install a package
  that changes a version in use → import works; the in-use version is not replaced.
  - **Prior partial evidence** — package installs with a diff (G11).
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, PVE 9.3.1: an invalid package was refused
    with 422. A version exported as zip was imported as a new custom draft. A package changing
    a version installed on a real guest was refused, and the installed version's checksum was
    unchanged. The fixtures were removed.
- [x] **MP5** — Make a lab copy of an app paid: install without a right, grant it from the
  server page and the API, revoke it → refused without, allowed with, the installed app kept.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, PVE 9.3.1: a lab copy of an app made paid was
    refused with 422 without a right. A grant from the server page allowed it; after a revoke,
    an API grant allowed it again. Revoking left the real installed app in place, and its
    uninstall succeeded.
- [x] **MP6** — Tick and untick systems with *Choose systems* → the server page lists the app or
  greys it with the reason; the API catalog follows.
  - **Prior partial evidence** — systems ticked through a helper during G11.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5: an unticked system hid the app from the API
    catalog, and the server page showed the reason. A ticked system offered it in both.
    Repeated ticks and unticks followed at once.
- [x] **MP7** — A custom script marked manual and one on `provisioned` and `addresses_changed`
  → the manual one is offered under *Run script*, the others run after the fixed script and
  are logged; the API cannot run them.
  - **Prior partial evidence** — stopping custom scripts on Linux, FreeBSD and Windows
    (2026-12-09 to 2026-12-11).
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, PVE 9.3.1: only the published manual script
    was offered under *Run script*, and its real run was logged. Scripts on `provisioned`
    (a real reinstall) and `addresses_changed` (*Apply again*) ran after the fixed script,
    both logged. The billing API could not run them.
- [x] **MP8** — A Linux app with a secret input and a secret output → neither appears in the
  stored log.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3, PVE 9.3.1: a disposable Debian 13 app installed
    through the API, emitted its generated fixture secret input and secret output, and the
    recorded app log existed with both values absent. The secret output was available through
    the full-scope API, with no secret value retained in the verification evidence.

#### Panel settings and interface

- [x] **PS1** — Save every category of *Panel settings* with a valid and an invalid value → the
  invalid one is refused with its field; the valid one takes effect in the web process and in
  queued jobs without a restart.
  - **Prior partial evidence** — single settings during A3, G4 and G9.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5: all eight editable categories saved a valid
    value and refused an invalid one with its field; the web process used the new values at
    once. The environment category is read-only. A long-running worker that was never
    restarted sent a real queued test mail with the new brand name. All settings were restored.
- [x] **PS2** — Upload a PNG, JPEG and WebP logo, a dark logo and a favicon, try an SVG, pick a
  colour close to the warning amber → SVG refused, metadata stripped, the warning shown; the
  name reaches page titles, mail and the console page with the support contacts.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5: PNG, JPEG and WebP logos were served with
    their metadata removed; a dark logo and a favicon were uploaded; an SVG was refused with
    422. Chromium showed the amber-colour warning and the name in page titles. The signed
    console page showed the name and the support contacts, and a real queued mail carried
    the name.
- [x] **PS3** — The *Updates* page on a beta install, with `PROXMOTION_CHANNEL` set and unset
  and GitHub unreachable → the inferred channel, the override, a readable error; `updates:check`
  alerts once per version.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5: unset, the channel was inferred as beta.
    `PROXMOTION_CHANNEL=stable` (compose override) was shown as stable and configured. With
    the GitHub API pointed at an unreachable address, the check failed in 7 s with a readable
    alert and toast. Two real checks with the version set back to 1.0.6-beta.4 announced
    1.0.6-beta.5 once and sent exactly one mail, in the recipient's language. Everything was
    restored.
- [x] **PS4** — *Help* on a fresh install → setup steps unticked, ticked one by one as they are
  done; guide links follow the documentation address.
  - **PARTIALLY_VERIFIED** — 2026-12-20, v1.0.6-beta.5, disposable fresh install (SQLite):
    *Help* started with all six steps unticked. Creating a location, a package and a billing
    system ticked their steps. A documentation address saved on *Panel settings* became the
    target of the guide link. The cluster, IP pool and OS template steps need a real Proxmox
    on a fresh install and remain open. Automated: `HelpPageTest`.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1: on a fresh native Ubuntu 24.04
  install the location, cluster, IP pool and OS template steps were ticked one after the other,
  with a token made for it on a real node.
- [x] **PS5** — Switch the language per administrator → kept across sessions; pages, toasts,
  validation and error pages in that language; mail in the recipient's language.
  - **Prior partial evidence** — mail in both languages (G14).
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, disposable fresh install: switching to
    English stored the locale; pages, a toast, validation and the 404 page were English. A
    second administrator kept Turkish. The new-administrator mail reached each recipient in
    their own language. Finding: after signing out and in, the panel kept the sign-in page's
    language; fixed in [PR #359](https://github.com/proxmotion-devs/proxmotion/pull/359) and
    verified after a rebuild.
- [x] **PS6** — Activate Harbor and walk every admin page and flow (wizard, server tabs, console,
  editor, reports); install a signed `.proxtheme`, then an unsigned or changed one → the same
  features as Default; unsigned or changed packages refused.
  - **Prior partial evidence** — activation and layout (R4 §2.8).
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, disposable fresh install and the development
    panel: 30 admin and settings pages rendered in Harbor without script errors. On real
    servers, the wizard, all seven server tabs and the noVNC console worked in Harbor. The
    editor and both consoles were covered by the GA smoke. A signed `.proxtheme` (extending
    Default) was inspected, installed, activated, served its CSS and uninstalled. Unsigned
    and changed copies and a wrong digest were refused. Findings: the guide's example extending Harbor
    cannot be packed, because packages refuse Harbor's SVG asset; PHP's default 2 MB upload
    limit refused the 2.3 MB package until raised.
- [x] **PS7** — Use the dashboard, server list, server page, wizard and console at 375 px and
  768 px in both themes → readable, every action reachable.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5 + PR #360: no page was wider than the viewport
    at 375 and 768 px in either theme. Checked pages included the dashboard, server list,
    wizard, clusters, IP pools and settings pages. A real IPv6-only Debian 13 guest was created
    through the wizard at 375 px. All seven server tabs and the connected noVNC console, scaled
    to the width, were clean in both themes. Finding: Harbor at 375 px was up to 714 px wide on
    table pages; fixed in [PR #360](https://github.com/proxmotion-devs/proxmotion/pull/360).
    The disposable guest was terminated.

#### Background work

- [x] **BG1** — Stop Redis for two minutes while a staged task runs, the scheduler works and a
  server page shows live figures → readable errors meanwhile; after Redis returns the task
  finishes or fails cleanly, nothing runs twice, no lock is left.
  - **Prior partial evidence** — 2026-12-19, 1.0.6-beta.3, PVE 9.3.1: Redis was stopped for
    121 seconds during a running staged backup. The API returned 500 during the outage;
    a production-mode web request timed out. After Redis and the worker returned, the task
    succeeded, one backup was recorded and no task occupancy remained. The readable browser
    error assertion remains open.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5 (`29ff1c2f`, includes PR #337):
    during a further controlled Redis outage, an authenticated Chromium server page showed
    the readable temporary-unavailability message. HTTP returned 503, `Retry-After: 15`, in
    about 10.5 seconds. Redis recovery restored the server page and live usage. The earlier
    staged-backup recovery remains valid.
- [x] **BG2** — Kill the worker (`SIGKILL`) during a create and during a backup → the job is taken
  up again after `retry_after` or by `tasks:redispatch`; no Proxmox action is repeated.
  - **Prior partial evidence** — a lost settlement job recovered (TM2).
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.4, PVE 9.3.1: SIGKILL during the saved
    clone UPID and again during the saved backup UPID. After worker restart both tasks succeeded;
    seven distinct create steps and two backup steps were recorded, with one successful clone
    and one successful vzdump in Proxmox history, one archive record and no open task.
- [x] **BG3** — Stop the scheduler for an hour and start it → missed runs caught up without a
  burst; usage checkpoints, backup windows and redispatch behave as designed.
  - **Prior partial evidence** — scheduler cadence (U2) and the usage checkpoint of 2026-12-18.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, PVE 9.3.1: following a scheduler
    outage that exceeded the planned hour (about 5 h 39 min), checkpoints resumed, three
    paused usage ranges totaling 1,020 server-minutes were recovered, and an overdue undispatched
    reboot succeeded once. The expired backup window was skipped. A separate brief scheduler
    pause in an open due window produced one real scheduled backup on restart; an explicit
    second `backups:schedule` run queued zero. Temporary scheduling settings were restored.
- [x] **BG4** — Remove a queued task's job from Redis → republished after a minute of grace and
  claimed once.
  - **VERIFIED** — 2026-12-19, 1.0.6-beta.3, PVE 9.3.1: while the worker was stopped, exactly
    one Redis payload for a queued reboot on a disposable API VM was removed. After the worker
    restarted, scheduled redispatch recovered the task in 103 seconds and it succeeded.
    Replaying the original generation left the claim, timestamps and steps unchanged.
- [x] **BG5** — On a database with history, after `model:prune` and `backups:prune` → usage
  samples older than 48 h, webhook deliveries older than 30 days, app and guest script logs and
  resolved violations older than 90 days gone; rollups kept 35 and 400 days.
  - **Prior partial evidence** — 2026-12-19, 1.0.6-beta.3, dedicated development MariaDB:
    real `model:prune` ran against dated fixtures inside a transaction that was then rolled
    back. All 21 assertions passed: sample, hourly/daily rollup, webhook, app and guest log
    retention; old resolved versus open violations; and old ordinary/recorded move task removal.
    Recent tasks and tasks linked to settling/unrecorded moves or errored servers survived.
    `backups:prune` remains open.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5 + PR #345 (`52d91ada`), PVE 9.3.1:
    a retained real archive was invisible to the pool-limited token after termination but present
    in a privileged storage listing. The fix kept both its database row and archive when
    absence could not be confirmed. A one-day policy queued zero for the recent archive; after
    aging only that fixture, the command queued one, and the worker removed its row and physical
    archive with a temporary exact unused-VMID `VM.Backup` grant. The grant and policy were
    restored. The previous 21 `model:prune` assertions remain valid.
- [x] **BG6** — A failed move still settling → `moves:recheck` resolves it within ten minutes;
  `moves:release` refuses before an hour and is audited after.
  - **Prior partial evidence** — TM1, TM2.
  - **VERIFIED** — 2026-12-20, v1.0.6-beta.5, PVE 9.3.1: disposable synthetic
    settling-move records referenced a real source VM and confirmed an absent target through
    Proxmox. `moves:release` refused before an hour; after aging the fixture to 61 minutes it
    released the reserved VMID and address and recorded one audit event. Scheduled
    `moves:recheck` cleared a separate settling fixture and reservation in under ten minutes.

### 20.2a Roles and permissions (1.1.0, ADR 0067)

New checks for the access-control work. They are not in the 20.3 totals yet; each later 1.1.0
PR adds its own.

- [x] **AC1** — After upgrading a panel with several administrators, every one of them is an
  Owner and can still do everything. `proxmotion:install` on an empty database makes the first
  administrator an Owner. An administrator created on *Administrators → New* is refused every
  admin page (403) until a role is given. Automated: `AccessGrantsTest`.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: a new administrator opens only *Help*,
  every other admin page answers 403; existing ones are Owners.
- [x] **AC2** — With a role holding only *View servers* and *Start*: the server list and a server
  page open, *Start* works, *Stop*, *Reinstall* and *Terminate* answer 403, a made-up server
  UUID answers 403 for *Stop* (no record lookup) and 404 for *Start*. Automated:
  `RoutePermissionsTest`.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: every power and server action allowed or
  refused by its own permission, before the record is looked up.
- [x] **AC3** — The search panel lists only kinds of records and pages the administrator may
  view; the live statistics of a server page are refused without *View servers*. Automated:
  `AccessGrantsTest` (channel).
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.
- [x] **AC4** — On *Administrators*, an Owner gives a new administrator a role, one allowed
  and one denied permission; the menu and pages follow at the next request. A manager without
  *Terminate servers* cannot give a role or override that holds it, nor change an Owner or
  themself. Automated: `UserManagementTest`.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.
- [x] **AC5** — *Disable* signs the administrator out of an open browser at the next click and
  refuses their sign-in with the same message as a wrong password; *Enable* lets them back.
  *End sessions* signs out every browser; *Reset 2FA* asks for setup at the next sign-in. The
  last active Owner cannot be disabled or lose the role. Automated: `UserManagementTest`.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: the last Owner only by the automated test.
- [x] **AC6** — On the *Roles* tab, create, copy, edit and delete a role in Turkish and English,
  in Default and Harbor and on a phone; a role with administrators cannot be deleted, the Owner
  role cannot be edited. Each change is audited.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.
- [x] **AC7** — Give an administrator a scope of one location without one of its nodes, and
  check it in both themes and on a phone:
  - Lists, search, dashboard figures, alerts and reports (with their CSV files) show only what
    is inside the scope. Records outside it answer 404 when opened directly, including server
    stats and the live channel.
  - A node added to the location later appears without any change to the scope.
  - The access dialog's preview counts match what the administrator then sees.
  - Automated: `ResourceScopeTest`.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: also a node added later, the preview
  counts and Harbor on a phone.
- [x] **AC9** — On *Activity log*, in both themes, both languages and on a phone: an
  Auditor scoped to one node sees their own entries and that node's, not others'; filters by
  text, action prefix (`server.`), result, source and dates narrow the list; *Export CSV*
  downloads the same entries and is itself recorded. Sign-in, sign-out, a wrong password and a
  refused page appear once each; renaming a server leaves older entries with the old name.
  Automated: `ActivityLogTest`.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.
- [x] **AC10** — Under *Settings → Appearance*, in both languages and on a phone: choosing
  Harbor switches only that administrator's pages (another browser signed in as someone else
  and the sign-in page keep the panel's theme); *Same as the panel* switches back; with
  `PANEL_THEME_FORCE_DEFAULT=true` everyone gets Default; removing a chosen theme package
  returns its users to the panel's theme. Automated: `UserThemeTest`.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: removing a chosen theme package only by
  the automated test.
- [x] **AC8** — Email notifications reach only administrators who see what they are about and
  hold the permission to view it: a failed task on an out-of-scope server, an unreachable
  cluster, or a panel update for someone without *Manage updates*. A limited administrator
  cannot create a location, place a server on an out-of-scope node or group, or move a server
  there.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1.

### 20.2b Panel backups, updates and recovery (1.0.7 and 1.0.8, ADR 0068–0070, 0072)

These and the checks of 20.2c–20.2e are not in the 20.3 totals.

- [x] **PB1** — On *Panel backups*: back up now, check, test restore and download, each with
  progress and an audit entry. A user without the permission gets 403, an expired or copied
  download link is refused. Automated: `tests/Feature/PanelBackups`.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate. Finding, fixed: a test restore failed on
  every panel with servers (#424).
- [x] **PB2** — Daily, weekly and monthly panel backups run once in their window on a panel that
  keeps running for days; old ones are pruned; a failed one is mailed and shown in the bell.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: the moments of several days by moving the
  schedule, one failure mailed and shown once.
- [x] **PB3** — Copies to an S3 target and to an SFTP server; a full or unreachable target fails
  only the copy.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: versitygw and OpenSSH.
- [x] **PB4** (2026-12-22, 1.0.8-beta.4, two native Debian 13 installs) — Restore a backup on **another, freshly installed host** with
  `PROXMOTION_BACKUP_KEY` and `APP_KEY` of the first: administrators sign in, stored secrets
  decrypt, Proxmox connections work. With a wrong backup key it is refused; with another
  `APP_KEY` the panel says so before anything is replaced.
- [x] **PB5** (2026-12-22, 1.0.8-beta.3 ↔ beta.4 and a build of the fix below) — `proxmotion
  rollback` to the previous release and `proxmotion restore <archive>` on a native host and with
  `--compose`; both also with the panel down. Also upgraded and rolled back twice in a row (what
  was added in between stayed) and a rollback killed during the restore, finished by the same
  command. Findings, fixed: the restore left the newer schema in place in production, a fresh
  install's first pre-update backup was not found, and a second rollback took the first
  upgrade's backup (ADR 0070 §4).
- [x] **PB6** — An upgrade interrupted during download, migration and service restart (process
  killed, host rebooted) is finished by running it again, or rolled back. No data is lost.
  Partial (2026-12-22, native Debian 13, 1.0.8-beta.3 → beta.4, `kill -9`): cut during the
  download, the panel stayed open on the old release. Cut inside a migration, the next run
  stopped at *already exists*; `proxmotion rollback` brought the old release and its data back
  and the upgrade then passed. Findings, fixed: the next run waited silently for the killed
  one's lock (up to 15 minutes), and backed up the half-migrated database, which the rollback
  then chose and the old release refused. Open: a cut during the service restart, a host reboot.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7: on a native install a `kill -9` during the restart of
    the services and a reboot of the host in the middle: the panel stayed in maintenance, the second
    run finished in seconds, nothing was lost. On a Compose install an upgrade cut after 14 s was
    finished by running it again, and a rollback worked. The images came from a local registry.
- [x] **PB7** — *Updates*: the preflight names each failing check; the command shown works as it is.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: seven failing checks named one by one.
- [x] **PB8** — With a test SMTP mailbox, confirm and audit a recipient change. Verify the
  SHA-256 and size of manual and scheduled encrypted attachments and restore one on a test host.
  Check that neither key travels by mail, safety backups stay local to configured storage targets,
  and oversized archives get one notice. Check the log mailer skips delivery, an SMTP outage
  opens a safe error after retries and *Send again by email* resolves it in every theme.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.6 candidate with Docker Compose and a test SMTP
  server: a manual and a scheduled attachment were identical to the archive, and one put back in
  place of the local file restored the panel. Three attempts over six minutes, then the error,
  closed by *Send again by email*, which was pressed in all three themes. A changed recipient cancelled the waiting mail.
- [x] **HA1** (2026-12-22, both systems, 1.0.8-beta.3) — `install.sh --with-agent` on Debian 13 and Ubuntu 24.04: unit active, socket
  `root:proxmotion 0660`, refused to other users; a panel without the agent shows the command.
  - **VERIFIED** — 2026-12-23, native Debian 13: 1.0.7 upgraded with its own command, and an install
    without the option, get no agent; an agent that is there stays, `--without-agent` removes it and
    `--with-agent` brings it back. Finding, fixed: 1.0.8-beta.2 to beta.7 installed it everywhere (#452).
- [x] **HA2** (2026-12-22, beta.3 to beta.4 on Debian 13 and Ubuntu 24.04) — *Install* on *Updates* from 1.0.8-beta.3 to the next signed release: typed version
  and password asked, progress survives a reload and the panel's restart, version, history and
  audit entry right afterwards.
- [x] **HA3** — A release with a missing or wrong signature, or a changed archive, is refused
  before maintenance mode. A host installed with beta.2 gets the key at its first upgrade.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: the release unsigned, signed wrongly,
  changed, and changed with a matching checksum; the panel stayed open and nothing was left
  behind. A host of beta.2 gets the key through `install.sh`, not through its own `proxmotion
  upgrade`, see the [release notes](../releases/1.0.8-beta.5.md).
- [x] **HA4** — A failing upgrade started from the panel says in which phase it stopped, and the
  way back described there works.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.

Updates from the panel with Docker Compose (1.0.8-beta.6, ADR 0072):

- [x] **DU1** — A Compose install without `COMPOSE_PROFILES=updater` starts no updater, and
  *Updates* says how to turn it on. Turning it on leaves the other containers as they are, and
  *System health* lists every container of the project.
  - **VERIFIED** — 2026-12-22, a build of the 1.0.8-beta.6 branch with test releases signed by a test key, Docker Desktop on Windows.
  Changing `.env` recreates the panel's own containers; MariaDB and Redis stayed.
- [x] **DU2** — *Install* on *Updates* brings a Compose install to the next signed release: `.env`,
  every container, the updater included, and the history name the new version, and the page follows
  the upgrade to its end.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.6 candidate: started with the button, about a minute.
- [x] **DU3** — A release without a signed list, with a changed list, or with an image of another
  digest is refused. `.env` and the running containers stay as they were.
  - **VERIFIED** — 2026-12-22, same build.
- [x] **DU4** — An upgrade whose container is killed ends as failed, a new one can be started and
  finishes it.
  - **VERIFIED** — 2026-12-22, same build, killed after `.env` was written.
- [x] **DU5** — A process that is not the panel's cannot use the socket, and neither `web` nor
  `worker` has the Docker socket.
  - **VERIFIED** — 2026-12-22, same build: another uid cannot open the socket, and root of the web
  container is refused by the agent.
- [x] **DU6** — DU1, DU2 and DU4 on a Linux host with Docker Engine, the project in `/opt`.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.6 candidate, Docker Engine 28.5 of its own in a Linux
  container.

### 20.2c Pool-only token (1.0.7, ADR 0071)

- [x] **PO1** (2026-12-22, PVE 9.3.1; also suspend, reinstall, disk moves between LVM-thin and
  Ceph, password reset, console ticket, keys read, and a container created, restarted and
  deleted) — With the token and ACLs of the guide, sync, create, power, resize, firewall,
  snapshot, move and terminate work. The permission check reports nothing missing or excess.
- [x] **PO2** (2026-12-22, PVE 9.3.1; put back into the pool, the drift closes and operations work) — VMs and tasks outside the pool appear nowhere: adoption, drift, dashboard, tasks.
  A server's VM taken out of the pool is refused for every operation and shown as missing.
- [x] **PO3** (2026-12-22, PVE 9.3.1) — Backup, restore and delete on Proxmox Backup Server and on a
  directory storage with that token; other guests' backups are not listed. The Proxmox Backup Server
  user needs `DatastorePowerUser` on the datastore to delete.
- [x] **PO4** (2026-12-22, PVE 9.3.1) — A template outside the pool with `PVETemplateUser` can be cloned.

### 20.2d System health, errors and network cards (1.0.8, ADR 0072 §4, 0073, 0076)

- [x] **SH1** — *System health* on a native and a Compose install shows every component; stopping
  Redis, the worker, the scheduler, Reverb and the console proxy one at a time turns the right
  check red with a fix that works, and green again afterwards.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate. Findings, fixed: one stopped service
  raised several problems (#425, #426). Reverb and the console proxy are only watched with the
  host agent, so not on Compose.
- [x] **EC1** — Real failures appear on *Errors* once, with the right code, record and steps: an
  unreachable cluster, a refused token, a full storage, a missing bridge, a failing guest script,
  a failing app, PowerDNS down, SMTP down, a webhook receiver answering 500. Each is marked as
  recovered once it works.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1: Findings, fixed: a full storage
  was reported as *job errors* (#427), and an unreachable cluster also raised an error of the
  scheduled command (#426).
- [x] **EC2** — A server whose pool has a wrong VLAN tag reports the unreachable gateway with the
  bridge and tag; correcting the pool and *Check again* closes it. For a VM and a container.
  - **VERIFIED for a VM** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1. A container has no
  guest agent and so no checks from inside.
- [x] **EC3** — The number of the 500 page finds its error, also for the second of two requests
  within a minute. A script error in the browser is reported once.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.
- [x] **EC4** — With MariaDB stopped for a minute, errors of that time are recorded afterwards,
  once, those about a server with that server.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.
- [x] **EC5** — A job of more than ten minutes raises no worker heartbeat error; a stopped worker does.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: a job of 11.5 minutes. Finding, fixed:
  *System health* showed the worker as failed meanwhile (#428).
- [x] **EC6** — Administrators see only errors in their scope and permissions, in the list, bell
  and mail; *Resolved for me* hides one until it happens again. No password, token or cookie is
  in any message.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.
- [x] **EC7** — In all three themes, both languages and on a phone.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.
- [x] **EC8** — A solved error leaves the list and is under *Past problems* with the right time,
  length and reason; more load while scrolling, also with a filter. Coming back lists it again
  with the earlier time on its page.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.
- [x] **EC9** — *Check now* on a stopped Redis, a failed guest check and an unreachable cluster:
  still failing while broken, solved once repaired.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1. While Redis is stopped the panel answers 503, as its
  sessions are there; once it was back, *Check now* closed both of its errors at once.
- [x] **SH2** — *System health* lists a stopped service first with since when it fails, and the
  figures of each check are right on a native and a Compose install.
  - **PARTIALLY_VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: a stopped service is listed
  first with since when, on a native and a Compose install. The figures were compared on the
  native one only.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7: the figures of a production Compose install match the
    containers, the database and the disk.
- [x] ~~**NC1** — VM with addresses on `vmbr0` untagged and on a tagged VLAN: created, reinstalled
  and restarted with two cards, each address on its own card inside Linux, both gateways
  reachable as expected, the default route on the primary's card~~ (2026-12-22, PVE 9.3.1,
  Debian 13, a VLAN-aware bridge without ports; the reinstall kept both MAC addresses).
- [x] ~~**NC2** — Adding and removing an address of another VLAN on a running VM plugs and unplugs
  the card without a restart; MAC addresses stay the same on *Apply again* and after a pool edit~~
  (2026-12-22, PVE 9.3.1, Debian 13; the pool's VLAN changed to 430 and back: reported, then
  written to the same card by *Apply again*).
- [x] ~~**NC3** — The same for an LXC container~~ (2026-12-22, PVE 9.3.1, Debian 13): created with two
  cards, `trunks=1` on the untagged one, both gateways reached after creation, a restart and a
  reinstall, which kept both MAC addresses; a source address of the other card is dropped. Addresses
  of an existing container cannot be changed or applied again in the pilot. Finding: every running
  container was reported with a smaller disk, as Proxmox lists its file system; fixed.
- [x] **NC4** — The same for Windows Server 2022 and FreeBSD. (2026-12-22, PVE 9.3.1): on
  FreeBSD 14.4 a server reinstalled with two cards answered on both; the second card unplugged and
  plugged in again while it ran, its address gone and back, and both kept across a restart. Finding:
  the checks from inside had outgrown what FreeBSD's guest agent takes in one message, so every
  FreeBSD server lost its agent right after its installation; they have their own short script now,
  and the agent answered after *Check again*. Windows
  (2026-12-24, 1.0.9-beta.1, PVE 9.3.1, Server 2022): the second card plugged in while the server ran,
  unplugged and plugged in again, a reinstall and a restart, each time with both gateways answering
  and each card's traffic leaving from its own address (after the fix of G5).
- [x] ~~**NC5** — Anti-spoofing holds per card: a source address of the other card is dropped~~
  (2026-12-22, PVE 9.3.1, Debian 13).
- [x] ~~**NC6** — Changing a card's bridge, tag or MAC in Proxmox, or deleting it, is named in the
  drift report with both values and closes once repaired~~ (2026-12-22, PVE 9.3.1).
- [x] ~~**NC7** — Snapshots, backups and moves of a server with two cards~~ (2026-12-22, PVE 9.3.1,
  Debian 13: a snapshot, a restore and a live move on LVM-thin kept both MAC addresses, IP sets,
  the tag and `trunks=1`).
- [x] ~~**NC8** — A guest on an untagged card of a VLAN-aware bridge cannot reach another VLAN by
  tagging its own frames: new servers get `trunks=1`, an older one is reported
  as *a network card can reach other VLANs* until *Apply again*. The same on a traditional bridge, for a VM and a container.~~
  (2026-12-22, PVE 9.3.1, Debian 13.) On the VLAN-aware bridge, for a VM and a container the tagged
  frame reached the other VLAN without `trunks=1` and not with it; reported, and closed by *Apply
  again* for the VM. A container's card changed by hand takes effect at its next restart only. On
  a traditional bridge the tagged frames of both get through while the node has
  `bridge-nf-filter-vlan-tagged=0` and not with `1`, as [IP pools and network cards](ip-pools.md) says.

### 20.2e Customer backups (1.0.8-beta.4, ADR 0074)

- [x] ~~**CB1** — With full slots holding only scheduled backups, a manual one deletes the oldest
  scheduled first, on the server page and through the API; with a manual one among them it is refused~~
  (2026-12-22, PVE 9.3.1, Debian 13; also refused without the confirmation).
- [x] ~~**CB2** — A monthly schedule is due on its day once, over a month change~~ (2026-12-22,
  simulated clock on MariaDB, January to April, in the panel's time zone).
- [x] ~~**CB3** — Download of a real archive through a mounted storage and through SFTP: size and
  checksum equal the file on the storage, the archive can be restored with `qmrestore`, the link
  works once and for a minute, a broken-off download frees the backup for deletion~~
  (2026-12-22, PVE 9.3.1, 370 MB archives: through SFTP, a mounted directory and both kinds of copies;
  a link refused after 64 seconds without use; the downloaded file restored with `qmrestore`, booted
  and its guest agent answered. The mounted directory held a copy of the archive, not a network mount.)
- [x] ~~**CB4** — Export of an archive larger than one job run can copy to S3 and SFTP, the worker
  restarted in between; the copy's checksum is right and it is deleted after its retention~~
  (2026-12-22, PVE 9.3.1, OpenSSH and MinIO: slow 370 MB copies to SFTP in several jobs, one with the
  worker restarted in the middle, and one to S3.) Finding: no copy to S3 ever connected, as Guzzle refuses
  `CURLOPT_PROXY` in its `curl` option; fixed.
- [x] ~~**CB5** — The nginx access log holds no download link (native, Compose)~~ (2026-12-22, nginx 1.29
  with both production configurations in front of the development panel: a whole and a refused
  download each, nothing logged).
- [ ] **CB6** — The WHMCS client area and the WISECP tool: take, replace, download, export.

### 20.2f Internet time and time zone (1.0.8-beta.4, ADR 0077)

- [x] **IT1** — On a host whose clock is more than two seconds off: `clock:measure` names the
  difference, *System health* warns, live figures and graphs end at the real time, a two-factor
  code and a console session work.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.
- [x] **IT2** — The host's clock is set right while the panel runs: the correction ends within a
  second, no queued job, session or traffic sample is lost or counted twice.
  - 2026-12-31, 1.1.0-rc.4. One hardware reading stamped 17:17:48 UTC arrived between
    readings stamped 20:13:31 and 20:23:44. The scheduler measured the clock at the same
    host second. The timing alone does not establish the cause. An isolated regression
    reproduced a race when a measurement was published between the cache check and the
    file read. The first call returned zero instead of the 41-second correction. Checking
    elapsed time after reading applied the correction on both calls. No host clock was set.
  - 2026-12-30, 1.1.0-rc.4, isolated QEMU VM, PHP 8.4 and SQLite. With a seeded +42 s
    measurement, correcting the guest clock dropped the offset to zero within 33 ms in
    the same panel process. The file session retained its ID and value. Three database jobs
    ran in order once each, with none pending. UsageCollector stored two samples from
    synthetic Proxmox counters and counted the exact deltas (1,000 bytes in, 2,000 out).
  - **PARTIALLY_VERIFIED** — 2026-12-23, 1.0.8, development Compose stack: the host was set right by
    42 seconds while the panel ran, and the next measurement showed 0.2 seconds. Jobs, sessions and
    traffic samples around that moment were not compared.
- [x] **IT3** — Without internet access the panel works on the host's clock, and pages stay fast.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate: pages answered in 30 to 100 ms.
- [x] **IT4** — *Panel settings → General → Time zone*: dates, the backup window, the panel's own
  backup schedule and the traffic months follow it, in every theme.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.

### 20.2g Customer maintenance (1.0.8-beta.5, ADR 0078)

- [x] **MM1** — In *Panel settings → General*, confirm a start with a message including markup.
  Verify plain text and the same UTC end on `GET /status` and server detail. Try every power action,
  reinstall, primary address, hostname, password reset, rDNS, firewall and rule set, SSH keys,
  snapshot and backup changes, exports, download and console links, app install, retry, upgrade,
  uninstall and action. Each must return 503, `error: maintenance`, the message, end and
  `Retry-After` without starting work. Invalid tokens, scopes and foreign servers still get 401/403/404.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1.
- [x] **MM2** — Check reads including password retrieval, create, terminate, suspend, unsuspend,
  package change, grant and revoke app entitlements and cancel app installations and runs.
  Staff actions, running and queued tasks, scheduled backups and usage collection continue.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1: a paid app right only up to its
  validation, as the lab has no paid app.
- [x] **MM3** — Use a panel time zone different from the browser's. Reject a past end, then let a
  future one pass without a scheduler. The warning disappears, both reads clear the details and
  a previously refused request succeeds with the same idempotency key. Repeating it acts only once.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate, PVE 9.3.1.
- [x] **MM4** — During an upgrade check anonymous and authenticated v1 requests, including status.
  Expect generic maintenance 503 with null details and a retry interval. Repeat with file and cache
  drivers, with and without a pre-rendered page. Browsers still see the maintenance page.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.
- [x] **MM5** — Check Default, Harbor and Compass in English and Turkish on desktop and phone.
  Cancel the start dialog, then start without an end. Every admin page shows a warning. Only staff
  with `maintenance.manage` can end it. Check 403 without permission and both manual audit entries.
  - **VERIFIED** — 2026-12-22, 1.0.8-beta.5 candidate.

### 20.2h Component vulnerabilities (1.0.8-beta.6, ADR 0079)

- [x] **CV1** — Compare the native and Compose production inventories with installed PHP and console proxy packages. Remove the inventory in a disposable copy and confirm Unknown.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.6 candidate: 128 PHP packages and `ws` listed as installed on Compose; the native archive uses the same inventory.
- [x] **CV2** — Inspect a daily and a manual OSV request with a fixture transport. Verify package-only data, alias grouping, withdrawn advisories and the Monitoring switch.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.6 candidate: the bodies sent to OSV held package names and versions only. Aliases and withdrawn advisories only by the automated tests. Finding, fixed: every real check failed, as Guzzle refuses a cURL option the tests never sent (#429).
- [x] **CV3** — On all three themes in English and Turkish at phone width, check severities, links, empty states and the newest eligible fix. Confirm that a missing asset gives no fix.
  - **PARTIALLY_VERIFIED** — 2026-12-23, 1.0.8-beta.6 candidate: each of the three themes at phone width in both languages. The newest fix needs a published release that names one.
  - **VERIFIED** — 2026-12-23: an installation pretending an older Laravel on 1.0.8-beta.5 named the
  published 1.0.8-beta.6 as the fix.
- [x] **CV4** — Check the high and critical bell alert, dismissal and one subscriber mail per advisory with and without update access. Fail twice, check the saved result and error, then restore service and check automatic recovery.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.6 candidate, with older package versions pretended: 33 advisories, one mail to each subscriber who may update, none to the other.
- [x] **CV5** — On disposable installations jump several releases. Verify signatures, preflight, backup, native password and target confirmation, migration order, history and the new check. Reject a tampered archive.
  - **PARTIALLY_VERIFIED** — 2026-12-23, 1.0.8-beta.6 candidate: native Ubuntu 24.04 from
  1.0.8-beta.4 to 1.0.8-beta.6 at once with a local archive: backup, migration, history and the new check. Signatures
  and changed archives as in HA3. A jump to a published release remains open.
  - **VERIFIED** — 2026-12-23: native Ubuntu 24.04 from 1.0.8-beta.4 to the published 1.0.8-beta.6.

### 20.2i Panel access and settings out of `.env` (1.0.8, ADR 0080, 0081)

- [x] **PN1** — Limit the panel to one address as an Owner. From another address check the sign-in page, password reset, admin pages, an open session, the live channel and the console proxy's internal route. Check that the customer console, the billing API, signed downloads and `/up` stay open.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7 candidate, development Compose stack: every page, sign-in and the live channel refused, a session
  opened before included; a signed console link, the API and `/up` open.
- [x] **PN2** — Refuse a list without one's own address and a change by a non-Owner. Get back in with `panel:networks --allow` and `--clear` on a native and a Compose installation.
  - **PARTIALLY_VERIFIED** — 2026-12-23, 1.0.8-beta.7 candidate: on the development Compose stack. The command on a native and a production Compose installation
  remains open.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7: `--allow` and `--clear` got back in on a native and a
    production Compose install, an invalid address is refused, and an administrator with every
    permission but Owner cannot change the list.
- [x] **PN3** — Repeat PN1 behind a TLS proxy with `TRUSTED_PROXIES` set, and with a forged `X-Forwarded-For` from an untrusted address.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7 candidate: behind an nginx with TLS and its default settings. A forged address from an untrusted one, `X-Real-IP`
  and `Forwarded` are ignored; IPv6 and IPv4-mapped addresses work. Finding, fixed: that nginx
  answered 502 for every page, as the headers were larger than its 4 KiB buffer (#447).
- [x] **CN1** — Save an SMTP server in the panel. Receive the test mail, a password reset and a notification from a worker that was already running. Change the server and check that the worker follows. Refuse STARTTLS against a server without it.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7 candidate: against a local test mail server. With STARTTLS required and not offered nothing was sent.
- [x] **CN2** — Save the S3 and SFTP targets, test them, copy a backup to both, download and verify it. Change the server without typing the secret again, and use a wrong host key fingerprint.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7 candidate: S3 over HTTPS and SFTP; both copies had the checksum of the local file. Finding, fixed: a
  missing SFTP folder was reported without naming it (#444).
- [x] **CN3** — Upgrade an installation with the variables in `.env`: mail and copies keep working until a connection is saved, and again after *Use the values of .env again*. Install fresh with the short `.env` and finish the setup in the browser.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7: mail and S3 copies from `.env` worked before, during
    and after an upgrade from beta.6. A running worker followed the saved mail server and went back
    to `.env` afterwards. A fresh Ubuntu 24.04 install with the short `.env` was finished in the
    browser.
- [x] **CN4** — Check the pages as a non-Owner with every other permission, without a recent password confirmation, and in the page source, audit log and activity export for secrets.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7 candidate: 403 with every permission but Owner, the password asked for again once the confirmation had
  expired, no secret in the page source, audit log or its export.
- [x] **CN5** — Change the session lifetime, the update check, internet time and its sources, and check that each takes effect without a restart.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7 candidate: the session cookie, the clock and its sources followed
  at once. Two sources that disagree are not used. The scheduler reads the update switch at each run.

- [x] **SA1** — Call every admin route without a session, without the permission and without a CSRF
  token, and every API endpoint without a token, with a wrong one, a narrow scope and another
  billing system's server.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7 candidate: 249 admin routes and 53 API endpoints.
  Without a permission only *Help* and an empty search answer.
- [x] **SA2** — An administrator limited to one cluster opens every admin page, list, search and
  report, and records of another cluster. Nothing of the other cluster is in any answer.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7 candidate. Finding, fixed: a refused page listed the alerts
  of every cluster (#445).
- [x] **SA3** — A console link works once and for its server only; an altered one is refused. The
  session changes at sign-in and ends at sign-out; files of the installation are never served.
  - **VERIFIED** — 2026-12-23, 1.0.8-beta.7 candidate.

### 20.2j Telegram and Discord (ADR 0082)

- [ ] **CH1** — Connect a Telegram group (with and without a topic) and a Discord channel. The test
  message arrives; a wrong token, a chat without the bot and a deleted webhook show the service's
  answer, and no log or error entry holds the token.
- [ ] **CH2** — Fail a task: both chats get it once, in their language. Text with Markdown, links and
  `@everyone` arrives as plain text without a mention.
- [ ] **CH3** — Activity log on *Every entry* while many servers are created: one message a minute,
  no refusal for too many messages left in *Errors*.

### 20.2k Windows and NAS shares (ADR 0084)

- [x] **SM1** — A Samba share as panel backup target, as target of server backup copies and as reader
  of a Proxmox SMB/CIFS storage: test, copy, read back, download with the same checksum, delete.
  (2026-12-23, PVE 9.3.1, Samba: the reader's test passed, a customer downloaded a 352 MiB backup from a
  CIFS storage, and its copy to an SMB target has the same checksum. A panel backup was copied to the
  share with the same checksum, and deleting it removed the copy there too.)
- [ ] **SM2** — The same on a Windows server and on a QNAP or Synology.
  Partial (2026-12-24, 1.0.9-beta.1, PVE 9.3.1): a share with a space in its name on Windows Server
  2022: the test, a panel backup written, read back with the same checksum and deleted, and a 352 MiB
  server backup copied with the same checksum as on the NAS it came from; a wrong password is named.
  Open: QNAP or Synology.
- [x] **SM3** — A wrong password, a missing folder, a full share and a file server that is switched off
  fail with their reason. (2026-12-23, Samba: a wrong password, an unknown account, a missing share, a
  missing folder and a host without a file server each gave their reason. On a 12 MiB share a larger file ended with *The share is full.*, and so did the copy
  of a panel backup, which itself stayed.)

### 20.2m Download address (ADR 0086)

- [x] **DA1** — With a download address behind nginx: a customer's link on it delivers the archive,
  every other path answers 404, and it works while the panel is limited to other addresses.
  (2026-12-23: the archive arrived whole through nginx. A link without its signature, for another backup or
  used twice was refused, and other paths answered 404. With the panel limited to another address, its
  sign-in page answered 403 while the link still delivered the archive with the same checksum.)
- [ ] **DA2** — `install.sh --download-domain` on a native install, with and without Let's Encrypt.
  Fresh install on 2026-12-30, 1.1.0-rc.4 release archive, Debian 13 systemd container, HTTP.
  The download host served `/login` (200) until its URL was saved in panel settings. Then
  `/login`, `/admin` and `/api/v1/servers` returned 404 there and an unsigned download path
  returned 403. The panel host still served `/login` (200). Let's Encrypt remains open.
  Partial (2026-12-24, Debian 13 systemd container, without Let's Encrypt): 1.0.8 upgraded to the
  published 1.0.9-beta.1 with `--archive` and `--download-domain` in 28 s (both migrations, seven services
  active, the `smbclient` extension loaded). Once the address was saved on *Panel settings*, the sign-in
  page, `/admin` and the API answered 404 under it and a link without its signature 403; before that the
  panel opened there too. `proxmotion rollback --to 1.0.8` restored the pre-update backup. Still open:
  Let's Encrypt.

### 20.2l Downloads from Proxmox Backup Server (ADR 0085)

- [x] **PD1** — A server backed up to a Proxmox Backup Server: the reader's test, a customer download
  through the signed link, the image's checksum equal to the disk's, a VM booted from it. (2026-12-23, PBS 4.2.16: the reader alone read a 1 GiB disk of a real
  backup into an archive with 16 MB of memory, the image's checksum equal to the disk's. The same day on
  PVE 9.3.1 a customer's signed link delivered a 3.5 GiB disk whose checksum equals the backup's, and a VM
  made from that disk booted Debian 13 with its guest agent answering.)
- [x] **PD2** — A wrong fingerprint, a token without the role, an encrypted backup and a backup server
  that stops during a download fail without a whole-looking archive. (2026-12-23: a wrong fingerprint, a wrong secret and a closed port
  were refused, and so were a token without a role (403) and an encrypted backup. Stopping the backup server during
  a customer's download broke the connection after 113 MB: the browser gets an unfinished download, the archive has
  no end, and the activity log says the download failed.)

### 20.2j Google Drive (ADR 0083)

- [ ] **GD1** — Connect a real Google account with a client of its own. The code is accepted, the test
  of the target passes, a refused and an expired code are explained, and no log holds a token.
- [ ] **GD2** — A panel backup and a server backup larger than one job run are copied, read back with
  the right checksum and deleted after their retention. The worker is stopped during an upload.
- [ ] **GD3** — A full Drive and an access withdrawn in the Google account fail with their reason.

### 20.2n Security round over the panel (2026-12-23)

Run on the development panel, with the regression suites of the same areas in CI.

- [x] **SC1** — Every admin route refuses a user without a role, a visitor and a request without the
  CSRF token. API routes refuse a missing token, one without the scope and another billing system's.
  (15 routes with a fixed list of names in their address were not reached; `RoutePermissionsTest` covers them.)
- [x] **SC2** — Odd values in addresses and forms never end as a server error. (Arrays and text that is
  not UTF-8 did on the server list, *Adopt VMs* and *Add several servers*; fixed, `MalformedInputTest`.
  With the fix, 198 requests to the admin pages gave no server error, and only text that is not UTF-8
  answered 400. The API's reads and writes gave none before it either. 140 admin forms
  got 12,617 requests with lists, null bytes, huge numbers and the like: creating and adopting a server, restoring a
  backup, creating an API token and the panel settings failed on some, fixed; then none did, and no row was added or
  removed. The 17 forms that check a connection, install a theme or an update or change a password were left out.)
- [x] **SC3** — Uploads (branding, app packages, recipe archives, themes) and records outside an
  administrator's scope, tried by hand. (37 files were refused with their reason and changed nothing:
  scripts named as images, paths out of the archive, links, zip and YAML bombs. An administrator limited to
  one cluster got 404 on all 88 requests for records outside it, writes included. IP pools, addresses and app
  entitlements had no record outside the scope and are covered by `ResourceScopeTest` and its neighbours only.)

### 20.2o Lower speed over the traffic quota (ADR 0087)

After 1.0.8; not counted in the totals below.

- [x] **TQ1** — A server over its quota goes on at the lower speed, without a restart, and gets its speed
  back. (2026-12-24, PVE 9.3.1, Debian 13, real traffic: 999/988 Mbit/s before, 88/98 after, 1001/983 in
  the new period. Traffic used afterwards changed nothing.)
- [x] **TQ2** — A package's own speed, a restart, a rollback to a snapshot taken at full speed, a raised
  quota and an exemption. (Same run: each kept the lower speed or gave it back as ADR 0087 says.)
- [x] **TQ3** — A server with two network cards, and a reinstall while slowed down. (2026-12-24, PVE 9.3.1,
  Ubuntu 24.04: both cards got `rate=12.5`, and still had it after the reinstall wrote them again.)
- [x] **TQ5** — A failed change tried again after an hour; a move and a restore while slowed down; an
  adopted server with a limit of its own. (2026-12-24, PVE 9.3.1, Debian 13: with the VM locked by hand
  the change failed with *VM is locked (backup)*; it was not repeated within the hour and succeeded after
  it, with the failure's time set back in the database instead of waiting. A restored server kept
  `rate=12.5` and had the file of the backup's time; so did a live move to another node, where the
  traffic shaper showed the lower rate. An adopted VM limited to 200 Mbps by hand went to 100 and back to
  200 with its other card options kept; one limited to 50 Mbps stayed at 50.)
- [ ] **TQ4** — The notices in a real WHMCS and WISECP.

### 20.2p Server administration (ADR 0088–0092)

After 1.0.8; not counted in the totals below. Run on 2026-12-24 on PVE 9.3.1 with an Ubuntu 24.04 VM made
outside the panel, and in Chrome with the default and compass themes in Turkish.

- [x] **SA1** — A VM in the pool adopted with an address picked from the list, its operating system and
  today's password. (The password shows as not verified until the panel resets it, which worked. The
  same day a Windows Server 2022 VM with two network cards, an IPv4 and an IPv6 address and its password: an
  Ubuntu template and a choice without the second card's address were refused with the reason,
  the stored password was the one Windows accepts, and after the reset only the new one worked.
  Reset to the package, a restart, a reinstall from the panel in 2 min 24 s and the termination passed too.)
- [x] **SA2** — *Seen inside the server*. (The assigned address, one the panel had not assigned and one of
  another server were each shown as such. Once the second was assigned to the server, it showed as its own.
  On Windows Server 2022: both cards with their IPv4 and IPv6 addresses, an IPv4 and an IPv6 address added by
  hand shown as not assigned, then as the server's own once assigned, also after a restart and a reinstall;
  link-local addresses left out.)
- [x] **SA3** — *Rights and limits* and *Reset to the package*. (CPU, memory and port speed set to the
  package's, the disk grown from 8 to 20 GiB with its file system while it ran, the address kept; CPU and
  memory after a restart through the panel.)
- [x] **SA4** — Notes on a server, a node and a cluster; added and deleted in the browser on a server, a pinned
  one on the overview, HTML shown as text, no text in the activity log.
- [x] **SA5** — Task details of an adoption, a change of resources and of addresses, a password reset (without
  the password), a restart and a termination.

### 20.2q Many servers, capacity and notifications (ADR 0093–0097)

Outside the 232 counted checks. On 2026-12-24, 1.0.9-beta.5 candidate, development panel, PVE 9.3.1,
three-node cluster, unless noted.

- [x] **BO1** — Three running servers moved to another node in one operation, two at a time, addresses kept.
- [x] **BO2** — Shut down and started together. A server busy with another task was refused in the plan with the
  reason, and failed in the operation without stopping the others.
- [x] **BO3** — A node emptied with maintenance on: paused after the first server, continued, each server sent to
  a node with room.
- [x] **BO4** — Disks moved from LVM-thin to Ceph: cancelled during the first (which finished, the others never
  started), the other two done by *Try again*.
- [x] **BO5** — 2026-12-28: a storage with eleven running servers emptied from the node's page, three at a time: nine to
  Ceph until it was full (the plan said so for the other two), then two to a directory storage. No server restarted,
  and a file written before was still there in each.
- [x] **CF1** — Sellable capacity of the lab per location, cluster, group and node, with what stops the next
  server. (Read against free capacity only; not filled until placement refuses.)
- [ ] **CF2** — A forecast from several weeks of real figures.
- [x] **NC-1** — A cluster out of reach: message, reminder and end of it by email (English and Turkish) and signed
  webhook, all kept on *Notifications*. (The connection was broken and repaired in the panel, the last message
  dated back a day for the reminder.)
- [x] **HA1** — Advisories and support periods of the development stack from OSV and endoflife.date. (Found nginx
  1.29 in the images out of support; now 1.30.)
- [x] **AR1** — A server's address taken away in the panel: seen inside it, assigned again with *Assign…*'s
  request, known as its own afterwards. (Fixed: without any address it was shown as internal.)
- [x] **UX1** — Every admin page in Turkish at 375 and 1400 pixels in Default and Compass, the new ones at 375 in
  Harbor in English: no sideways scrolling, no unnamed buttons, no page errors. (Fixed: Compass scrolled sideways
  on several pages. A screen reader was not tried.)
- [x] **DN1** — 2026-12-28: a node of the cluster switched off for good. Its server deleted from the panel alone in the
  browser (addresses freed), the node removed on its own, still removed after a sync and listed under *Removed nodes*.
  Removing a cluster whose servers are all deleted tried with a rollback. (Found: every request waited 11 s for the
  dead API host.)
- [x] **UP109** — 2026-12-28: the published 1.0.8 installed on Debian 13, upgraded to 1.0.9 (27 s, nine migrations),
  rolled back with its database and upgraded again. (Fixed: the backup before the upgrade logged a missing table.)
- [x] **DN2** — 2027-01-01, 1.1.0-rc.4 development panel. Six successful scheduled tasks
  on 30 and 31 December and 1 January, no failed task on the trial servers. The two-slot
  schedule retained only the last two nights on each server (B7). The PC and Docker stayed up.
  All three trial servers had 576 of 576 five-minute usage intervals in the last 48 hours.

### 20.2r Infrastructure and storage (ADR 0098–0101)

- [x] **NI1** — 2026-12-28, PVE 9.3.1, two nodes started with legacy BIOS: version, Debian release, running and
  installed kernels, start time and processor read with a token limited to `Sys.Audit`, the same as `pveversion`,
  `uname -r`, `/boot`, `uptime -s` and `lscpu` say.
- [ ] **NI2** — The same on a node started with UEFI, with Secure Boot on and off, and on one with a newer kernel
  installed than the running one.
- [x] **NU1** — 2026-12-28, PVE 9.3.1, two nodes: 23 upgrades and one new package each, read with `Sys.Audit` only, the
  same as `apt-get -s dist-upgrade` says; repositories and the time of the last refresh as on the node.
- [x] **NU2** — A node whose refresh failed, one with a repository Proxmox warns about, and a cluster whose nodes run
  different versions while they are updated one by one. 2026-12-30, 1.1.0-rc.3, PVE 9.3.1, two nodes: a repository that
  does not exist made the refresh fail and one of an older suite was warned about, both shown and both gone after the
  repositories were removed; one package updated on one node only was listed as a difference between the nodes.
- [x] **MW1** — 2026-12-28, PVE 9.3.1, two nodes: a window planned on the page began at its time and moved two running
  servers live to the other node, one after the other (neither guest restarted). With one storage disabled the end asked
  for a confirmation and named it; with it back every check passed and the node took servers again. One cancelled before
  it began.
- [ ] **MW2** — A window over a real update and restart of a node: the checks while it is off, and after it is back with
  the new kernel.
- [x] **PD1** — 2026-12-28, PVE 9.3.1: an NVMe namespace added to a running node (the kernel's NVMe target over a file) was
  marked new, removed again it was missing since then, connected again it was new; each is in the activity log. 600 MiB
  written to it were shown as smartctl counted them. The page in all themes, its filters, the search and forgetting the disk.
- [ ] **PD2** — Real SATA SSD and HDD, NVMe and SAS disks: the counters equal what `smartctl -a` says.

### 20.2s Storage pools (ADR 0102)

- [x] **NP1** — 2026-12-28, PVE 9.3.1, two nodes: directories, volume groups, thin pools and their storages as
  Proxmox and `vgs` show them. (The interval and a failed reading are covered by the tests.)
- [x] **NP2** — 2026-12-28, PVE 9.3.1: a thin pool switched off with `lvchange` was a warning, one filled to 97 % was
  critical, a volume group without free space stayed healthy. (Metadata and the single mail are covered by the tests.)
- [x] **NP3** — 2026-12-28: the page, its filters and the dialog in the browser in all themes; pools appeared, went
  missing and were forgotten, each in the activity log. (Scope is covered by the tests.)
- [x] **NP4** — 2026-12-28, PVE 9.3.1, a virtual NVMe disk: the ext4, LVM and LVM-thin commands of the dialog, run as
  root, created the pool and its storage, and the next reading showed them. XFS was not run.

### 20.2t ZFS pools (ADR 0103)

- [x] **ZP1** — 2026-12-28, PVE 9.3.1, two nodes: raw sizes, scans and the devices of a single pool, a mirror and a
  raid10 as `zpool` shows them, with the datasets of the storages. (Directory mounts on ZFS are covered by the tests.)
- [x] **ZP2** — Covered by the tests (`NodePoolsTest`): requests across two syncs, a failed detail read.
- [x] **ZP3** — 2026-12-28, PVE 9.3.1: a damaged side of a mirror and a disk taken offline were warnings, 390 data errors
  of a pool without redundancy were critical. (An overdue scrub and the single mail are covered by the tests.)
- [x] **ZP4** — 2026-12-28, PVE 9.3.1, four virtual NVMe disks: the page in all themes; the commands for `single`,
  `mirror`, `raid10` and `raidz` created the pool and its storage. `raidz2` and `raidz3` were not run. Finding: after
  Proxmox destroyed a pool with *Cleanup Disks*, its disks kept a small `ZFS reserved` partition, so they are not
  offered as unused until they are wiped (*Disks → Wipe Disk*).

### 20.2u Network storage (ADR 0104)

- [x] ~~**NS1** — On PVE 9 compare NFS and SMB/CIFS definitions and node readings with Proxmox.
  Check that no credentials reach storage, logs or pages.~~ (2026-12-28, PVE 9.3.1: NFS 4.2 and
  SMB 3.11 with server, target, content and sizes as `pvesm status` shows them. The SMB user name was
  in no table of the database.)
- [x] ~~**NS2** — On disposable shares check one loss, two losses, all nodes losing access and recovery,
  the warning and critical cases, the grouped message, a restriction and disabling.~~ (2026-12-28,
  PVE 9.3.1. One node cut off by a firewall rule: a warning at the second sync. Both servers stopped:
  one line per storage for *all online nodes (2)*, critical for the one ticked *Use for backups*.
  Recovery, a restricted node and a disabled storage cleared the loss. Finding: `pvestatd` logs the
  loss at once, but `/cluster/resources` says *available* for five more minutes.)
- [ ] **NS3** — Use the same share twice across clusters. Compare totals, aliases, server and backup links
  under different scopes. Checked on 2026-12-28 in one cluster: two names of one export counted once
  and naming each other, in all three themes and both languages. Finding: Proxmox keeps an NFS storage
  *inactive* when its export ends with a slash; the panel reports it unreachable.
- [x] ~~**NS4** — Remove and restore a definition. Check missing records, the audit entry and that
  forgetting changes nothing on Proxmox.~~ (2026-12-28, PVE 9.3.1. A failed configuration read is
  covered by tests only.)

### 20.2v SAN storage (ADR 0105)

- [ ] **SA1** — On PVE 9.3 compare LUNs, paths, usage and iSCSI sessions with Proxmox, with and without
  multipath. Checked on 2026-12-28 on PVE 9.3.1 with managed multipath (two portals, two LUNs, LVM on
  one). Without multipath only Proxmox's own answers were recorded; the rule is covered by tests.
- [x] ~~**SA2** — Cut one path and then all paths of a LUN in use. Check the warning, the critical alert and
  the recovery.~~ (2026-12-28, PVE 9.3.1. One portal dropped: 1 of 2 paths and a warning. Both: critical for
  the LUN in use, a warning for the unused one. Both healthy again afterwards. Finding: without a path
  Proxmox no longer names the storage and volume group of a LUN; the panel keeps the last known ones.)
- [x] ~~**SA3** — Let a node miss the LUN of a shared LVM storage. Remove a LUN in use and forget it.~~
  (2026-12-28, PVE 9.3.1. The node without the LUN was named with the storage. After the target was
  removed, the LUN with LVM stayed as a warning until it was forgotten; the unused one was dropped.)
- [ ] **SA4** — Fibre Channel and NVMe-oF LUNs on real hardware.

### 20.2w Ceph (ADR 0106)

- [ ] **CE1** — Compare health, OSDs, pools, placement groups and services with Proxmox, on a healthy and a
  degraded cluster. Checked on 2026-12-28 on PVE 9.3.1 (Ceph 20.2.5) with a degraded cluster of three
  nodes, one of them gone. A healthy cluster is covered by tests only.
- [x] ~~**CE2** — Stop an OSD and set a flag, then recover. Each new check must raise one alert.~~
  (2026-12-28, PVE 9.3.1. `noout` and the stopped OSD were named once each while Ceph already warned
  about a monitor.)
- [x] ~~**CE3** — Stop the only manager. The last figures must stay with their time.~~ (2026-12-28,
  PVE 9.3.1. Monitors and managers stayed current; figures, OSDs and pools were current again after the
  manager's restart.)
- [ ] **CE4** — CephFS with metadata servers, an erasure coded pool and a recovery that moves data.

### 20.2x Server backups and storage capabilities (ADR 0107)

- [x] ~~**BS1** — Verify, damage, protect, encrypt and remove backups on a Proxmox Backup Server. The panel
  must show each and refuse to restore the removed one.~~ (2026-12-28, PVE 9.3.1, Proxmox Backup Server
  4.2.16, a namespace of its own.)
- [x] ~~**BS2** — A server on LVM with volume chains: snapshots, rollback, a grown disk, deletion.~~
  (2026-12-28, PVE 9.3.1. A rollback to the older of two snapshots was refused before the server stopped.)
- [x] **BS3** — The same refusal on ZFS through the panel. 2026-12-30, 1.1.0-rc.3, PVE 9.3.1: a rollback to the older of
  two snapshots was refused at once; after the newer one was deleted it succeeded in 43 s.
- [ ] **BS4** — A server whose scheduled backup is late, with real schedules over several days.
- [x] **BS5** — A server moved to and from an LVM storage with volume chains. 2026-12-30, 1.1.0-rc.3, PVE 9.3.1: a running
  server's disks moved from LVM-thin to an LVM storage with `snapshot-as-volume-chain` in 92 s; a snapshot there took
  2 s, a move with it was refused, and deleting it took 4 s. The move back waited for a restart, which deleted the old
  copy of the cloud-init drive, and then took 61 s.

### 20.2y Storage (ADR 0108)

- [x] ~~**SC1** — Open *Storage* with a real cluster: totals, parts, troubles and links, in all themes.~~
  (2026-12-28, PVE 9.3.1, a cluster with Ceph, ZFS and LVM-thin, and one that no longer answers.)
- [ ] **SC2** — The outlook of a storage and the chart after several weeks of samples. Tests cover it.
- [ ] **SC3** — A storage of a vendor's plugin in *Storage capabilities*. Tests cover it.

### 20.2z Extensions: contract and process (ADR 0109)

- [x] ~~**EX1** — One reading over HTTPS with a pinned key, a wrong key, no key and a wrong password.~~
  (2026-12-28, against a small TLS server on another address, not a vendor's device. Guzzle refused to pin a
  key, so requests to devices have a transport of their own.)
- [x] ~~**EX2** — A reading in the production image and in a native install, whose PHP differs.~~ (2026-12-29, 1.1.0-beta.28, a
  stand-in for an iDRAC 9 with recorded answers, read by the scheduler in both.)
- [x] ~~**EX3** — A package packed on one machine, checked and unpacked on another, on a native install.~~ (2026-12-29, 1.1.0-beta.28,
  both extensions of the catalog.)
- [x] ~~**EX4** — *Extensions* in a browser, in all three themes: a package looked at, installed, damaged, repaired
  and uninstalled.~~ (2026-12-28, development stack, with two sample packages, one needing the other. The first
  run showed no reason when an uninstall was refused; the page shows it now.)
- [x] ~~**EX5** — A panel backup with an installed extension restored on another host, whose files then come back.~~
  (2026-12-29, 1.1.0-beta.28, native and Compose, with the next reading.)
- [x] ~~**EX6** — A device added with a fetched certificate, read by the scheduler, edited, its extension updated,
  disabled, uninstalled and installed again, in all three themes.~~ (2026-12-29, development stack, a small TLS
  device with a self-signed certificate. The first run found the pages of an extension and a device empty once
  a device had been read; a test draws them in both page sets now.)
- [x] ~~**EX7** — *Delete history* in a browser, and a device that answers with another certificate.~~ (2026-12-29, 1.1.0-beta.28. The
  device was refused, kept its last good reading and recovered with its own certificate.)
- [x] **EX8** — Three slow devices over a day (2026-12-30 to 2026-12-31, 1.1.0-rc.4).
  In an isolated Compose stack, each TLS fixture delayed both responses by three seconds.
  First readings arrived at 22:19:43, 22:19:49 and 22:19:55 (panel time). In the 24 hours
  from each first reading, the devices answered 287/288, 288/288 and 287/287 times,
  respectively (862/863 in total). No device had two readings in the same five-minute slot.
  Intervals were 293–358, 299–359 and 299–360 seconds. The third device crossed an extra
  slot boundary between 20:39:09 and 20:45:09. Its readings continued without a failed request.
  The first device missed one reading at 05:41:01 on Dec 31. Its second response came
  27 seconds after the first, beyond the 20-second timeout, and the fixture logged a broken
  pipe. The next reading succeeded. All 25 hourly buckets per device, including partial
  hours, matched the raw response counts, averages and extrema. All three answered again
  after the 24-hour window, at 22:21:13, 22:23:07 and 22:21:07 respectively.
- [x] **EX9** — On 2026-12-30 the isolated 1.1.0-rc.4 panel fetched and verified the published
  signed catalog. Its catalog and installation services downloaded and installed QNAP NAS 0.2.0
  and updated it to 0.3.0 (package digest prefixes `e0fb5543a604` and `4eb313da0770`).
  No appliance was connected to this installation.
  On 2026-12-31 the isolated Docker test runner omitted the repository catalog, skipping the
  catalog validation test. Including `extensions/catalog.json` brought the extension and energy
  suites to 157 passing tests with no skips (1,900 assertions).
- [x] ~~**EX10** — Trust withdrawn from a publisher and given again in a browser.~~ (2026-12-29, development stack,
  all three themes: the extension stopped and ran again.)
- [ ] **EX11** — A device gets worse, stops answering and recovers: *Devices*, the dashboard, the bell, the node page,
  the report and one message each by email and chat. Tests cover it with faked delivery.
  Read-only review on 2026-12-30, 1.1.0-rc.4, Hardware monitor 0.4.2. One iDRAC had 70 missed
  readings out of 254, up to 39 consecutive misses and 15 returns to an answered reading.
  Six reading alerts were resolved, with no associated deliveries. The Devices and report data
  initially showed both controllers answering. After the other controller missed a reading,
  both views reported one unreachable controller. The dashboard and bell each flagged one device.
  After the 22:53 reading, both controllers were OK in the list and report and both alert counts
  returned to zero. These checks used the panel's read models. Neither controller was linked
  to a node. No failure was induced. The node page, worsening hardware health and delivery remain open.
- [ ] **EX12** — Going back to the version before an update with a real device, and a panel upgrade with an extension
  that does not fit the new version: named before and after, the panel working without it. Tests cover both with faked devices.
  Going back in a browser passed on 2026-12-29 (development stack, a small TLS device, read again afterwards).
- [x] ~~**EX13** — A panel backup with extensions restored on another host: the files written again and the devices
  read.~~ (2026-12-29, 1.1.0-beta.28, see EX5. The saved password was kept; with another address it was asked for again.)
- [x] **EX14** — Device history labels, scale and missing samples (2026-12-31).
  Replayed 24 hours of stored rc.4 data through the updated default chart in isolated Chrome
  at 360 and 1,080 px, in Turkish. The 5,400–5,520 rpm fan readings used the available height.
  Labels cleared the plot by 12 px, with no horizontal overflow. Power ranged from 12 to 169 W.
  The 12,529 s gap showed no measurement under the pointer. Uptime fell from 2,173,587 to
  554 seconds across an 893 s gap. Both gaps stayed visible, with their times below the chart.
  A separate fixture kept a constant 480 rpm centred. No device settings changed.
  Both default and Compass builds passed. The default frontend suite passed 771 tests.
  The two Compass-only cases ran with Compass in a separate 13-test run, all passing.
  After updating only the development stack's frontend, checked the served assets against
  the builds for all three themes. The old chart asset still returned HTTP 200. In Chrome,
  the served default chart with 283 recorded fan readings spanned 140 px for 5,400–5,520 rpm.
  Before the update a fixture with that same range spanned 3.4 px. At 390 px wide the chart
  showed the missing uptime interval and kept all three labels clear of the line.
- [x] **EX15** — Answered readings over rolling windows (2026-12-31).
  On 1.1.0-rc.4 the NAS answered 281 of 283 readings in 24 hours (99.29% rounded down).
  The panel omitted two readings in the first partial hour and showed 99.28%. Regression
  tests also reproduced a missed reading at the exact hour boundary being ignored.
  With the fix, isolated MariaDB 10.11 and MySQL 8.4 runs each matched direct counts over
  2,976 synthetic readings spanning 31 days. The 24-hour, 7-day and 30-day shares were
  86.31%, 85.84% and 85.75%. The development panel was only read.

### 20.2aa Energy (ADR 0110)

Automated tests cover constant power, resets, gaps, days and changes of the clock, tariffs, permissions and scope.

- [ ] **EN1** — A server's BMC read for a day: the estimate compared with a metered power strip, and the coverage with the readings that were missed.
  - 2026-12-31, Istanbul calendar day, 1.1.0-rc.4. Both controllers had 283 readings.
    The first missed one response. The second answered all attempts, including one older
    timestamp (IT2). Replaying in arrival order and ignoring that stale reading as specified
    in ADR 0110 matched all 48 hourly totals. Each covered 86,400 s, with estimates of
    6.809001 and 3.448091 kWh. No physical meter comparison was made.
  - 1.1.0-rc.4, Dec 30 noon to Dec 31 noon 2026 (UTC). Recomputed coverage and energy from
    two iDRACs' raw watt readings. Both matched the 24 hourly totals. One missed response
    in 282 still left valid readings within 15 minutes of each other (86,400 s, 6.806694 kWh).
    The other missed 39 of 283. One interval exceeded 15 minutes and spanned four hourly
    buckets. Excluding its 12,529 s left 73,871 s and 2.896564 kWh. A metered strip comparison
    remains open.
- [ ] **EN2** — A device with a cumulative meter: a panel outage of an hour counted, shown as uncertain, and a restart of the device shown as a reset.
- [ ] **EN3** — A month's cost compared with the provider's invoice for the same feed.
- [x] **EN4** — The migration and a day of accounting on MariaDB with the installer's narrow database privileges.
  2026-12-30: every migration and the tests of *Energy* on MariaDB with exactly those privileges, a day cut at local
  midnight included.

### 20.2ab The first extensions of the catalog (ADR 0109 §13)

Automated tests cover packages without a signature: refused outside the catalog, installed, repaired, updated and
revoked through it. The extensions were run against recorded answers.

- [x] **EC1** — The published catalog downloaded by a panel, and both extensions installed from it in the browser.
  Passed on 2026-12-29 (1.1.0-beta.20, development stack).
- [ ] **EC2** — The hardware monitor against a real iDRAC, iLO and XClarity controller.
  Also a real IMM2: signing in and out, a firmware with the session token, wrong passwords and full sessions.
  On 2026-12-30, 1.1.0-rc.4, Hardware monitor 0.4.2, two successful iDRAC8 readings
  showed 27 parts (24 OK, three unknown, no memory) and 55 parts (53 OK, two unknown,
  16 memory components). The unknown parts were four RAID components and one system component.
  Partly (2026-12-29): the answers of an x3650 M4 were compared in its web interface (power, temperatures, fans,
  power supplies, disks) and its response times measured: 61 seconds for the temperatures, at most about three
  for the others. Two iDRAC8 controllers read by
  the panel (2026-12-30, 0.4.2): 56 parts in 56 seconds on one; the other answers slowly, 26 parts in 255 seconds,
  without its memory. Open: iLO, XClarity and an IMM2 read by the panel.
- [ ] **EC3** — QNAP NAS against a real QTS device: the state codes of volumes, two-step verification and signing out.
  2026-12-30, 1.1.0-rc.4, QNAP NAS 0.3.0. Both volumes in the TS-431P reading had state
  code 0 and health OK. The saved readings did not establish two-step verification or sign-out.
  Partly (2026-12-30): a TS-431P with QTS 5.2.11 read by the panel with healthy disks, pools and volumes. Open: other
  states and two-step verification.

### 20.2ac Limits and event logs of devices (ADR 0109 §15)

Automated tests cover judging figures, recovery, permissions, the alert and the limits of the log. The hardware monitor
was run against recorded answers.

- [ ] **HH1** — Limits set, reached, recovered and removed in the browser (passed 2026-12-29, 1.1.0-beta.22, sample
  device), with the notification (open).
- [ ] **HH2** — The hardware log and fan redundancy of a real iDRAC, iLO and XClarity controller: which log is chosen,
  the order of its entries and later pages.
  2026-12-30, 1.1.0-rc.4, Hardware monitor 0.4.2. Two iDRAC8 readings had 30 and nine
  events respectively. All had timestamps in descending order, including ties in the first log.
  Fan redundancy was OK in both, with modes Failover and N+m. The saved events do not identify
  the source log or prove pagination. Other controller families remain open.

### 20.2ad Storages and availability of devices (ADR 0109 §16)

Automated tests cover the relation by address and by hand, permissions, missed readings and the responsible administrator.

- [x] **NR1** — A storage found by address, another one chosen, and the links from *Network storage* in the browser.
  Passed on 2026-12-29 (1.1.0-beta.23, development stack with two made-up NFS storages, default theme).
- [ ] **NR2** — A real NAS that serves NFS or SMB to Proxmox: its storages, and both sides while it is off.
  Partly (2026-12-30): NFS from a QNAP, with the nodes cut off from it (§20.2aj). The NAS itself stayed on.
- [ ] **NR3** — QNAP on a real TS-431, TS-431+ or TS-431P: sign-in, model, firmware, uptime, capacity.
  2026-12-30, 1.1.0-rc.4, QNAP NAS 0.3.0. The panel's scheduled TS-431P reading showed
  QTS 5.2.11, 2,173,587 seconds of uptime, used and free bytes for both volumes, 1.2% and
  14.7% used, and a 1,000 Mbit/s link. The existing sign-in was left untouched.
  The 22:37 and 22:42 readings went unanswered. At 22:47 the next scheduled reading succeeded,
  the failure count returned to zero and both volumes and both pools were healthy. These are
  management readings. They do not establish file share availability during the gap.
  Partly (2026-12-30): a TS-431P with 0.3.0, also the speed of its network ports. Open: the other two models.

### 20.2ae The storage of a QNAP (ADR 0109 §17)

The extension was run against recorded answers written for the tests: pools, a running rebuild, a disk that was taken out,
replaced or moved, and parts that were not read.

- [ ] **QS1** — A real NAS with storage pools: whether it answers the page of its pools, their use and state numbers.
  2026-12-30, 1.1.0-rc.4, QNAP NAS 0.3.0. The TS-431P reading contained two separate
  pool figures (7.1% and 18.3% used), both with state code 0 and health OK. Other states remain open.
  Partly (2026-12-29): the answers of a TS-431P with QTS 5.2.11 and two pools fit the extension. Read by the panel on 2026-12-30: healthy
  pools only.
- [ ] **QS2** — A disk taken out of a real NAS and put back: missing, degraded, rebuilding with its progress, ready.
- [ ] **QS3** — A real NAS on QTS 4.3 (TS-431): the parts it does not support under *Reading*.

### 20.2af Backup jobs (ADR 0111)

Checked on 2026-12-29 with PVE 9.3.1, two nodes and the panel's pool-limited token.

- [x] **BJ1** — Two jobs that start at the same second, one for a VM and one for the pool: each run found its job.
- [x] **BJ2** — A run that fails (a locked VM): critical with Proxmox's reason and one notification. The next good run
  ended it.
- [x] **BJ3** — A replication without a common snapshot: warning with the reason. It ended once the copy was made again.
- [x] **BJ4** — Archives of the last run: found, and missing for a server on a node that is gone. Deleted jobs left the page
  and ended their notification.
- [ ] **BJ5** — A job over several nodes that all take part, and a run missed because its node was off (overdue).
- [x] **BJ6** — A job onto Proxmox Backup Server and onto shared storage.
  Passed on 2026-12-30: one of each, both on a real NAS, with their runs and archives.
- [ ] **BJ7** — The notification through a real Telegram, Discord and mail account.

### 20.2ag Incidents (ADR 0112)

Checked on 2026-12-29 with PVE 9.3.1, two nodes and an NFS storage whose server was stopped and started again.

- [x] **IN1** — The storage, the device it lies on and a failed backup job form one incident. The job's notification is
  held for those who know of the storage.
- [x] **IN2** — The storage is back: the job that still has its problem is told once, and ends with its next good run.
- [x] **IN3** — A run that ends before Proxmox writes its command (`could not activate storage`) is found by its time and
  storage. This was missed in 1.1.0-beta.25.
- [ ] **IN4** — The same with a real NAS read by its extension, whose device stops answering too.
- [ ] **IN5** — The alert of a device with its storages in Telegram, Discord and a real mail account.

### 20.2ah Theme settings (ADR 0113)

Checked on 2026-12-29 (1.1.0-beta.27, development stack, headless Chrome).

- [x] **TS1** — Settings saved, applied to the open page without a reload, kept after one, and reset to the theme's defaults.
- [x] **TS2** — The dock of a server's everyday tasks on *Overview* and another tab, while scrolling, and on a phone's width.
- [x] **TS3** — The form and *Rounded corners* on Default and Compass.
- [x] **TS4** — A signed theme package with settings of its own, updated to a version that drops one. 2026-12-30,
  development panel: a theme that extends Harbor installed as 1.0.0 with three settings saved, then updated to 1.1.0
  without one of them. The dropped setting left the form and, with the next save, the account; the others stayed and
  their CSS reached the page. Found: a package of a theme that extends Harbor was refused because of Harbor's own SVG;
  the bundled themes embed their SVGs now.

### 20.2ai Icons of operating systems (ADR 0114)

Checked on 2026-12-29 (1.1.0-beta.28, development stack, headless Chrome).

- [x] **OI1** — A built-in icon, an upload and an address chosen for a system, shown in the lists and on the server page, set back to the default, and the replaced file gone from the disk. The icon of the chosen system in the reinstall dialog.
- [x] **OI2** — An SVG with a script uploaded: the script is gone from the served file, which runs nothing when opened directly.
- [x] **OI3** — An address that does not answer shows the built-in icon.
- [x] **OI4** — The lists and forms on Compass and Harbor, without saving there.
- [x] **OI5** — A panel backup with uploaded icons restored (2026-12-29, 1.1.0-beta.28, on a second install).
- [x] **OI6** — A template's own icon saved, shown for it in the list and in the server wizard, and set back to the default.

### 20.2aj Backups on a real NAS

Run on 2026-12-30 with PVE 9.3.1 (two nodes), a QNAP TS-431P with QTS 5.2.11 whose port ran at 100 Mbit/s, and Debian 13
servers with 6 GiB disks. Once with the NAS as an NFS storage of Proxmox, once through a Proxmox Backup Server 4.2 that
keeps its datastore on the NAS.

- [x] **QB1** — NFS: a server created on the NAS, backups to it (about two minutes for 680–830 MB), restore, deletion,
  snapshots on the shared disk, a live disk move to the node and back, a live migration that left the disk in place.
- [x] **QB2** — NFS: scheduled backups replace the oldest scheduled one and keep the manual ones; a backup restored from
  the other node after the server moved there.
- [x] **QB3** — Proxmox Backup Server: first and incremental backup (487 and 61 seconds), verification shown in the panel,
  restore, deletion, schedule and retention, garbage collection.
- [x] **QB4** — Proxmox Backup Server: a backup downloaded through its signed link. The disk image matches the backup by
  SHA-256, and the second use of the link is refused.
- [x] **QB5** — Both nodes cut off from the NAS for 30 minutes. The server on it kept running and went on writing
  afterwards; a backup that had just ended was recorded once the node answered. One message named the storage. Findings,
  fixed: a sync waited 20 seconds for every request about the slow node (about four minutes, now about 80 seconds), and
  the alert of a lost Proxmox Backup Server ended by itself.
- [x] **QB6** — A backup cancelled while it ran. Finding: on the slow NFS share Proxmox killed it and left the VM locked
  with an unfinished archive, both times. The error center now says so. On Proxmox Backup Server only an
  empty entry was left, and no lock.
- [ ] **QB7** — SMB and iSCSI from a real NAS.
- [ ] **QB8** — The same with the NAS at 1 Gbit/s and servers with large disks.

### 20.2al Panel modules (ADR 0115)

Checked on 2026-12-30 with the module of `docs/examples/server-summary`, installed from a signed package on a disposable
panel, in Chrome.

- [x] **MD1** — The page, its menu entry, a read and a write route, the toast and the dark theme.
- [x] **MD2** — From inside the frame: the panel's page, cookies and storage, requests to the panel and outside, an outside
  image, an inline script, a popup and navigating the panel or the frame to another site are all refused.
- [x] **MD5** — A module's page and its page under *Extensions* on Harbor and Compass.
- [x] **MD6** — Automated, 2027-01-01, after rc.5. An Owner saw no inventory until nodes were
  selected. Other administrators saw only the intersection with their own scope. Reusing a key
  across accounts and deleting it in one left the other intact. Legacy shared rows stayed hidden.
- [x] **MD7** — Automated, 2027-01-01, after rc.5. Two invocations in the same hour made one
  request using fake DNS and HTTP. Only the approving account saw the saved text. A reserved
  address received no request. An update cleared both approvals. Both dashboard templates
  displayed markup as text and omitted the widget in a single-node view.
- [x] **MD8** — 2027-01-01, disposable rc.6 candidate (9e3bf9a0), signed test module, two
  Owners, SQLite and file cache. Times in UTC. Two manual invocations at 09:13:47 made
  one real GET to https://registry.npmjs.org/vue/3.5.24. At 10:00:00 the scheduler
  made one more. Both returned HTTP 200 and the module verified the package and version
  before returning 204. A repeat at 10:00:30 sent nothing. Only the approving Owner saw
  the card. We revoked both approvals at 10:00:31. At 11:00 the scheduler ran again.
  At 11:00:30 the totals were still two reads and two successful module runs.
  No simulated HTTP, DNS or clock. An earlier GitHub Raw trial succeeded once and timed
  out on a fresh run (502). The npm endpoint was used for both hour boundaries.
- [x] **MD9** — 2027-01-01, rc.6 candidate. Upgraded disposable rc.5 schemas on MariaDB
  10.11.20, 11.8.10 and 13.1.2. All three migrations completed on each version. No automatic
  node, feed or schedule grant appeared. The old shared entry remained hidden. Two Owners
  wrote independent values under the same key. Deleting one Owner removed just that row
  and retained the other Owner's value and the original shared row. Repeated with the SDK
  changes at e3e89063. Billing reports were off and there was no queued setup grant.
  Seeding a private schema preserved the old key. A quota failure on the second write
  rolled back both the first write and the revision on all three databases.
- [x] **MD10** — 2027-01-01. The server report example returned 200 using its offline
  fixture. Coverage includes denied roles (including Owner), invalidated asset tokens,
  stale resource links, billing ownership and both token scopes, replacement of a queued
  setup approval and replay of a completed job. The 27 module tests passed. Both bundled
  layouts tested role selection and the default-off billing and setup controls.

These checks used the 1.1.0-rc.4 development build at `5aef9a17`, with a disposable owner and SQLite.

- [x] **MD3** — Chrome loaded Server summary behind nginx on both Debian 13 (systemd container,
  native PHP 8.4 FPM and the installer's nginx templates) and Compose (PHP 8.5 FPM and the production
  nginx template). The frame and the summary API returned 200. The frame showed the empty server
  list and the shared note field. The Debian setup was assembled manually.
- [x] **MD4** — Updated the Compose module with a Vue 3.5.44 ES bundle built by Vite. Chrome rendered
  the result of the frame's GET request, `Vue summary 200 complete=true`. The library build needed
  `publicDir: false` to omit unrelated panel assets and a build-time value for `process.env.NODE_ENV`.

### Compose upgrade button (2026-12-30)

- [ ] **UB3** — In a disposable 1.1.0-rc.3 stack with the rebuilt rc.4 frontend, the panel verified
  a fresh backup and passed preflight. Chrome submitted the upgrade to rc.4 and showed *Queued*.
  The updater failed and rc.3 stayed live. Repeating its command with `--verify-images` identified
  the local console proxy image as a mismatch against the signed release list. A successful button
  upgrade still needs matching published images. The separate CLI run is recorded under I3.

### 20.3 Totals with the audit

The audit adds 60 checks. B2 passed on 2026-12-18 and is counted.

The audit also found identifiers used twice: T1–T7 in §2.4 and §6, R1–R4 in §2.8 and §11.
References qualify them by section, and the new prefixes (AD, AP, SV, RP, MP, PS, BG) are
used nowhere else.

| Scope | Unique | Verified | Partial | Automated only | Untested | Blocked | Failed | Verified share |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| §§2–18 | 172 | 148 | 9 | 0 | 2 | 13 | 0 | 86.0% |
| §20 new checks | 60 | 60 | 0 | 0 | 0 | 0 | 0 | 100.0% |
| **All** | 232 | 208 | 9 | 0 | 2 | 13 | 0 | 89.7% |

The §§2–18 row counts the checkbox entries outside §§4–5, §11 R4 and H2, without the seven
duplicates, as in the 1.0.3 reconciliation. With evidence through 2026-12-24, 217 of 232 checks (93.5%) have some real-system coverage, including partial evidence. The billing
modules (§§4–5) stay outside the scope. The Windows checks passed on Server 2022, which counts for every version.

## 2027-01-01 · Security checks and energy display (1.1.0-rc.6 lab)

- The host report began with 15 PHP findings, one Redis finding and one
  nginx finding. Updated the four PHP services from 8.5.13 to 8.5.14 with
  SMB support retained. The next check no longer listed the PHP findings.
  Both stable nginx image tags resolved to the running 1.30.9 build.
  No Unit executable, process or package was found in the eight containers.
  Tested that the Unit Java advisory is excluded without removing a separate
  nginx advisory or recording a fictitious patch.
- Redis 8.12.1 → 8.12.2. Verified the RDB and all 747 keys across the
  transition. Both RESTORE commands were unavailable on the running service.
  [CVE-2026-156562](https://github.com/advisories/GHSA-j422-gw6v-fmwp)
  remains open pending a vendor fix. This mitigation applies to the lab.
  The login endpoint returned HTTP 200 after service recovery.
- The real NVD HTTPS endpoint returned results for QEMU, Linux kernel and
  cPanel in an isolated run. These are public search results. No guest was
  probed. Covered stale results, range boundaries, queue validation and the
  disabled setting with fixture tests.
- Reproduced the visual cause of the first-day energy block from the chart
  logic. A single reading used all available width and the maximum height.
  A one-day period now shows its date and kWh as text. No tariff, meter
  reading or projection calculation changed.
- Disposable suite on the change branch passed Pint, PHPStan and 3,032
  PHP tests (28,699 assertions, 23 skipped). The read-only vendor mount
  prevented writing the optional Pest result cache. Frontend formatting,
  lint and types passed. Vitest passed 790 tests with 2 skipped, including
  unchanged, changed and interrupted reloads, CVE filtering and the single
  daily reading in both layouts. Default, Compass and Harbor builds passed.

### Deployment verification for [#562](https://github.com/proxmotion-devs/proxmotion/pull/562)

- All 17 pull request checks passed. The lab checked out merge commit
  89dc7982. All three theme builds passed verification. All eight containers
  were running and both /login and /up returned HTTP 200.
- The fresh checks returned zero findings across 220 panel components and
  one host finding, Redis CVE-2026-156562. The Unit Java CVE was absent
  from both the current findings and remediation history. Rechecked that
  Redis did not expose either RESTORE command.
- The catalog returned 24 entries. QEMU showed two package rows and 20
  notices. The delayed Proxmox VE job returned six public notices and
  the inventory showed eight package rows. Separate live HTTPS tests also
  returned notices for VirtIO, FreeBSD, Windows Server, Plesk, Ubuntu,
  nginx, PHP, Redis and Ceph. FreeBSD returned no point-release metadata.
  These counts describe feed coverage, not confirmed host exposure.

## 2027-01-01 · Module route validation and Cloudflare PTR provider

- Issue #546 follow-up: isolated SDK route schemas reject unexpected or
  incorrectly typed request fields before execution. Route view permissions
  are checked for administrators, including those already granted access to
  the module. Offline management routes accept JSON request fixtures.
  The full disposable PHP suite passed 3,034 tests (28,709 assertions,
  23 skipped).
- Issue #558: mocked Cloudflare zone resolution, active token verification,
  PTR creation, replacement, deletion, idempotent deletion and a sanitized
  rate-limit failure passed alongside the existing PowerDNS suite (23
  tests, 144 assertions). Credential encryption and write-only editing
  passed. The full run passed 3,034 tests and found two untranslated keys
  in one translation assertion. Both keys were added and the eight focused
  translation and Cloudflare tests passed on the corrected source.
  The lab has no approved Cloudflare reverse zone/token for a live DNS
  write test. Existing DNS assignments were left intact.
- Cloudflare frontend formatting, lint, Vue types, 10 networking tests and
  all Default, Compass and Harbor builds passed on the corrected tree.

### Lab verification after #563 and #564

- Both PRs passed all 17 GitHub checks and were squash-merged.
  The lab was fast-forwarded to 4e38d865. All three built themes verified.
  All eight containers were running; /login and /up returned HTTP 200.
- The installed SDK command scaffolded and validated a temporary module,
  ran its GET route, accepted a valid typed POST (exit 0) and rejected an
  incorrectly typed POST (exit 1). No live module store or inventory was
  used by these offline requests.
- The lab driver factory resolved CloudflareDnsDriver and publishes() was
  true. There was one existing DNS provider and no configured Cloudflare
  provider. Live Cloudflare PTR changes remain unverified pending an
  authorized reverse zone and token.
- U2 continuation: over a six-hour window before deployment, all three
  monitored servers recorded 72 samples each. Maximum interval was 303
  seconds in each series, with no recurrence of the earlier 510-second
  gap. All 24 product catalog caches reported successful refreshes.
  The deployed security report showed zero panel component findings and
  one host finding (the previously mitigated Redis advisory).

## 2027-01-02 · Scoped module events, notices and monitoring presentation

- Issue #546 SDK completion: a declared completed-task capability returns
  only bounded, scoped task facts. Tests covered allowed and denied
  server events, no task input disclosure, notice rate limiting, denied
  arbitrary notice codes and revocation. 35 focused tests passed with
  564 assertions. Full PHP checks passed with 3,038 tests, 28,746
  assertions and 23 skipped. The SDK guide and ADR 0115 document
  equivalent safe mechanisms and excluded native access.
- Updates: preflight review appears above the tabs and expands on
  outstanding checks when the managed upgrade card does not already
  show the blockers. Installed host advisories precede inventory and
  the public CVE catalog is collapsed until opened or filtered.
  Energy: compact daily bars expose date, kWh and missing samples
  without spreading sparse days over the full width. Both layouts pass
  the 20 focused page tests. All 160 frontend test files passed (793
  tests, 2 skipped), lint and types passed, and all three theme builds
  passed.
- The independent presentation branch also passed composer ci:agent
  (3,037 PHP tests, 28,733 assertions, 23 skipped).

### Deployment verification for #565 and #566

- Both PRs passed all 17 checks and were squash-merged. The lab
  fast-forwarded to 86a8aff9; all three built themes verified and
  /login and /up returned HTTP 200. Queue workers restarted normally.
- On the real lab PHP runtime, a temporary scaffolded module invoked
  the new event and notice interfaces with offline fixtures. Both
  returned exit 0. No live notification was sent.
- In the authenticated Chrome lab, the outdated (over 24 h) backup
  warning and backup link appeared before the update tabs. The Security
  view showed the Redis advisory, collapsed installed inventory and
  public catalog, and the separate panel component report.
- The Energy page displayed the two measured daily estimates in
  adjacent horizontal rows (10.14 and 5.89 kWh, total 16.03 kWh) with
  their dates and proportional bar lengths.
- U2: all three monitored servers had 72 samples over the preceding
  six hours; maximum gap was 305 seconds. Three of 24 public catalog
  requests failed temporarily and preserved their prior results.
- Reviewed #567. Its proposed disable_classes hardening is ineffective
  under PHP 8.5 (the directive was removed). Confirmed on lab PHP
  8.5.14 with a harmless internal-class instantiation. This needs
  correction before the PR is treated as a complete security fix.

## 2027-01-02 · PR #567 sandbox and rollback review

- PHP 8.5.14 confirmed that disable_classes is removed and a harmless
  internal class constructor remains available. The replacement is a
  fail-closed Linux Landlock/seccomp launcher with exact linked-library
  reads, read-only package files, no direct sockets or child processes,
  closed inherited descriptors and no new privileges.
- On the lab-equivalent PHP 8.5.14 image, 73 focused tests passed with
  678 assertions, including kernel checks independent of disabled PHP
  functions, module/device protocols and the original security fixes.
  Full disposable PHP checks passed with 3,051 tests, 28,811 assertions
  and 23 skipped (PHP 8.5.13 test image).
- Native restore now checks actual MariaDB --sandbox support before
  touching the database. The lab client returned exit 0 for an unknown
  option with --help, so exit status alone was insufficient. The
  isolated installer regression suite and ShellCheck passed. No actual
  database restore was attempted.
- The ongoing lab U2 check found 72 samples per server in the last six
  hours (three servers, maximum gap 303 seconds). 22 public catalogs
  refreshed successfully; two temporary failures retained prior data.
  The host report retains the one mitigated Redis advisory.

- PowerDNS SSRF review confirmed existing per-answer DNS checks, DNS
  pinning and redirect/proxy denial. Private LAN addresses intentionally
  remain usable for operator-configured DNS. Added base-URL validation,
  legacy invalid URL hiding, no URL flash or raw upstream errors, and
  mixed-DNS/credential tests. Focused suite: 41 tests, 236 assertions;
  corrected a nullable array offset flagged by PHPStan. Full suite then
  passed 3,054 tests, 28,833 assertions, 23 skipped.
- The first GitHub CI run of the kernel launcher failed one diagnostic
  assertion on newer Python: ctypes warned that implicit packed MS
  layout is deprecated. The kernel path-rule struct was already the
  correct size, but stderr changed the expected failure message. Encode
  the kernel's packed u64/s32 fields explicitly using struct.pack.
  Final rc.7 targeted verification on PHP 8.5.14 passed 64 tests,
  315 assertions (extension, PowerDNS, Cloudflare and translations).
  All three frontend theme builds passed.
