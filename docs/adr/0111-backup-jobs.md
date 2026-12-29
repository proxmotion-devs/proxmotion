# ADR 0111 — Backup jobs and whether they ran

- **Status** Accepted for 1.1.0-beta.25 on 2026-12-29.

## 1. Four kinds, kept apart

*Backup jobs* shows what is supposed to run on a schedule and how it went last time:

- **Backup** jobs of Proxmox (*Datacenter → Backup*).
- **Replication** jobs of Proxmox. A replica follows its source, also into a mistake, so it is no backup.
- The panel's scheduled backups of its **servers** (ADR 0051 §6).
- The **panel's own** backups (ADR 0068).

The first two are stored by the sync of a cluster in `backup_jobs`, with the runs seen in `backup_job_runs`
(kept 90 days). The last two are read from the panel's own records and keep their own notifications.

The panel never creates, changes, starts or deletes a job of Proxmox. Jobs that a NAS runs by itself, such as
QNAP's Hybrid Backup Sync, are not shown: no documented interface for reading them was found.

## 2. Which run belongs to which job

`GET /cluster/backup` gives no last run, and a `vzdump` task names no job. The task's log begins with the
command it ran, though, which repeats the options of the job. A task belongs to the job with the same guests or
pool, storage, node and mode. Among several, the one with the fewest differing options wins, then the one that was
due at that time. Only tasks of `root@pam` with `--quiet 1` count: Proxmox's scheduler starts jobs that way, while
the panel's backups run as its token.

A job runs as one task per node. Tasks of one job on different nodes that began within ten minutes are one
run: it failed when one of them failed, and lasted until the last one ended. A task that vanished from
the list of its node without an end counts as failed.

A task writes no command when it fails before its first step, as it does while its storage is out of reach. Such a
failed task belongs to the job that was due within two minutes of its start and whose storage the error names
(1.1.0-beta.26; beta.25 missed these runs).

At most 100 logs are read per sync, and a task that belongs to no job is remembered, so it is read once.
A job that was edited after a run no longer matches it. Runs recorded before the edit stay.

## 3. Only the resource pool

Every read works with the privileges the token has (ADR 0071). Proxmox lists all jobs, also those of guests
outside the pool, so a job is stored only when it covers a guest of the pool. Only those guests are counted, and
an error names another guest neither by VMID nor by reason.

## 4. What is wrong with a job

- **Critical**: the last finished run failed. A replication is a warning at first and critical from its third
  failed attempt in a row, as Proxmox tries again by itself.
- **Warning**: it is overdue, that is, no run was seen an hour after its planned start. While a node that may have
  run it cannot be read, the panel does not say so.
- **Warning**: the last run succeeded, but the storage has no archive for some of its guests. This is read after the
  run and then once an hour. Local storages are read on the nodes that took part.

A job that is switched off is never overdue, and is unknown until it has run.

An archive that exists does not prove that it can be restored. The page says so, and shows the last successful
restore of the panel's servers, and the last check and test restore of the panel's own backups. Restores made in
Proxmox itself are not known to the panel.

## 5. Notifications

`backup_job_unhealthy` goes to administrators with `nodes.view` whose scope holds the job, through email,
Telegram, Discord and the webhook like every other event. It is sent when a job gets worse, and for each further
failed run of a backup job. The retries of a replication are one incident. The notification ends when the job
is healthy again or Proxmox no longer has it. The bell and the dashboard count the jobs with a problem.

QNAP's app Qmanager gets its messages from the NAS itself. The panel neither reads nor sends them. They keep
working while the panel is down, so they are a useful second way, not a replacement.
