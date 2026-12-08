# 58. Suspend mode, shutdown timeout, template copies and over-commit in per cent

- **Status:** Accepted (built 2026-12-07)
- **Date:** 2026-12-07

## Context

Three gaps showed up while testing against a real two-node Proxmox VE 9.3.1 cluster (2026-12-06):

1. **Suspending and shutting down.** A suspended server was always shut down. The guest was asked to stop, but nothing ever cut the power. A guest that ignored the request, for example a Windows server whose guest agent was not ready yet, made the task fail after Proxmox's own timeout, and the server stayed running. The usage limit action *stop* cut the power at once, so a busy server lost unsaved data. Providers also want a server suspended for an unpaid invoice to come back exactly as it was: paused with its memory kept, not rebooted.
2. **Templates on local storage.** Proxmox refuses to clone a template to another node's local storage ("can't clone to non-shared storage"). A template on local storage is not cloned to another node at all, even onto shared storage ("can't clone VM to node … (VM uses local storage)", PVE 9.3.1, 2026-12-07). A template therefore serves only its own node, unless its disks and the server's disk are on shared storage (the sync records the storages of each template's disks, `disk_storages`; a template on NFS served a server on the other node, 2026-12-07). Placement and reinstalls take this into account since 0.1.7 (`ProxmoxTemplate::clonableTo()`). Before that change, a node without its own copy of the template could not get servers of that OS template. To make one, an administrator had to clone the template by hand, migrate the clone and convert it to a template.
3. **Over-commit.** Over-commit was a ratio per node (`cpu_overcommit` 4.00, …), entered as a bare number. Administrators had to set it node by node, and nothing showed what the ratio meant in vCPUs, memory and disk.

## Decision

### Suspending and the shutdown timeout

- **Panel settings** gains two settings under *Servers*:
  - `suspend_mode`: `shutdown` (default) or `pause`. Env variable `PROXMOTION_SUSPEND_MODE`.
  - `shutdown_timeout_seconds`: 10–3600, default 120. Env variable `PROXMOTION_SHUTDOWN_TIMEOUT_SECONDS`.
- **Every shutdown asks the guest first** (ACPI or the guest agent). If the server is still running after the timeout, Proxmox cuts its power: `status/shutdown` with `forceStop=1` and `timeout`. This applies to:
  - suspending in `shutdown` mode;
  - the *Shutdown* power action from the admin panel, the API and the billing modules;
  - the usage limit action *stop*, now labelled *Shut the server down*.

  LXC containers get the same treatment: `forceStop` with the timeout. *Stop* remains the immediate power cut.
- **`pause` mode** pauses the VM (`status/suspend`): its memory is kept and its processes stop. Unsuspending resumes it (`status/resume`).
  - LXC containers are always shut down.
  - A VM that is already off is suspended as `shutdown`.
  - The server records how it was suspended in `servers.suspend_mode`. Unsuspending looks at the live VM (`qmpstatus: paused`), so changing the setting later does not strand servers.
- **A paused VM reports `status: running`** with `qmpstatus: paused`. The panel therefore treats a server suspended with `pause` as follows:
  - Drift does not report its running VM.
  - A snapshot rollback or a backup restore does not start it.
  - Moves are refused until it is unsuspended.
  - *Start* resumes it.
- **VMs managed by Proxmox HA (2026-12-08, PVE 9.3.1).** Their start, stop and shutdown tasks only ask the HA manager and end at once; the VM follows 3 to 15 s later. The panel therefore waits for the VM's own state after every start, stop and shutdown, a suspension included (`PowerPipeline`, `StageRunner::until()` in staged tasks), and fails the task when a stopped VM is still running after the task's timeout. `status/suspend` and `status/reboot` act directly, and HA leaves a paused VM paused.

### Copying templates to nodes

*Copy to a node* next to each VM template on the cluster page starts a `TemplateCopy`. It copies the template to another node of the same cluster, onto a local storage that takes VM disks. A shared storage is refused, because it needs no copy.

The copy runs in four stages, each in a `CopyTemplate` job that comes back while its Proxmox task runs:

1. `clone`: a full clone on the template's own node, in the panel's resource pool.
2. `migrate`: an offline migrate to the target node with `targetstorage`, under the bandwidth limit of moves.
3. `convert`: `POST .../template` on the target node.
4. `record`: the new `ProxmoxTemplate` is recorded, serving the source template's OS templates.

Further details:

- The copy takes its VMID under the location lock that new servers use. While the copy is busy, that VMID is held against servers (`VmidAllocator`), drift and adoption.
- A failed copy deletes its clone, but only a VM that is not a template.
- The target storage must be one Proxmox can copy the template's disks to (`Storage::copiesTo()`: the same type, or two raw ones: file storages such as `dir` and `nfs`, and LVM-thin; ADR 0037 §2). Proxmox copies disks offline only between storages with a transfer format in common, and refused LVM-thin to ZFS (`cannot migrate from storage type 'lvmthin' to 'zfspool'`, PVE 9.3.1). The panel reads the template's configuration when the copy starts and refuses such a storage before anything is cloned.
- The deadline is that of moves (`move_deadline_minutes`).
- Audited as `template.copy_started`.

### Over-commit in per cent

- Over-commit is shown and entered in per cent: 100 % = the hardware. It is still stored as a ratio, so placement is unchanged.
- Limits: CPU 10–3200 %, memory 10–400 %, disk 10–1000 %.
- Clusters get default ratios (`clusters.cpu_overcommit` 4, `memory_overcommit` 1, `disk_overcommit` 1).
  - New nodes the sync finds start with the cluster's defaults.
  - *Over-commit* on the cluster page saves the defaults and, optionally, sets them on every node. Audited as `cluster.overcommit_changed`.
- The node and cluster dialogs preview what the percentages mean: hardware, what can be sold, what servers have booked (as placement counts it), and what is left.
  - Memory above 100 % gets a warning.
  - Values that leave less to sell than is booked get a danger notice.

## Consequences

- With `pause`, a suspended server keeps holding its memory on the node. This is the provider's choice, and placement already counts it.
- The forced power cut after the timeout can lose unsaved data in a guest that ignores ACPI. Administrators set the timeout to fit their guests.
- Not done:
  - the API and billing modules have no per-call suspend mode;
  - copies of LXC templates;
  - deleting copied templates from the panel.
- Verified on PVE 9.3.1 (2026-12-07, two nested nodes in one cluster, LVM-thin): a clean shutdown with `forceStop` and `timeout`; `status/suspend` and `status/resume` with the pool-limited token; `qmpstatus: paused` in `status/current`, with no drift reported; the template copy stages to LVM-thin and a server cloned from the copy.
- Also verified (2026-12-07): a guest that ignores the shutdown (`poweroff.target` masked) has its power cut after the timeout, by the *Shutdown* button and by a suspension alike.
- Also verified (2026-12-07): a template copy from one node's ZFS pool to the other's (about 2.5 minutes for 40 GiB).
- Also verified (2026-12-07): a copy from LVM-thin to ZFS failed in Proxmox's migration and the panel deleted its clone (since then refused before it starts); a server created on a node's ZFS storage from an LVM-thin template of the same node.
- Unverified on a real Proxmox:
  - copies between other storage types (refused unless of the same type or both raw: file storages and LVM-thin). Template copies between LVM-thin and `dir` work both ways (verified 2026-12-07); a template with a qcow2 image is refused for any storage but a file storage.
