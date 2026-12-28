# ADR 0107 — Server backups on their storages, and what a storage can do

- **Status** Accepted for 1.1.0-beta.10 on 2026-12-28.

## 1. Backups are compared with their storage

The panel recorded a backup once (ADR 0051 §4) and never looked again. The sync now lists the backups of
every storage that holds some of the panel's, about once an hour per storage (`BackupInventory`). It
records the size, and what a Proxmox Backup Server says: whether the backup passed its verification, is
encrypted, or is protected.

A backup the storage no longer lists becomes *missing*. It cannot be restored until Proxmox lists it
again. Its row stays, and an administrator deletes it. Absence counts only when the token would have seen
the backup, because Proxmox leaves out what a token may not read:

- the request succeeded and the storage is available,
- the server still has the VMID the backup was taken of, and is not terminated,
- the token holds `VM.Backup` on that VM,
- no task runs on the server: one that deletes a backup removes the volume before the row.

A backup that fails its verification or goes missing is named once in the `storage_unhealthy`
notice. A failed verification does not block a restore: it may be the only copy left. The billing API is
unchanged: it already says whether a backup is restorable, and why not.

*Server backups* lists the backups of all servers in scope, their storages, and servers without a backup
within their schedule (daily 2 days, weekly 9, monthly 40). The panel starts no verification: it would
need rights on the backup server that the token does not have.

## 2. One place says what a storage can do

`Storage` answers whether disks take snapshots, which ones can be rolled back to, and whether a disk
grows while there are any. *Storage capabilities* shows the same answers for every storage.

- **LVM with `snapshot-as-volume-chain`** takes snapshots of qcow2 disks. New disks there are qcow2. A
  snapshot takes as much room as the whole disk, so the panel refuses one that would not fit.
- **ZFS and volume chains** roll back to the newest snapshot only. Proxmox refuses an older one after the
  panel stopped the server. The panel now refuses it before anything is stopped.

Proxmox calls volume chains a technology preview.
