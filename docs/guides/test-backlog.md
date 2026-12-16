# Test backlog (1.0.3)

Real-system verification backlog, opened on 2026-12-14 for 0.1.9-rc.2 and reconciled
against GitHub records through 1.0.3.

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
- [ ] **E5** — Choose a target storage of another type (ZFS from LVM-thin) → refused before
  any task starts (`Storage::copiesTo()`). Partial on 2026-12-16 UTC (PVE 9.3.1):
  LVM-thin → Ceph RBD was refused with the incompatible-storage reason before a move or
  task was created. The guest stayed on the source. ZFS was unavailable in the lab, so
  the original LVM-thin → ZFS case remains open.
  - **PARTIALLY_VERIFIED** — RBD refusal passed. ZFS was unavailable. See PR #160.
- [x] **E6** — Choose a server that already has a running task → refused for that server
  only (*Another task is still running*). Verified 2026-12-16 UTC (PVE 9.3.1). A real reboot task
  was running when the two-guest evacuation service request was sent. The busy guest
  received that refusal, completed its reboot and stayed on the source. The second guest
  completed its live move and was running on the peer.
  - **VERIFIED** — The busy guest alone was refused in the live batch. See PR #160.
- [ ] **E7** — Ten servers at once → moves run one after another per server without
  overlapping locks; none stuck; the audit log has `node.evacuation_requested` with the list.
  - **NOT_TESTED** — No ten-guest evacuation, lock/queue reconciliation and audit entry are recorded. [PR
    #110](https://github.com/proxmotion-devs/proxmotion/pull/110)
- [x] **E8** — Stopped server in the selection → offline migration with `targetstorage`;
  stays stopped on B. Verified 2026-12-16 (PVE 9.3.1): a stopped server moved offline and stayed stopped.
  - **VERIFIED** — Selected stopped guest moved offline and stayed stopped. [lab-16](#lab-16)
- [ ] **E9** — A pool-limited token (the permission check's exact privileges) → same as E2.
  - **NOT_TESTED** — The day's token was pool-limited. E2's two-running-guest scenario was still absent.
    [lab-16](#lab-16)

### 2.2 Dashboard totals and breakdowns

*Needs:* at least two online nodes with running guests.

- [ ] **D1** — CPU card: total GHz = Σ(threads × `cpuinfo.mhz`) of the nodes shown; in use =
  that × CPU share. Compare with `lscpu` / *Summary* of each node (model and MHz). Run on 2026-12-16 (PVE 9.3.1): 192 threads × 2300 MHz = 441.6 GHz, as shown.
  - **PARTIALLY_VERIFIED** — Total GHz matched the reference. Used GHz versus the measured CPU share is
    unrecorded. [lab-16](#lab-16)
- [ ] **D2** — CPU card on a node whose CPU scales its clock (`mhz` changes between reads) →
  figure moves with it, no error.
  - **NOT_TESTED** — No reading with changing reported clock frequency is recorded. [lab-16](#lab-16)
- [ ] **D3** — Memory card: total and used equal the sum of the nodes' *Summary* figures
  (within one refresh). Run on 2026-12-16 (PVE 9.3.1): 251.5 GiB in all, the sum of the four nodes.
  - **PARTIALLY_VERIFIED** — Total memory matched the four-node sum. Used memory was not quantified in the
    record. [lab-16](#lab-16)
- [ ] **D4** — Storage card: total and used count a shared storage (NFS, PBS) once per
  cluster, local storages per node; compare with *Datacenter → Storage*.
  - **PARTIALLY_VERIFIED** — K12 verifies local accounting. Shared NFS/PBS total and used values counted once
    per cluster remain open. [lab-16](#lab-16)
- [ ] **D5** — Each card opens its per-node breakdown, closes on a second click; only one open
  at a time. Run on 2026-12-16 (PVE 9.3.1): the CPU and memory cards; opening one closes the other, a second click closes it.
  - **PARTIALLY_VERIFIED** — CPU and memory toggles and mutual exclusion passed. The storage card was not
    recorded. [lab-16](#lab-16)
- [ ] **D6** — Storage cards folded under each node row, shared ones under their own row; the
  count of storages needing attention matches the warnings shown when unfolded.
  - **NOT_TESTED** — The node page and local storage totals do not establish the folded shared row and
    warning-count agreement. [lab-16](#lab-16)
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
- [ ] **N2** — *Line* row = nodes' interface counters (Proxmox node RRD `netin`/`netout`) →
  compare with `ip -s link show <nic>` deltas over 30 s on the node.
  - **NOT_TESTED** — The flood observation in N5 is separate from a timed comparison with interface byte
    counters. [lab-16](#lab-16)
- [ ] **N3** — *Nodes and local network* = max(0, line − servers); never negative, even while a
  guest bursts faster than the node RRD updates. Run on 2026-12-16 (PVE 9.3.1): line 350.5 Mbps, servers about 0.16, rest 350.3.
  - **PARTIALLY_VERIFIED** — The steady-state subtraction matched. The burst crossing the stale line reading
    and the zero floor were not recorded. [lab-16](#lab-16)
- [ ] **N4** — With all guests stopped → large figure `0 bps`; line equals the rest.
  - **NOT_TESTED** — Near-zero guest traffic in N5 does not establish the all-stopped case. [lab-16](#lab-16)
- [x] **N5** — On the nested lab under ESXi (promiscuous vSwitch, see §19) → line high (flood),
  servers near 0, rest ≈ line. Verified 2026-12-16 (PVE 9.3.1): as N3, the line flooded by the promiscuous vSwitch.
  - **VERIFIED** — The real nested ESXi flood and the difference from guest traffic were recorded, including
    the environment explanation in §19. [lab-16](#lab-16)
- [ ] **N6** — *Guests with the most traffic* list: the iperf3 guest first, its link opens
  the panel's server; a VM the panel does not manage is listed without a link; empty state
  when nothing runs. 2026-12-16 (PVE 9.3.1): the list is ordered by traffic and each panel server links to its page; the iperf3 case, an unmanaged VM and the empty state not tried.
  - **PARTIALLY_VERIFIED** — Sorting and managed guest links passed. Controlled top talker, unmanaged guest
    and empty state remain open. [lab-16](#lab-16)
- [x] **N7** — A guest restarted between two readings (counters reset) → no negative or huge
  spike; it simply reappears from the next reading. Verified 2026-12-16 (PVE 9.3.1): a guest restarted between two readings was missing from one reading and counted again from the next; no negative value or spike.
  - **VERIFIED** — Counter reset observed between readings without a negative delta or spike.
    [lab-16](#lab-16)
- [x] **N8** — Live migration of a busy guest → no double count across the two nodes. Verified 2026-12-16 (PVE 9.3.1): a live migration (129 → 127) under about 160 Mbit/s of guest traffic counted nothing twice; the traffic moved from the source node to the target after one empty reading.
  - **VERIFIED** — Busy live migration counted traffic once. [lab-16](#lab-16)
- [ ] **N9** — Breakdown table columns *Line*, *Servers*, *Nodes and local network* add up per
  node.
  - **NOT_TESTED** — No per-node column reconciliation is recorded. [lab-16](#lab-16)

### 2.4 Recent tasks

- [x] **T1** — Section folds and unfolds; the choice survives a reload (localStorage key
  `proxmotion.dashboard.tasks-open`). Verified 2026-12-16 (PVE 9.3.1).
  - **VERIFIED** — Fold state survived reload. [lab-16](#lab-16)
- [ ] **T2** — Filters *Panel / Proxmox* and *Running / Succeeded / Failed*: each narrows the
  list; *Running* also lists queued panel tasks. 2026-12-16 (PVE 9.3.1): *Panel*, *Proxmox*, *Failed* and both together narrow the list as expected; *Running* not tried.
  - **PARTIALLY_VERIFIED** — Panel, Proxmox and Failed filters passed. Succeeded and Running with queued jobs
    remain open. [lab-16](#lab-16)
- [x] **T3** — *Show more* adds 15 rows each time, up to 150; disappears when there are no
  more. Verified 2026-12-16 (PVE 9.3.1) after a fix: a refresh in flight with the old `tasks_limit` answered after *Show more* and put the old list back, so the button vanished at 45 tasks (PR #142); then 15 → 150 in steps of 15, kept across refreshes.
  - **VERIFIED** — 15 to 150 and persistence across refreshes recorded in [PR
    #142](https://github.com/proxmotion-devs/proxmotion/pull/142); S4 adds load and a timing requirement.
    [lab-16](#lab-16)
- [ ] **T4** — Open a row: user, UPID, start, end, duration or *Running for*, full error text. 2026-12-16 (PVE 9.3.1): a failed panel task opens with start, end, duration, the full error and a link to the server; a Proxmox row (user, UPID) not opened.
  - **PARTIALLY_VERIFIED** — Failed panel task details passed. Proxmox row identity and running duration
    remain open. [lab-16](#lab-16)
- [x] **T5** — Open a node shell (`vncshell`) from Proxmox's UI → row named *Shell on the
  node*, running while the window is open, with the console/shell note; ends when closed. Verified 2026-12-16 (PVE 9.3.1): a node shell opened through the API and kept open showed as *Shell on the node*, *Running*, with the console/shell note in its details; it ended when the websocket closed, and the dashboard showed it ended at its next reading of the node's tasks.
  - **VERIFIED** — The actual Proxmox shell task showed the expected name, running state, note and end on
    close. [lab-16](#lab-16)
- [ ] **T6** — A Proxmox task of a panel server (e.g. `qmstart` from Proxmox's UI) links to
  that server; a terminated server's link says *(Terminated)* and still opens its page. 2026-12-16 (PVE 9.3.1): `qmstart` tasks of root@pam (live migration, restarts from the shell) link to their server; a terminated server's link not tried.
  - **PARTIALLY_VERIFIED** — Links for current servers passed. The terminated label and link remain open.
    [lab-16](#lab-16)
- [ ] **T7** — The running spinner turns with the OS's *reduce motion* on (slower) and off.
  - **NOT_TESTED** — Neither OS motion setting was recorded. [lab-16](#lab-16)

### 2.5 Banner alerts and the terminated list window

- [ ] **A1** — Dashboard banner: *Ignore* on one alert hides it for this administrator only
  (check with a second administrator); it returns when what it counts changes (e.g. a second
  node goes offline). 2026-12-16 (PVE 9.3.1): *Ignore* hid the failed-tasks alert and the bell count, and it came back with the next failed task; a second administrator not tried.
  - **PARTIALLY_VERIFIED** — The alert returned after the count changed. A second administrator was not
    checked. [lab-16](#lab-16)
- [ ] **A2** — *Ignore all* hides every current alert; the bell shows the same state. 2026-12-16 (PVE 9.3.1): *Ignore all* hid the banner; the bell not compared.
  - **PARTIALLY_VERIFIED** — The banner cleared. Agreement with the bell was not recorded. [lab-16](#lab-16)
- [ ] **A3** — *Panel settings → Servers → Terminated servers*: set 1 day; a server
  terminated two days ago leaves *Show deleted servers*; its page, tasks and audit entries
  still open from direct links and the task list. 0 = always listed. Run on 2026-12-16 (PVE 9.3.1): with 1 day, a server terminated two days ago left *Show deleted servers* while servers terminated that day stayed; its page still opened from a direct link. 0 lists it again.
  - **PARTIALLY_VERIFIED** — One-day filtering, zero-day reset and direct server URL passed. Task and audit
    links remain open. [lab-16](#lab-16)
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
- [ ] **K2** — Same with `lock: clone` left by a stopped template copy → message names both
  `qm unlock` and `qm destroy`. 2026-12-16 (PVE 9.3.1): the terminate failed naming only `qm unlock`; `qm destroy` is named only by the template copy's own error. After `qm unlock` a retry terminated the server.
  - **FAILED** — Termination named only the unlock operation. The destroy hint appeared in the template-copy
    error, a different operation. [lab-16](#lab-16)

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
- [ ] **K5** — Move a server's disks while it runs (an old cloud-init copy kept), then move the
  server to another node or cluster → `servers.stale_volumes` is empty after the move, and
  nothing is deleted on the new node at its next restart. Same after a reinstall. 2026-12-16 (PVE 9.3.1): after a move to another node `stale_volumes` was empty and a restart there deleted nothing; cloud-init done. The old copy on the source node was left (destroyed by hand). After a reinstall not tried. Finding: a server move with disks on two storage types (after a partial disk move) passed the panel's check, which looks at the boot disk only; Proxmox aborted it cleanly (*cannot migrate from storage type 'zfspool' to 'lvmthin'*).
  - **PARTIALLY_VERIFIED** — Intra-cluster move and subsequent restart passed. Cross-cluster move and
    reinstall remain open. [lab-16](#lab-16)
- [ ] **K6** — A server with a second data disk (`scsi1`) on a storage Proxmox refuses it for:
  move its disks → the move fails after the boot disk moved; the server page names the boot
  disk's new storage (`storage_id`). 2026-12-16 (PVE 9.3.1): not reproduced. A passed-through `scsi1` (`/dev/loop0`) is skipped by design (`MoveDiskPipeline::volumes()`): the move succeeded with the boot disk and cloud-init drive on the new storage. A volume Proxmox refuses was not found on the lab (`zfs-test` is sparse).
  - **NOT_TESTED** — A host device was skipped by design in the attempted setup. No permanent error from a
    managed data volume after the boot disk moved was exercised. [PR
    #125](https://github.com/proxmotion-devs/proxmotion/pull/125) supplies automated evidence.
    [lab-16](#lab-16)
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
- [ ] **K9** — *Add to pool* for a VM that is in another pool → reported failed
  (*already a pool member*), no `vm.added_to_pool` entry, the VM stays in its pool. 2026-12-16 (PVE 9.3.1): with the pool-limited token Proxmox refused it first with `403 … (/vms/199, Permissions.Modify|VM.Allocate)`, shown under the VM, which stayed in its pool; *already a pool member* cannot be reached with that token.
  - **NOT_TESTED** — [PR #139](https://github.com/proxmotion-devs/proxmotion/pull/139) records missing
    privileges before the membership check. The intended rejection and audit behavior remain untested. See T14
    for the observed token refusal. [lab-16](#lab-16)
- [ ] **K10** — Move a running server's disks LVM-thin → `dir`, then back to LVM-thin, then once
  more to `dir` → the cloud-init drive left on `dir` by the first move (`<vmid>/vm-<vmid>-cloudinit.qcow2`)
  is found and deleted before the third move; nothing of another VM is touched. Run on 2026-12-16 (PVE 9.3.1): zfs → `dir` → zfs → `dir` with restarts from Proxmox passed. Proxmox itself deletes a `dir` copy in use (`delete=1`), so none became stale; LVM copies are sometimes deleted by Proxmox, sometimes left in use.
  - **PARTIALLY_VERIFIED** — The run used ZFS and directory storage, and no stale directory copy was created.
    The LVM-thin path with a stale qcow2 copy was not exercised. [lab-16](#lab-16)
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

- [ ] **K13** — Replace a test server's VM by hand in Proxmox (delete it, create another VM with
  the same VMID, a new MAC and another name) → *Stop*, *Reboot*, *Apply again*, a snapshot, a
  backup, a restore, *Change resources*, the console, *Read from the server* and terminate are
  all refused (*was not created by Proxmotion for this server*); the VM is untouched. 2026-12-16 (PVE 9.3.1): see K28 (same name); *Apply again*, a restore and *Read from the server* not tried.
  - **NOT_TESTED** — K28 uses the same name and a different operation set. The different-name scenario is
    unrecorded. [lab-16](#lab-16)
- [ ] **K14** — A server adopted before 0.1.9-rc.4 (no Proxmotion notes): power, snapshot,
  console and app install still work (its MAC address matches).
  - **NOT_TESTED** — Legacy adoption without notes and the listed follow-up operations lack real evidence as a
    scenario. [PR #112](https://github.com/proxmotion-devs/proxmotion/pull/112)
- [ ] **K15** — A server moved to another location (new MAC written by the move): later
  operations still work; a restore of a backup taken before the move still works.
  - **NOT_TESTED** — T8 proves readdressing during the move. A later restore of a pre-move backup and
    ownership of the changed MAC are unrecorded. [lab-16](#lab-16)
- [ ] **K16** — Create a server, and before its clone starts create a VM with its VMID on the
  other node of the cluster → the create fails at the clone with nothing deleted; the other VM is
  untouched.
  - **NOT_TESTED** — No record of a foreign VM taking the reserved VMID before clone. [PR
    #112](https://github.com/proxmotion-devs/proxmotion/pull/112)
- [ ] **K17** — A move to another cluster whose target VMID is taken on the target cluster
  during the source's shutdown → the move fails before `remote_migrate` with *VMID … is no
  longer free on the target cluster*.
  - **NOT_TESTED** — [PR #148](https://github.com/proxmotion-devs/proxmotion/pull/148) observed a VMID taken
    before placement. The post-reservation race has automated coverage only. [lab-16](#lab-16)
- [ ] **K18** — Restore a backup over a server whose VM was deleted by hand while another VM now
  holds its VMID on another node → refused; nothing restored over the other VM.
  - **NOT_TESTED** — No matching real restore refusal on a foreign VMID hosted on another node. [PR
    #112](https://github.com/proxmotion-devs/proxmotion/pull/112)
- [ ] **K19** — Incoming move token with `Pool.Allocate` but without `Pool.Audit` → the
  permission check of the target cluster names `Pool.Audit` as missing; with both, *Finish the
  move* of a move whose VM is already in the pool succeeds.
  - **NOT_TESTED** — No real evidence for the incoming-token privilege omission and subsequent Finish the move
    with exactly those privileges. [PR #113](https://github.com/proxmotion-devs/proxmotion/pull/113)
- [ ] **K20** — Two disk moves queued at once to one shared storage (Ceph or NFS) from two
  nodes → the second is refused when both together do not fit.
  - **NOT_TESTED** — No two-node competition for shared disk-move capacity was recorded. [PR
    #111](https://github.com/proxmotion-devs/proxmotion/pull/111)
- [ ] **K21** — Adopt a VM whose notes say `Managed by Proxmotion. Server <uuid>` of a server
  that still exists → refused; once that server is terminated, adopting it works.
  - **NOT_TESTED** — No real refusal and subsequent adoption after the notes' owning server was terminated.
    [PR #112](https://github.com/proxmotion-devs/proxmotion/pull/112)
- [ ] **K22** — A template copy whose VMID was taken on the cluster before its clone → the copy
  fails, nothing is deleted.
  - **NOT_TESTED** — No real template-copy VMID race was recorded. [PR
    #112](https://github.com/proxmotion-devs/proxmotion/pull/112)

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
- [ ] **K28** — Replace a test server's VM by hand in Proxmox with a VM that has the **same
  name** (`vmName`), a new MAC address and no Proxmotion notes → stop, power, configure,
  reinstall, rebuild and terminate are all refused; the foreign VM is untouched. Run on 2026-12-16 (PVE 9.3.1): stop, reboot, password reset, snapshot, backup, change resources, console, reinstall and terminate refused; the foreign VM untouched. *Rebuild from scratch* not tried.
  - **PARTIALLY_VERIFIED** — The same-name replacement was protected from the recorded actions. Configure and
    Rebuild from scratch were not demonstrated for this scenario. [lab-16](#lab-16)

### 2.6d Continuation ownership, multi-disk moves, backup cancellation and host pinning (0.1.10-beta.4)

- [ ] **K29** — Move a multi-disk VM (`scsi0` 40 GiB + `scsi1` 80 GiB) to a storage with
  50 GiB free → refused before queuing; with 150 GiB free → both disks move, ISO CD-ROMs
  whose filename contains `cloudinit` stay untouched.
  - **NOT_TESTED** — No real two-disk capacity boundary and ISO-preservation run recorded. [PR
    #120](https://github.com/proxmotion-devs/proxmotion/pull/120)
- [ ] **K30** — Cancel a running backup while `vzdump` is starting and block the first status
  poll → `StopProxmoxTask` stops `vzdump` and deletes any untracked archive.
  - **NOT_TESTED** — G9 and the earlier post-completion cancellation cover different timing. The
    startup/first-status interruption is unrecorded. [PR
    #120](https://github.com/proxmotion-devs/proxmotion/pull/120)
- [ ] **K31** — Send `POST /forgot-password` with a forged `Host` header against a native
  HTTPS install → nginx closes the connection (`444`), and behind a proxy Laravel pins reset
  links to `APP_URL`, returns a uniform response for unknown emails, and throttles after
  5 requests/minute per IP.
  - **NOT_TESTED** — The native HTTPS and proxy password-reset behavior has automated evidence. No matching
    deployed result is recorded. [PR #120](https://github.com/proxmotion-devs/proxmotion/pull/120)
- [ ] **K32** — Run two `usage:collect` processes concurrently against a live cluster →
  traffic deltas are counted once and daily usage rollups weight partial-null hours by valid
  observation counts.
  - **NOT_TESTED** — No real concurrent collectors and weighted partial-null rollup check recorded. [PR
    #120](https://github.com/proxmotion-devs/proxmotion/pull/120)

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
- [ ] **R3** — Console keyboard and clipboard (1.0.0): the customer console's paste panel lists
  the six layouts; text with letters the chosen layout lacks is refused before any key is sent;
  `root` typed into the login prompt with *English (US)*. 2026-12-16 (PVE 9.3.1); the Unicode
  clipboard (needs VNC clipboard in Proxmox and the guest's clipboard tools) and the Turkish,
  German and French layouts against a guest set to them not tried.
  - **PARTIALLY_VERIFIED** — Layout list, rejection and English typing recorded. Guest-matched layouts and
    Unicode clipboard remain open. See [PR #129](https://github.com/proxmotion-devs/proxmotion/pull/129).
    [lab-16](#lab-16)
- [ ] **R4** — Themes (1.0.0): the Themes page lists Default (active) and Harbor; a Harbor
  build missing from the installation is reported and its *Activate* disabled. 2026-12-16;
  activating a built Harbor not tried.
  - **PARTIALLY_VERIFIED** — Missing build behavior recorded. [PR
    #150](https://github.com/proxmotion-devs/proxmotion/pull/150) later enabled Activate with built assets;
    successful activation is unrecorded. [lab-16](#lab-16)

## 3. Regression after a lab reinstall

From [remaining-verification.md §4.0](remaining-verification.md#40-regression-on-the-reinstalled-lab-018-rc7).
Follow the handoff order. This group requires evidence from the reinstalled lab.

- [ ] **G1** — Add the cluster and node D with pool-limited tokens; once without `Pool.Audit`
  and once without `Datastore.Audit` on `/storage` → the permission check names exactly the
  missing privilege; with the right token nothing missing or excess; nodes, storages,
  bridges, templates, storage health synced.
  - **PARTIALLY_VERIFIED** — Pool-limited permissions and sync have real coverage. The reinstall-lab omission
    checks for both privileges are unrecorded. [lab-16](#lab-16) [lab-11](#lab-11)
- [ ] **G2** — Templates: `build-templates.sh` (Debian 12/13, Ubuntu 22.04/24.04/26.04,
  AlmaLinux 8/9, Rocky 9), Windows Server 2022, FreeBSD 14/15; *Copy to a node* of one
  template; a copy to a storage of another type refused before cloning; a copy whose clone
  fails deletes only its clone.
  - **PARTIALLY_VERIFIED** — Some templates and copy cases passed. The complete rebuild set and failed-clone
    isolation on the reinstalled lab remain open. [lab-16](#lab-16) [lab-10](#lab-10) [lab-07](#lab-07)
- [ ] **G3** — Create, reinstall and *Rebuild from scratch* one server of each family (Debian,
  Ubuntu, AlmaLinux, Windows, FreeBSD), full and linked clone → *Active* after cloud-init /
  Windows setup; all checks from inside pass. 2026-12-16 (PVE 9.3.1): Debian 12/13 and Ubuntu 22.04/24.04 created with every check passed, a reinstall as a linked clone (LVM-thin `base-9000-disk-0`) and a reinstall onto another OS; AlmaLinux, Windows, FreeBSD and *Rebuild from scratch* not tried. 2026-12-16 (PVE 9.3.1), later: AlmaLinux 9.9 (SELinux enforcing, template made with `virt-customize` and `build-templates.sh`) created with every check passed, reinstalled as a linked clone, and *Rebuild from scratch* from the server page (hostname typed) after a create forced to fail at `wait_agent` passed. Windows and FreeBSD not tried.
  - **PARTIALLY_VERIFIED** — Debian, Ubuntu, AlmaLinux and a forced rebuild give partial regression coverage.
    Windows, FreeBSD and the full operation/clone matrix remain open. [lab-16](#lab-16)
- [ ] **G4** — Power: start, shutdown (and a guest ignoring it), stop, reboot; suspend in
  *Shutdown* and *Pause*; unsuspend → states match Proxmox; shutdown timeout honoured. 2026-12-16 (PVE 9.3.1): start, stop, shutdown and reboot; a reboot right after a start (guest ignoring it) now stops and starts the VM after the shutdown timeout. Suspensions not tried.
  - **PARTIALLY_VERIFIED** — Normal power actions and timeout fallback were observed. T4 is the HA-specific
    case; both suspension modes and unsuspend still need the G4 regression. [lab-16](#lab-16)
- [ ] **G5** — Root password, hostname, disk grow, *Edit IP addresses*, primary change, *Apply
  again*, SSH keys (Linux and Windows) → applied inside, kept across a restart. 2026-12-16 (PVE 9.3.1, Ubuntu 24.04): root password, hostname, disk grow, cores, SSH keys and a primary change from the pool applied and kept across a restart; Windows not tried. *Edit IP addresses* (2026-12-16, Debian 13): a specific address added, the primary changed to it and the old one removed; source address, IP set and `ipconfig0` as expected and kept across a restart. Finding: adding an address while the node's drift was not accepted failed with a clear error, but the IP set had already been written; *Apply again* after accepting applied it.
  - **PARTIALLY_VERIFIED** — Linux edits and reapply passed with the recorded drift finding. The Windows
    regression remains open. [lab-16](#lab-16)
- [x] **G6** — Two operations on one server at once (API in parallel) → one runs, the other
  `409`. Verified 2026-12-16 (PVE 9.3.1).
  - **VERIFIED** — Concurrent API operations produced one task and one conflict. [lab-16](#lab-16)
- [ ] **G7** — Firewall *drop* with rules and a rule set, isolation, anti-spoofing from a
  neighbour → as verified before. 2026-12-16 (PVE 9.3.1): *drop* with rules (22, 8081 from one source, icmp) and isolation as before; rule sets and anti-spoofing not tried.
  - **PARTIALLY_VERIFIED** — Drop and isolation repeated. Earlier anti-spoofing evidence is from a previous
    run; rule sets and the neighbour check on the reinstalled lab remain open. [lab-16](#lab-16)
    [lab-09](#lab-09)
- [ ] **G8** — Admin console and customer console link over HTTP and through a TLS proxy →
  link works once; `Cache-Control: no-store, private`; link absent from nginx's access log. 2026-12-16 (PVE 9.3.1): over HTTP the customer link answered 302 with `Cache-Control: no-store, private`, a second use showed *already been used or has expired*, and nginx's access log held no `/console/` line; the admin console showed the guest's login. Through a TLS proxy not tried.
  - **PARTIALLY_VERIFIED** — Single-use, HTTP cache and access-log assertions and admin console passed.
    Earlier TLS proxy coverage does not establish this regression's TLS and one-time-link assertions together.
    [lab-16](#lab-16) [lab-09](#lab-09)
- [ ] **G9** — Snapshots take/rollback/delete; backups manual, scheduled, restore, delete;
  cancel a running backup → cancelled backup *failed* once, no lock, no stray archive. 2026-12-16 (PVE 9.3.1): snapshots and manual backups taken, restored and deleted, a running backup cancelled without a lock or stray archive; scheduled backups not tried.
  - **PARTIALLY_VERIFIED** — Manual snapshots and backups, restore and cancellation repeated. Earlier
    scheduling did not repeat it on this lab. [lab-16](#lab-16) [lab-08](#lab-08)
- [x] **G10** — Move a running server to another node; a second move during the first →
  first succeeds, second refused. Verified 2026-12-16 (PVE 9.3.1).
  - **VERIFIED** — First live move succeeded and the overlapping move was refused. [lab-16](#lab-16)
- [ ] **G11** — Apps on Linux (install post and with the order, action, upgrade, uninstall,
  retry, cancel); IIS or Chocolatey on Windows with a user-owned `C:\ProgramData\Proxmotion`
  and a junction in place of `apps` → as before; folders end owned by SYSTEM. 2026-12-16 (PVE 9.3.1, Debian 13): WireGuard 1.3.1 ordered with the server, `add_client` run and its tunnel used from another server, marked *removed* by a reinstall; upgrade, uninstall, retry, cancel and Windows not tried.
  - **PARTIALLY_VERIFIED** — Ordered WireGuard and a client action passed. Earlier Linux recipe and Windows
    ACL runs do not cover the entire reinstall-lab matrix. [lab-16](#lab-16) [lab-11](#lab-11)
- [ ] **G12** — Traffic quota with *suspend*, usage limit with *stop*, a suspension that fails
  once → configured actions; a failed one leaves the server *active* without a cause.
  - **PARTIALLY_VERIFIED** — The older failed-suspension case was recorded. The full quota suspend, usage stop
    and failure regression on the reinstalled lab is open. [lab-11](#lab-11)
- [ ] **G13** — Drift: cores changed by hand, VM migrated by hand, VM deleted by hand →
  reported, never repaired. 2026-12-16 (PVE 9.3.1): cores changed by hand reported as `resource_mismatch` (only once applied: a pending change is not reported); migrate and delete by hand not tried.
  - **PARTIALLY_VERIFIED** — Cores drift repeated. Earlier manual migration and deletion are historical
    evidence; the reinstalled-lab cases remain open. [lab-16](#lab-16) [lab-08](#lab-08) [lab-oct](#lab-oct)
- [ ] **G14** — rDNS through PowerDNS, webhooks to a receiver, a test email → as before.
  - **NOT_TESTED** — PowerDNS, generic webhook receiver and Mailpit were exercised earlier. No repeat on the
    reinstalled lab is documented. [lab-08](#lab-08) [lab-09](#lab-09)
- [x] **G15** — LXC pilot: create, reboot, reinstall, console, terminate. Verified 2026-12-16 (PVE 9.3.1): an unprivileged Debian 13 container created (nesting on), rebooted, its console opened, reinstalled with MAC and address kept, and deleted with its hostname typed, all from the admin UI.
  - **VERIFIED** — LXC create, reboot, console, reinstall and terminate on the reinstalled lab.
    [lab-16](#lab-16)
- [ ] **G16** — Native install of the previous release, `sudo proxmotion upgrade` to this one;
  once with MariaDB stopped during the backup → panel 503 during the dump; a failed dump
  reopens the panel and changes nothing.
  - **BLOCKED** — An older maintenance/dump result exists. The 1.0.2 to 1.0.3 native host upgrade is waiting
    for the published 1.0.3 archive; its release job was skipped. [lab-11](#lab-11) [tag-103](#tag-103)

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

- [ ] **TM1** — Interrupt the response to a cross-cluster migration. Check the 30-second delay, both clusters, and the target VMID, IP and capacity holds while the outcome is uncertain. Confirm that a completed copy can be finished exactly once.
  - **PARTIALLY_VERIFIED** — [PR #146](https://github.com/proxmotion-devs/proxmotion/pull/146) reproduced the
    proxy timeout and target hold. Both-cluster evidence for all three holds and exactly-once completion after
    the fix is incomplete. [lab-16](#lab-16)
- [ ] **TM2** — Lose a settlement job and restart its worker. Confirm that the ten-minute sweep recovers the job and duplicate deliveries leave settled moves alone. After an hour, test the audited manual release only for a verified stopped migration with no copy. Confirm that cancellation keeps the reservations.
  - **NOT_TESTED** — Worker loss, sweep, duplicate delivery and audited manual release need their own real
    run. [PR #119](https://github.com/proxmotion-devs/proxmotion/pull/119)
- [ ] **TM3** — Compare placement on local and shared storage during queued and running disk copies and unsettled server moves. Verify that the destination is counted once after the boot disk moves.
  - **NOT_TESTED** — No real placement accounting matrix with shared/local storage and operations in flight.
    [PR #119](https://github.com/proxmotion-devs/proxmotion/pull/119)
- [ ] **TM4** — Lose a disk move response both before and after the copy completes. Check the active task, boot storage, old cloud-init volume and absence of a second copy. Check administrator recovery after a lost follow-up job.
  - **NOT_TESTED** — K24 used a known running copy. No real unknown-start response or lost follow-up recovery
    recorded. [PR #119](https://github.com/proxmotion-devs/proxmotion/pull/119)
- [ ] **TM5** — Check a hand-created VM without notes or a network interface, an adopted VM with a matching MAC, and a reinstall clone with the server in its notes. Confirm that the foreign VM remains unchanged.
  - **PARTIALLY_VERIFIED** — K27/K28 cover notes and a different foreign guest. The NIC-less foreign guest and
    matching-MAC adoption matrix is open. [lab-16](#lab-16)
- [ ] **TM6** — During an LXC reinstall, interrupt connectivity before the stop is sent. Confirm that the retry stops the container and waits for it to be off before rebuilding it.
  - **NOT_TESTED** — Normal LXC reinstall passed G15. Connectivity loss before stop is unrecorded. [PR
    #119](https://github.com/proxmotion-devs/proxmotion/pull/119)

*Needs:* the four-node lab of [remaining-verification.md §3](remaining-verification.md#3-the-next-test-lab).

- [x] **T1** — Ceph RBD on A–C, *Use for servers*; servers on each node from one template on
  Ceph → clones with `target`, no template copy. Verified 2026-12-16 (PVE 9.3.1): servers on 128 and 129 cloned from template 9100 (Ceph, on 127) with `target`, no template copy.
  - **VERIFIED** — Ceph clones on the other nodes used target without a template copy. [lab-16](#lab-16)
- [x] **T2** — Linked clone on Ceph across nodes → `full=0`, boots. Verified 2026-12-16 (PVE 9.3.1): a reinstall as a linked clone on another node (`base-9100-disk-0@__base__` as parent), booted.
  - **VERIFIED** — Cross-node linked Ceph clone booted with its base parent. [lab-16](#lab-16)
- [ ] **T3** — Snapshot, rollback, backup, restore on Ceph and on plain LVM → Ceph works; plain
  LVM refuses snapshots with a reason. Run on 2026-12-16 (PVE 9.3.1): on Ceph a snapshot was taken, rolled back (marker file restored) and deleted, and a backup to `local` restored (marker restored) and deleted; on plain LVM the snapshot was refused (*does not support snapshots*). A disk move Ceph → plain LVM → Ceph needed a restart through the panel in between (the documented stale cloud-init copy).
  - **PARTIALLY_VERIFIED** — Ceph snapshot/rollback/backup/restore and plain-LVM snapshot rejection passed.
    Plain-LVM backup/restore are not recorded. [lab-16](#lab-16)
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
  - **PARTIALLY_VERIFIED** — An AVX2 template hosted HestiaCP. The physical or masked no-AVX2 refusal branch
    has no real-run evidence. [lab-11](#lab-11)
- [ ] **T11** — HestiaCP on Ubuntu 26.04 with a v2 template → fails at once with the AVX2
  message.
  - **FAILED** — The first v2 run failed during nginx setup with an upstream ISA error. The evidence does not
    show immediate recipe refusal with the expected message. [lab-11](#lab-11)
- [ ] **T12** — `/cluster/firewall/options` on a standalone node with ebtables changed from its
  default → read correctly.
  - **NOT_TESTED** — No standalone read with a changed ebtables option is recorded. [lab-16](#lab-16)
- [ ] **T13** — Disk moves with a pool-limited token, onto qcow2 file storages, onto shared
  storages, of a stopped server; EFI disk and TPM state of a real VM.
  - **PARTIALLY_VERIFIED** — [PR #134](https://github.com/proxmotion-devs/proxmotion/pull/134) proves
    limited-token qcow2 moves. Shared storage, stopped server, EFI and TPM cases remain open.
    [lab-16](#lab-16)
- [x] **T14** — *Add to pool* with a pool-limited token → refusal shown next to the VM
  (believed: `VM.Allocate` missing).
  - **VERIFIED** — [PR #139](https://github.com/proxmotion-devs/proxmotion/pull/139) confirms the
    limited-token 403 next to the VM and the unchanged resource pool. [lab-16](#lab-16)
- [ ] **T15** — Linked clone across nodes on Ceph with `target`; a template with
  `tpmstate0`.
  - **PARTIALLY_VERIFIED** — T2 covers the Ceph linked clone; EFI on Windows is separate. No matching template
    with TPM state is recorded. [lab-16](#lab-16) [lab-10](#lab-10)
- [ ] **T16** — The source copy after `delete=0` locked for non-root tokens (reason for
  `delete=1`).
  - **NOT_TESTED** — The documented reason for delete=1 is not backed by a recorded non-root delete=0 run.
    [lab-16](#lab-16)
- [ ] **T17** — Template copy past its deadline on the new lab → no locked VM left.
  - **NOT_TESTED** — The timeout cleanup passed on the older lab. C1 was a presentation check and does not
    establish the new-lab deadline cleanup. [lab-11](#lab-11) [lab-16](#lab-16)

## 7. IPv6

*Needs:* a routed IPv6 range (/64, better /48 or /56).

- [ ] **V1** — Bridged IPv6 pool; Debian, Ubuntu, AlmaLinux, Windows, FreeBSD servers →
  address and default route; ping6 out; checks from inside pass.
  - **BLOCKED** — Requires the routed IPv6 allocation described in §7. The five-OS case has no run.
    [lab-16](#lab-16)
- [ ] **V2** — Routed /64 per server → address from the /64; reachable from outside.
  - **BLOCKED** — Requires a routed prefix and an external test endpoint. [lab-16](#lab-16)
- [ ] **V3** — IPv6 primary change and additional IPv6 addresses → applied inside, kept across
  restarts.
  - **BLOCKED** — Requires a test prefix on the lab; IPv4 address edits are separate. [lab-16](#lab-16)
- [ ] **V4** — IPv6 PTR through PowerDNS → published and removed.
  - **BLOCKED** — Requires an IPv6 reverse zone for the allocated prefix and PowerDNS. [lab-16](#lab-16)
- [ ] **V5** — WireGuard and OpenVPN with IPv6 through the tunnel → no leak.
  - **BLOCKED** — Requires IPv6 through both tunnels and a leak-check endpoint; IPv4 tunnels passed earlier.
    [lab-16](#lab-16)
- [ ] **V6** — Firewall IPv6 sources under *drop*, isolation with IPv6 → as IPv4.
  - **PARTIALLY_VERIFIED** — An IPv6 source under drop passed. IPv6 isolation remains open and is in the IPv6
    preparation group. [lab-09](#lab-09)
- [ ] **V7** — A location without an IPv6 pool → servers get IPv4 only; an exhausted IPv6
  pool fails the operation.
  - **PARTIALLY_VERIFIED** — IPv4-only guests were exercised. IPv6 pool exhaustion and its failure path are
    open. [lab-16](#lab-16)

## 8. Networking and firewall

- [ ] **NW1** — *drop* policy on a template using DHCP inside → lease obtained; DHCP server
  replies from other guests dropped.
  - **PARTIALLY_VERIFIED** — Spoofed DHCP replies were dropped. The required client lease under drop is
    unrecorded. [lab-09](#lab-09)
- [ ] **NW2** — Routed /32 with a real failover-IP provider (OVH/Hetzner) → reachable from the
  internet.
  - **BLOCKED** — Guest-side /32 passed. A provider failover address and external reachability are required.
    [lab-10](#lab-10)
- [ ] **NW3** — VM tags with limited `user-tag-access` → refused tags reported, server created.
  - **NOT_TESTED** — No real restriction of allowed VM tags followed by successful provisioning is recorded.
    [lab-16](#lab-16)
- [ ] **NW4** — Proxmox search by the address tag → VM found.
  - **NOT_TESTED** — The address tag was visible in the API. Searching for it from Proxmox was unrecorded.
    [lab-10](#lab-10)
- [ ] **NW5** — Generated hostname PTR published through PowerDNS right after creation (Windows
  too).
  - **PARTIALLY_VERIFIED** — Immediate generated PTR passed on Debian. The Windows generated hostname and tag
    were tested without evidence of its immediate PTR. [lab-09](#lab-09) [lab-11](#lab-11)
- [ ] **NW6** — Reachability of firewall rules from outside the server's own network.
  - **NOT_TESTED** — Same-subnet firewall probes were recorded. No outside-network probe is recorded.
    [lab-06](#lab-06)

## 9. Windows guests

- [ ] **M1** — OpenSSH Server on the Server 2022 template; add and delete keys → added key logs
  in, deleted refused (CRLF, `icacls` by SID).
  - **NOT_TESTED** — No Windows SSH add/delete login result is recorded. [lab-11](#lab-11)
- [ ] **M2** — Cancel an app while `msiexec` or a setup child runs → runner and children ended;
  Windows Installer service left.
  - **PARTIALLY_VERIFIED** — The Windows 10 MSI client and child cleanup give partial historical evidence. The
    planned Server 2022 installer/service assertions remain open. [lab-09](#lab-09) [lab-11](#lab-11)
- [ ] **M3** — Cancel an app while its runner restarts Windows → *failed*; what ran after the
  restart noted.
  - **PARTIALLY_VERIFIED** — Windows 10 stayed failed but the startup task resumed the script before
    cancellation could stop it. The Server 2022 run is open. [lab-09](#lab-09)
- [ ] **M4** — Windows setup wait during specialize, OOBE and Cloudbase-Init's restart on a
  fresh create → *Active* only after setup; no `WIN-…` name.
  - **PARTIALLY_VERIFIED** — Setup and restart behavior was observed, including a WMI restart finding. The
    Server 2022 specialize, OOBE and reboot sequence was not recorded end to end. [lab-09](#lab-09)
    [lab-11](#lab-11)
- [ ] **M5** — The `config-2` CD having a drive letter when the agent first answers; the
  64-bit registry view for Cloudbase-Init's x64 installer.
  - **NOT_TESTED** — No evidence records both config-drive letter timing and the x64 registry view.
    [lab-11](#lab-11)
- [ ] **M6** — Checks from inside (`Get-Volume`, `Test-Connection`, `Resolve-DnsName`) on a
  provider whose gateway drops ICMP → warns, does not fail.
  - **BLOCKED** — Normal guest checks are recorded. Needs an approved gateway that drops ICMP.
    [lab-11](#lab-11)
- [ ] **M7** — App upgrade, order-time app and exit 3010 restart on Windows end to end with a
  bundled package from `proxmotion-recipes`.
  - **PARTIALLY_VERIFIED** — A fixture recipe proved exit 3010/resume and separate bundled installs passed. A
    bundled order-time install with restart and upgrade remains open. [lab-09](#lab-09) [lab-11](#lab-11)

## 10. Linux and FreeBSD guests

- [ ] **L1** — App on a template without psmisc (no `fuser`) while apt is locked → `pgrep`
  fallback waits; install succeeds.
  - **NOT_TESTED** — Waiting via fuser was verified. The no-psmisc pgrep fallback was not exercised.
    [lab-10](#lab-10)
- [ ] **L4** — FreeBSD from the ISO path of the guide → same checks as the cloud image.
  - **NOT_TESTED** — Cloud images passed. The ISO path is unrecorded. [lab-10](#lab-10)
- [ ] **L5** — CloudLinux 8 (licence) → cloud-init wait correct; which status string it prints.
  - **BLOCKED** — Requires a CloudLinux licence and image; AlmaLinux is a separate distribution.
    [lab-10](#lab-10)
- [ ] **L6** — Root SSH login on templates from `deploy/proxmox` and from the ISO guide
  (`disable_root`, password SSH).
  - **NOT_TESTED** — SSH keys and password resets were tested separately. No root password SSH result for the
    deployment-script and ISO template paths is recorded. [lab-06](#lab-06) [lab-10](#lab-10)
- [ ] **L7** — FreeBSD IPv6 (`fe80::1%<if>`, addresses at boot).
  - **BLOCKED** — The FreeBSD cloud image ran with IPv4. Requires the lab IPv6 prefix for boot-time addressing
    and scoped link-local gateway checks. [lab-10](#lab-10)
- [ ] **L8** — Full clone on shared storage and cloning to another node of a cluster
  (`target`).
  - **PARTIALLY_VERIFIED** — Shared Ceph clones with target were recorded in §6 T1. The clone mode of those
    specific cross-node creates is unrecorded. [lab-16](#lab-16)
- [ ] **L9** — Checks from inside on a provider whose gateways drop ICMP (Linux).
  - **BLOCKED** — Guest checks on a normal gateway do not establish a provider-side ICMP drop.
    [lab-06](#lab-06)
- [ ] **L10** — `mem` without the balloon driver on many guests (memory limits read high; only
  documented).
  - **PARTIALLY_VERIFIED** — One guest confirmed higher RSS-derived readings without a balloon device. The
    many-guest case was not measured. [lab-09](#lab-09)

## 11. App Marketplace recipes

- [ ] **R1** — LAMP, LEMP, WordPress with Let's Encrypt (domain pointing at the server) →
  certificate issued; renewal timer present.
  - **NOT_TESTED** — Recipe installs without certificates do not cover issuance and renewal; requires a lab
    domain. [lab-10](#lab-10)
- [ ] **R2** — cPanel and Plesk on the other supported systems (Rocky 8–9, Debian 12) →
  installed; panel answers.
  - **BLOCKED** — Earlier cPanel/AlmaLinux and Plesk/Ubuntu runs used different OSes. Needs usable
    licences/trials for the requested OS matrix. [lab-10](#lab-10)
- [ ] **R3** — Pterodactyl 2.0 beta: a Wings node connecting on Ubuntu 26.04 and Debian 12.
  - **PARTIALLY_VERIFIED** — Both target OSes hosted the panel, and Wings connected from Ubuntu 24.04.
    Connections from Ubuntu 26.04 and Debian 12 remain open. [lab-10](#lab-10) [lab-11](#lab-11)
- [ ] **R4** — WHMCS recipe (see W11). Outside the reconciliation scope.
- [ ] **R5** — IPv6 through the VPN tunnels (see V5).
  - **DUPLICATE** — Same dual-tunnel IPv6 case as V5. [lab-16](#lab-16)
- [ ] **R6** — `stop.ps1` ending `msiexec` and setup children (see M2).
  - **DUPLICATE** — Same Windows installer-child cancellation as M2. [lab-09](#lab-09)

## 12. Snapshots and backups

- [ ] **B1** — PBS with a pool-limited token: backup, restore, delete → no extra privileges.
  - **PARTIALLY_VERIFIED** — PBS backup/restore/delete and limited-token directory backup/restore/delete
    passed separately. PBS plus the limited token remains open. [lab-10](#lab-10) [lab-11](#lab-11)
- [ ] **B2** — Backup and restore of a server ≥ 200 GB → within the 6-hour deadline; progress
  visible.
  - **NOT_TESTED** — The recorded backups are smaller than 200 GB. A disposable large disk and sufficient
    backup capacity are required. [lab-16](#lab-16)
- [ ] **B3** — `GET …/storage/{storage}/content?content=backup&vmid=` on dir, NFS and PBS →
  volume, notes, size, ctime listed.
  - **NOT_TESTED** — Successful backups establish workflow behavior. No explicit response recording all fields
    for directory, NFS and PBS exists. [lab-10](#lab-10) [lab-11](#lab-11)
- [ ] **B4** — `DELETE …/content/{volume}` with the volume id URL-encoded → UPID answered.
  - **NOT_TESTED** — Volume removal is recorded. The escaped request and returned UPID were not recorded.
    [lab-11](#lab-11)
- [ ] **B5** — Restore `POST /nodes/{node}/qemu` with `archive`, `force=1`, `unique=0`: the
  privileges without `pool`; VM kept in the pool; MAC kept; snapshots gone; firewall file and
  cloud-init drive afterwards.
  - **PARTIALLY_VERIFIED** — Limited-token restore kept the resource pool; prior restores kept network and
    firewall. The full endpoint, input, MAC, snapshot and cloud-init assertions remain open. [lab-11](#lab-11)
    [lab-09](#lab-09)
- [ ] **B6** — Snapshots on Ceph RBD and plain LVM (see T3).
  - **DUPLICATE** — The snapshot portion of §6 T3 passed on Ceph and plain LVM. It is counted under §6 T3.
    [lab-16](#lab-16)
- [ ] **B7** — Scheduled backups over several days on the native install (window, per-node and
  per-storage limits, pruning).
  - **PARTIALLY_VERIFIED** — Window, prune and manual-backup retention ran in the older lab. Multi-day native
    execution and per-node/per-storage limits remain open. [lab-08](#lab-08)

## 13. Usage, live figures and the dashboard

- [ ] **U1** — `/cluster/resources` fields with a pool-limited token after a remote migration.
  - **NOT_TESTED** — Successful remote migration and generic resource reads do not show the fields after
    migration with the limited token. [lab-16](#lab-16)
- [ ] **U2** — The scheduler running `usage:collect` every 5 min, `servers:stats` every 10 s,
  `nodes:stats` every 10 s on a real install over days → no gaps in usage history.
  - **NOT_TESTED** — Single-run timings in S2 do not establish continuous multi-day scheduling on a real
    install. [lab-16](#lab-16)
- [ ] **U3** — Reverb `wss://` behind nginx with the session cookie, `X-XSRF-TOKEN` and 2FA on
  the native install.
  - **PARTIALLY_VERIFIED** — TLS proxy and Reverb worked on the local stack. Native HTTPS, session, CSRF and
    2FA together remain open. [lab-09](#lab-09)
- [ ] **U4** — `agent/get-fsinfo` on Linux guests with a pool-limited token (*Disk space*
  card).
  - **NOT_TESTED** — The limited-token get-fsinfo result was recorded on Windows. Linux Disk space card
    evidence with that token is absent. [lab-11](#lab-11)
- [ ] **U5** — `status/current` `cpu` on a Proxmox worker's first request.
  - **NOT_TESTED** — Pool-limited live stats worked. There is no worker-first CPU sample. [lab-09](#lab-09)
- [ ] **U6** — Dashboard items of section 2.2–2.4 on a cluster of 3+ nodes.
  - **DUPLICATE** — Aggregate of the dashboard checks in §§2.2–2.4 on the same three-node cluster; refer to
    the individual rows for coverage. S4 carries the separate performance condition. [lab-16](#lab-16)

## 14. Database

- [ ] **DB1** — OS template migrations (`distribution` NOT NULL, operating systems) on
  MariaDB 10.11 and MySQL 8 with existing templates → data kept.
  - **NOT_TESTED** — The populated-database migration run does not identify fixtures with existing OS template
    rows and verify their transformation; §10 records only SQLite for that exact case. [lab-09](#lab-09)
- [ ] **DB2** — Usage rollups `upsert` on MariaDB over a day → one row per server and hour.
  - **NOT_TESTED** — Point-in-time collection is documented. A day's MariaDB rollup cardinality is not.
    [lab-09](#lab-09)
- [ ] **DB3** — `insertOrIgnore` and `in_bytes + n` updates of traffic periods on MySQL 8.
  - **NOT_TESTED** — MySQL migrations and MariaDB collection are separate from the specified MySQL traffic
    writes. [lab-09](#lab-09)

## 15. Installation, upgrades and Docker

- [ ] **I1** — Native install with `--letsencrypt` → certificate issued; `certbot renew
  --dry-run` passes and reloads nginx.
  - **NOT_TESTED** — Native install on HTTP passed. Certificate issuance, renewal and nginx reload require a
    test domain. [lab-11](#lab-11)
- [ ] **I2** — `sudo proxmotion upgrade` from 0.1.8 to 0.1.9-rc.2, also interrupted and run
  again → backup, maintenance, migrations, service and HTTP checks; an interrupted run
  recovers.
  - **NOT_TESTED** — Older install.sh upgrades and maintenance checks passed. The exact native host-upgrader
    version pair and interrupted resume have no real run. [lab-11](#lab-11) [PR
    #87](https://github.com/proxmotion-devs/proxmotion/pull/87)
- [ ] **I3** — `proxmotion upgrade --compose` → all images pulled with the target tag.
  - **BLOCKED** — Needs accessible tagged GHCR images. Automated updater tests do not establish a real Compose
    upgrade. [tag-103](#tag-103) [PR #87](https://github.com/proxmotion-devs/proxmotion/pull/87)
- [ ] **I4** — Docker: pull the published images (once public on GHCR) and upgrade between two
  published versions.
  - **BLOCKED** — Public pull access and two published image versions are required. Local builds are a
    different path. [tag-103](#tag-103)
- [ ] **I5** — arm64 native install.
  - **BLOCKED** — Requires an arm64 test machine. [lab-11](#lab-11)
- [ ] **I6** — A real mail provider with `MAIL_*` → notifications in English and Turkish.
  - **BLOCKED** — English and Turkish were proven on Mailpit. A real mail provider is required.
    [lab-08](#lab-08)
- [ ] **I7** — The console through a TLS proxy and nginx's `/console-ws` on the native
  install with default timeouts.
  - **PARTIALLY_VERIFIED** — Native nginx console relay and TLS proxy through a different setup have evidence.
    Native TLS with default timeouts together is open. [lab-09](#lab-09) [lab-11](#lab-11)

## 16. Email, webhooks, rDNS

- [ ] **H1** — Markdown mail on common mail clients (Gmail, Outlook).
  - **BLOCKED** — Mailpit transport passed; requires test accounts on Gmail and Outlook for rendering.
    [lab-08](#lab-08)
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
- [ ] **S2** — `usage:collect`, `infra:sync`, `servers:stats`, `nodes:stats` over 24 h with
  100+ servers → each run finishes before the next. Single runs with 161 servers on the
  development stack (2026-12-16, about 2 s of it artisan's start on Docker Desktop):
  `usage:collect` 4.7 s, `infra:sync` 9.1 s, `nodes:stats` 3.1 s, `servers:stats` 2.2 s;
  the 24-hour run is still open.
  - **PARTIALLY_VERIFIED** — Single-run measurements on 161 guests exist. The continuous 24-hour measurement
    is open. [scale-16](#scale-16)
- [ ] **S3** — Two queue workers and the scheduler on the native install for a week → no
  unexpected failed jobs.
  - **NOT_TESTED** — Two workers handled one older job without duplicate execution. The week-long native
    scheduler run is unrecorded. [lab-11](#lab-11)
- [ ] **S4** — Dashboard with 100+ servers and 50 Proxmox tasks per cluster → page answers in
  under 2 s; *Show more* up to 150.
  With 161 servers (2026-12-16, development stack): the dashboard answered in 1.4–1.7 s
  (45 queries), the server list in 1.5–1.8 s (23 queries), a server page in about 2.3 s (120
  queries, some repeated per storage); 50 Proxmox tasks and *Show more* are still open.
  - **PARTIALLY_VERIFIED** — Timing at 161 servers and expansion to 150 were observed separately. 50 Proxmox
    tasks per cluster under the same load remains open. [scale-16](#scale-16) [lab-16](#lab-16)

## 18. Deferred or blocked

- [ ] **X1** — Virtualizor importer (on hold by the maintainers since 2026-11-03).
  - **BLOCKED** — Virtualizor remains on maintainer hold as of 2026-11-03. [deferred](#deferred)
- [ ] **X2** — NAT VPS (needs an ADR first).
  - **BLOCKED** — NAT VPS has no approved ADR. [deferred](#deferred)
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
