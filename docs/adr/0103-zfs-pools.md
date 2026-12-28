# ADR 0103 — ZFS pools

- **Status** Accepted for 1.1.0-beta.6 on 2026-12-28.

## Decision

Keep ZFS pools in `node_pools` ([ADR 0102](0102-storage-pools.md)). Refresh state, raw usage,
fragmentation and deduplication from the list at every sync. Raw size includes parity.
Read each pool once with the disks. Reuse its leaves for the layout. Keep up to 256 tree entries
for display. A failed detail read keeps that pool's last tree, scan and error summary.

Match `zfspool` by the first part of its `pool` value. Show datasets only as configured there.
The `scan/zfs` endpoint requires `Datastore.Allocate`, which the panel token must not have.
Count a directory only when its most specific reported mount names a ZFS pool or dataset.

Reuse storage state and usage rules. Warn about device errors and completed scrubs over 35 days old
with a readable date. Known data errors are critical. Pool warnings stay on the page.

The browser builds a command for unused disks. A host administrator checks every disk and runs it.
The panel never creates a pool or requests more privileges.
