# 85. Downloads of backups from Proxmox Backup Server

- **Status:** Accepted (built 2026-12-23)
- **Date:** 2026-12-23
- **Extends:** ADR 0074 (customer backups), ADR 0071 (pool-only tokens)

## Context

Customers can download their backups from storages that hold vzdump files. Proxmox Backup
Server keeps deduplicated chunks instead, so there is no file, and such backups could not be
downloaded. Its API puts a disk together again: `GET …/admin/datastore/{store}/download-decoded`
returns the raw image. Tried on 2026-12-23 with version 4.2.16: it ignores `Range`, gives no
length, and refuses encrypted backups. `…/snapshots` lists the files with their sizes.

## Decision

1. **The panel reads with its own API token** of the backup server, with the role
   `DatastoreReader` and nothing more, kept like the other readers' credentials. It never
   learns the login the hypervisors use.
2. **The certificate is pinned by its SHA-256 fingerprint,** as Proxmox VE does, since it is
   usually self-signed. The address is resolved and checked once, as for the other readers.
3. **A download is one `.tar.gz` of the raw disk images,** packed while it is sent. Empty space
   shrinks to almost nothing. The VM's configuration is left out: it names the provider's
   storages and networks. Every length is compared with the snapshot's list, and an archive
   that breaks off lacks its end, so it cannot be unpacked by mistake. PHP would still end
   the answer properly, so its worker ends itself: the connection breaks and the browser
   reports the failure.
4. **Copies to backup targets stay unavailable** (`exportable` is `false`). A copy goes on in
   parts across jobs, which needs a source that is read at any place. Reading from the start
   each time would block the queue for customers' other operations. Proxmox Backup Server has
   sync jobs for a second copy.
5. Containers and encrypted backups are not offered.

## Consequences

- No total size and no resuming for the browser. The link, its limits and the pin on the
  backup are the same as for other downloads.
- Packing takes the time of one processor core per download. The limit of downloads at once
  on *Panel settings* covers it.
- A new certificate on the backup server needs its new fingerprint in the panel.
