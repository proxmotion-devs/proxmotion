# 98. What a node runs and how it was started

- **Status:** Accepted (built 2026-12-28 for 1.1.0-beta.1).

## Decision

1. **Source.** Only Proxmox's API, read by the sync for each online node with `Sys.Audit`, which the panel's token already has:
   - `/nodes/{node}/status`: version of `pve-manager`, running kernel and architecture (`current-kernel`), how it was started (`boot-info`), processor, uptime.
   - `/nodes/{node}/apt/versions`: the installed kernels, from the names of their packages.
   - `/nodes/{node}/apt/repositories`: the Debian release, from the suites of the enabled Debian repositories. The API has no field for it. Several different releases, or none, are shown as unknown.
2. **Nothing is inferred.** UEFI or legacy BIOS and Secure Boot are what `boot-info` says of the current start. Without it they are unknown; what the hardware could do is not looked at.
3. **Last start** is the time of the read minus the uptime. A difference of less than two minutes from the known one is the same start.
4. **How often.** The status at every sync, the two package lists once an hour and after a restart, since the node reads its package database for them. One sync reads the packages of at most ten nodes, those read longest ago first, so that a large cluster's sync stays short.
5. **A newer installed kernel** is mentioned next to the running one. The page says that a restart uses it *unless another one is pinned*, because the API does not tell which kernel is pinned.
6. **Failures** never fail the sync. The last known values stay, with the reason (`nodes.system_error`).
7. **Kept** in `nodes.system` (JSON, written only by the sync), shown on the node page. The billing API has none of it, and the panel changes nothing on the node.
