# ADR 0105 — SAN storage

- **Status** Accepted for 1.1.0-beta.8 on 2026-12-28.

## Decision

Proxmox VE 9.3 added `GET /nodes/{node}/san/luns` and `/san/iscsi/target`. Both need only `Sys.Audit`,
which the panel's token has. Read them after the storage health of a sync, from online nodes whose
own `pve-manager` is 9.3 or newer. Older nodes are not asked. The nodes of a cluster with LUNs or
sessions are read at every sync, any other as seldom as its disks. A failed answer keeps what was known. The page marks a
node whose last reading is older than an hour.

The panel only reads. It never logs in to a target, rescans or changes multipath.

`san_luns` holds one row per node and WWID, `san_sessions` one per node, target and portal. The page
shows a LUN once per cluster. The process or guest that uses a LUN is not stored, only that something
does. While no path works Proxmox cannot say what is on a LUN, so the last known use stays.

A LUN without a working path is critical when it is in use, otherwise a warning. Fewer working than
expected paths, a pending map, or several paths without a map while it is in use are warnings. One
single path is shown, but raises no alert: many small setups have only one.

A shared LVM storage needs its LUN on every node it may run on. An online node that does not see it
gets a row that says so. A LUN in use that disappears stays, as a warning, until an administrator
forgets it. An unused one is removed.

Alerts use the `storage_unhealthy` notice. A LUN is named once for all nodes with the same problem, and
readers see only nodes in their scope. iSCSI sessions raise no alert of their own: a lost session shows
as a lost path of its LUNs.

Proxmox leaves LUNs and their paths out of `disks/list`, so *Physical disks* does not list them.
