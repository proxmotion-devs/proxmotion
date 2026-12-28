# ADR 0099 — Node updates

- **Status:** Accepted (built 2026-12-28 for 1.1.0-beta.2).

## Context

Administrators update Proxmox nodes one by one and need to know which nodes have updates waiting, which wait for a restart and
which nodes of a cluster run different versions. The panel already reads a node's installed Proxmox packages (ADR 0098).

## Decision

1. **Listed, never installed.** The panel shows the updates. It installs none, restarts no node and does not refresh a node's
   package lists: that is `POST /nodes/{node}/apt/update`, which needs `Sys.Modify` on the node, a right the panel's token does not
   have and should not get (ADR 0071). The page says how to update a node in Proxmox instead.
2. **What is read**, with `Sys.Audit` only, together with the packages of ADR 0098 (hourly, at most ten nodes per sync, none
   started after 25 seconds): the pending updates (`GET …/apt/update`), the repositories (`GET …/apt/repositories`) and the latest
   `aptupdate` tasks, which say when the node last fetched its package lists and whether that worked. The updates are only as new as
   those lists, so the page shows their time.
3. **Stored apart from the node**: one row per node in `node_package_reports`, because pages that list nodes should not load
   hundreds of package names. Logins inside repository addresses are removed before they are stored.
4. **Differences inside a cluster** are the Proxmox packages that two or more of its nodes have installed in different versions. A
   package only some nodes have is no difference, and neither are kernels, which are installed side by side.
5. **Access**: `nodes.view` for the nodes in the administrator's resource scope; *Read again* needs `clusters.sync`.

## Consequences

- A node without internet access or with a failing repository shows old updates; the page marks a failed refresh.
- Security updates are not told apart: Proxmox does not say which of the updates are.
