# 71. The panel sees only its resource pool (and the templates it clones)

- **Status:** Accepted
- **Date:** 2026-12-21
- **Revises:** the recommended token roles of Phase 2 and [ADR 0033](0033-anti-spoofing-that-works.md) (`PVEAuditor` on `/`), the *Add to pool* action of the adoption page (§3.8), and the template rule of the permission check.

## Context

Each cluster has a resource pool (`clusters.resource_pool`). The panel's token gets its VM rights only on that pool. Until now the guide still gave the token `PVEAuditor` on `/`, which holds `VM.Audit` on `/vms`. With it the token could read every guest of the datacenter, and the panel showed them:

- the adoption page listed the VMs and containers outside the pool below the candidates, with an *Add to pool* button (`AddVmToPool`);
- the dashboard and node pages counted every guest in their traffic and *recent Proxmox tasks*;
- drift, usage, power states and the server list read `/cluster/resources` unfiltered and matched guests by VMID.

Only `VmOwnership` guarded writes, and it checked notes and MAC addresses, not the pool.

The maintainers decided that, outside the pool, the panel sees nothing except the templates it clones. Proxmox Backup Server storages, the datacenter manager and other VMs of the datacenter stay outside the pool. If the panel's token leaks, an attacker must not reach them either. Backups, restores and the list of past backups must keep working.

## Decision

### 1. One filter, at the Proxmox client

`ProxmoxConnection` carries the cluster's resource pool. `ClusterResource::guests()` returns only:

- guests whose `pool` is the resource pool;
- templates, wherever they are (the sync maps them to OS templates; the token should be able to read only those it may clone, see §3).

`ClusterResource::tasks()` drops every task whose `id` is a VMID not among those guests. Tasks without a guest ID (node tasks such as `aptupdate`, a datacenter backup job's `vzdump`) are kept. They name no guest.

Everything that reads `/cluster/resources?type=vm` goes through `guests()`, so the dashboard, node pages, drift, usage, power states, the server list, adoption and VMID allocation see the pool alone. A cluster without a resource pool keeps seeing every guest, as before: the whole cluster is then its pool.

`VmidAllocator` no longer sees VMIDs outside the pool in the listing. It still asks Proxmox (`/cluster/nextid?vmid=`) before taking a VMID, and that answer covers every guest of the cluster.

### 2. Acting only inside the pool

`VmOwnership::assertServer()` also refuses a VM that is not a member of the resource pool (`GET /pools/{pool}`). It is checked before every server task (except create, reinstall, terminate, adopt and backup deletion), console, app polls, log and key reads, disk space and OS checks. A VM an administrator takes out of the pool in Proxmox is left alone, and the drift report shows it missing at the next sync.

A move that has migrated but not been recorded keeps its check on the target's config alone: the incoming token puts the VM into the target pool in the same task.

`AddVmToPool`, its route `admin.servers.adopt.pool` and the *Outside the resource pool* list are removed. To adopt a VM, an administrator puts it into the pool in Proxmox (*Datacenter → Pools*). It becomes a candidate at the next look at the adoption page. From then on the pool's rules apply to it like any other: sync, drift, usage, firewall checks.

The incoming move token still adds a moved VM to the target pool (ADR 0037 §5). That is part of a move, not a way into the panel.

### 3. The token holds no VM right outside the pool

The guide and the permission check change as follows:

| Path | Role or privileges | Why |
|---|---|---|
| `/` | a custom role with `Sys.Audit`, `Datastore.Audit`, `SDN.Audit` (no `VM.Audit`) | nodes, tasks, HA, Ceph and datacenter firewall status; storages and networks in `/cluster/resources` |
| `/storage` | `PVEDatastoreUser` (`Datastore.AllocateSpace`, `Datastore.Audit`) | disks and backups; **never `Datastore.Allocate`**, which reaches every volume of every guest |
| `/sdn/zones/localnetwork` | `PVESDNUser` | attaching NICs to bridges |
| `/pool/<pool>` | `PVEVMAdmin` + `PVEPoolAdmin` (or exactly the privileges the check lists) | the servers |
| each template the panel clones | `PVETemplateUser` (`VM.Audit`, `VM.Clone`) on `/vms/<vmid>`, or the template in the resource pool, or a templates pool with `PVETemplateUser` and `PVEPoolUser` | cloning; reading its disks |

The permission check:

- no longer asks for `VM.Audit` on `/`;
- on `/vms` (what every VM outside the pool inherits), reports every VM privilege as excess: `VM.Audit`, `VM.Clone`, `VM.Backup`, `VM.Console`, the config and power privileges;
- reports `Datastore.Allocate` on `/storage` as excess;
- asks for `VM.Audit` and `VM.Clone` on each mapped template, in the pool or not.

Read on paper against Proxmox's ACL model (`PVE::RPCEnvironment::check`, the API viewer's permission notes), not yet in the lab:

- `/cluster/resources` lists a guest only with `VM.Audit` on `/vms/<vmid>` (inherited from its pool), a node with `Sys.Audit` on `/nodes/<node>`, and a storage with `Datastore.Audit` or `Datastore.AllocateSpace` on it. `Sys.Audit` on `/` gives no guest.
- `/cluster/tasks` and `/nodes/<node>/tasks` list every task of a node with `Sys.Audit`, also those of guests outside the pool. The panel filters them (§1).
- Storage content is filtered per volume by `check_volume_access`. A backup volume needs `Datastore.AllocateSpace` on the storage and `VM.Backup` on the VM it belongs to, unless the token has `Datastore.Allocate`. So a PBS storage the token may write to shows the pool's backups only, and vzdump, restore and deletion work through `VM.Backup` from the pool.
- A restore over a server's VM (`POST /nodes/<node>/qemu` with `archive` and `force=1`) needs `VM.Backup` on that VMID and access to the archive as above.

These are listed for the lab in `docs/guides/real-proxmox-verification.md`.

## Consequences

- A leaked token reads and changes nothing outside the pool except clones of its templates. It still sees node names, storage usage, task names without guests, and the datacenter firewall options.
- A VM outside the pool can no longer be added from the panel. The administrator does it in Proxmox, where they hold the rights.
- A server whose VM leaves the pool stops being acted on and shows as missing in drift. Putting the VM back restores it.
- Existing installations keep working with `PVEAuditor` on `/`, but the permission check now reports `VM.Audit` on `/vms` as excess until the ACLs are changed.
- One more `GET /pools/{pool}` before each server task and each guest read.

## Addendum 2026-12-22: missing guests under a pool-only token

Proxmox checks the permission before it looks for the guest. A token whose `VM.Audit` covers only the pool gets `403 Permission check failed (/vms/<vmid>, VM.Audit)` for a VMID nobody uses, where a token with `PVEAuditor` on `/` reads `does not exist` (verified on PVE 9.3.1). Up to 1.0.8-beta.4 the panel took that for an error, so with the ACLs of this ADR every new server failed before its clone. `ClusterResource::isMissingGuest()` now asks `GET /cluster/nextid?vmid=` on such a 403: a free VMID is a missing guest, a used one belongs to a guest outside the pool and stays refused.
