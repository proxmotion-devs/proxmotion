# ADR 0102 — Storage pools

- **Status** Accepted for 1.1.0-beta.5 on 2026-12-28.

## Context

A storage can use a directory, an LVM volume group or a thin pool. Some pools have no storage.
The disk layout already needs the same three Proxmox lists.

## Decision

Read directories and volume groups when the disks are due. Thin pools are still read at every sync, because their
metadata can fill up quickly. Reuse the answers for disk mapping and storage health; nothing is asked twice. Keep the last inventory if a list fails.
Match a pool by node, kind, parent volume group and name. A directory uses its full mount path.
A thin storage uses both its thin pool and its volume group.

The first complete reading sets the baseline, even if it is empty. Log appearances and disappearances after that.
Keep missing pools until someone with `nodes.manage` forgets them. Log that action too.

Thin pools use the storage thresholds for data and metadata. An inactive thin pool raises a warning.
A volume group can normally be full. Pool health appears only on the page. Storages keep their notifications.

The panel creates nothing. Creation needs `Sys.Modify` on `/` and `Datastore.Allocate` on `/storage`.
Those rights exceed the token limits in ADR 0071. The browser builds a command for a disk last reported unused.
A host administrator must check the disk and run the command as root on that node. It destroys all data on the disk.
