# ADR 0112 — One outage, one incident

- **Status** Accepted for 1.1.0-beta.26 on 2026-12-29.

A NAS that goes away is seen three times: the nodes lose its storages (ADR 0104), its extension gets no answer
(ADR 0109 §11) and the backup jobs that write to it fail (ADR 0111). Each has its own notice, and nothing said that
they belong together.

## 1. What belongs together

A **lost network storage** ties notices together. It is an NFS or SMB storage that at least one node could not reach at two
syncs in a row, the same rule as for its own notice. Related are:

- the storage notice of its cluster,
- the notices of the device it lies on, by the relation of ADR 0109 §16,
- the notices of the backup jobs of Proxmox that write to it, **only while no node reaches it**. A storage one node still
  reaches does not explain a failed job.

Related notices that are open at the same time get the same `notices.incident`, a UUID. It is given when a notice is
raised or raised again; two incidents that turn out to be one are joined. It stays after the end, so the history shows
what belonged to one outage. A notice that belongs to no other has none.

Nothing is guessed from time alone: two failures in the same minute without a common storage are two notices. Without
an extension the same works for storages and backup jobs.

## 2. Told once

Whoever was told that a storage is out of reach is not told again of each backup job on it. This is decided **for each
recipient**, from the deliveries of the storage notice: someone who does not get storage notices, may not see its nodes or
whose message failed still hears of the job. The notice of the job is kept and shown either way (`notices.is_held`).

The notice of the device is never held back. It names the cause, comes from another source and has recipients of its own.

## 3. What a device alert names

The alert says which storages lie on the device, with the servers, backups and backup jobs on each, the lost ones first
and ten at most. Each line needs *View nodes* and **all** nodes of that storage in the reader's scope, as its counts cover
all of them. Others get the alert without the line. Recipients without an account, such as a chat, get everything they are set up for.

## 4. The end

Each notice ends by its own source: the sync sees the storage, the extension reads the device, a good run ends the job.
None ends another. When the storage is back and a job behind it still has its problem, `notifications:remind` tells those
who were spared, within ten minutes. A job that recovered meanwhile is never mentioned, neither its failure nor its
recovery.

## 5. Where it shows

- *Notifications*: how many others belong to the same outage, and a view of only those. Only notices the reader may see
  are counted.
- The page of a device: its latest troubles with the storages and jobs of the same outage.
- The dashboard: the storages out of reach on a device that needs attention.

Times are stored and sent in UTC and shown in the reader's time, as everywhere.

## 6. Not done

- No health is derived from another: a storage is not marked because its NAS does not answer, nor the other way round.
- SAN storage, Ceph and Proxmox Backup Server take no part. The panel knows no device behind them.
- The storage notice is one per cluster (ADR 0104) and stays open while any storage of the cluster has a problem. Two
  outages during that time end up in one incident.
- A backup of a server by the panel that failed because of the storage is told as before (ADR 0051 §6).
