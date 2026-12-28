# ADR 0104 — Network storage

- **Status** Accepted for 1.1.0-beta.7 on 2026-12-28.

## Decision

Reuse the cluster sync. Keep one NFS or CIFS definition per cluster and storage name.
Read only the fields the inventory needs. From mount options keep only the NFS version.
Discard credentials and domain names. A failed `GET /storage` keeps the last inventory.
Only a successful list can mark a definition missing. The panel never contacts the NAS.
The scan endpoints require `Datastore.Allocate`, which ADR 0071 forbids.

Keep availability and sizes in `storages`. The first loss on an allowed online node starts
`unavailable_since`. A second loss raises a warning. It is critical if the node uses it
for backups or has panel servers on it and it accepts images or container disks.
Proxmox keeps the last reading of a storage for five minutes (`/cluster/resources`), so with a
sync every five minutes the alert comes about 10 to 15 minutes after the loss.
Offline nodes keep their last judgement. Recovery, restriction or disabling clears the loss.
Placement still checks availability immediately. Other storage types and drift checks stay unchanged.

Use the existing `storage_unhealthy` notice per cluster. Only a change for the worse sends mail.
If all eligible online nodes lose the same storage, one line names it and counts the nodes.
Filter network lines and counts by the reader's scope. Resolve the notice once the cluster
has no remaining storage or disk problem.

Group visible definitions by lower-case host and target without a trailing slash.
Keep incomplete identities separate. Count the newest reachable size and use once,
even across clusters. The filters narrow the rows. The summary covers the whole scope.
