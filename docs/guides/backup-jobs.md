# Backup jobs

[Türkçe](tr/backup-jobs.md) · [ADR 0111](../adr/0111-backup-jobs.md)

*Backup jobs* answers one question: did everything that should be backed up on a schedule really run? It is under
*Operate* and needs the permission to view nodes.

| Kind | Set up in | What it protects |
| --- | --- | --- |
| Backup | Proxmox, *Datacenter → Backup* | Whole servers, as archives |
| Replication | Proxmox, the VM's *Replication* | A copy of ZFS disks on another node. It is no backup: a deleted file is soon deleted there too |
| The panel's backups of servers | Packages and servers | Servers with backup slots |
| The panel's own backups | *Panel backups* | The panel's database and settings |

The panel reads the jobs of Proxmox with every sync and never changes them. It shows only jobs that cover a server in
the cluster's resource pool. No extra privilege is needed.

## What the states mean

- **The last run failed.** The reason is Proxmox's own, for example `VM is locked (backup)`. The full log is in Proxmox
  under *Tasks*.
- **It did not run when it was due.** An hour after the planned start no run was seen. Usual reasons: the node was off,
  or its clock or the service `pvescheduler` has a problem.
- **Archives of the last run are missing.** The run succeeded, but some servers have no archive from it. They may have
  joined the job later, been on a node that was off, or lost the archive to the retention of the job.
- **The last attempts failed** (replication). Proxmox tries again after 5, 10 and 15 minutes, then every 30.
  *No common base snapshot* means the copy on the target no longer fits: remove that disk on the target, or create the
  job again.

An archive that exists does not prove that it can be restored. Restore one on a test server from time to time.

## Messages on your phone

Turn on *A backup or replication job of Proxmox failed or did not run* under *Settings → Notifications* for email, or
for Telegram and Discord as in [Notifications in Telegram and Discord](chat-notifications.md). A problem is told
once, again for each further failed backup, and ends by itself once the job is healthy.

When the storage of a job is out of reach on every node, that is the message you get. You are not told again of each job
that fails because of it. If a job still has its problem once the storage is back, you are told then. *Notifications*
lists everything of one outage together ([ADR 0112](../adr/0112-incidents.md)).

With a QNAP NAS you can also use QNAP's app Qmanager. It gets its messages from the NAS, not from the panel, so it
still works when the panel is down. Jobs that the NAS runs itself, such as Hybrid Backup Sync, are only shown there.
