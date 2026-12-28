# ADR 0101 — Physical disks

- **Status:** Accepted (built 2026-12-28 for 1.1.0-beta.4).

## Context

Since ADR 0047 and 0059 the sync stores each node's physical disks with SMART's overall result, the temperature and the rated
life left. A disk that cannot give SMART data (virtual, USB, behind a RAID controller) looked the same as one whose reading
failed: a dash. Early signs of a failing disk were not read at all, a disk that appeared was not pointed out, and there was no
list across nodes.

## Decision

1. **Nothing new is asked of Proxmox.** `disks/list` and `disks/smart` are read as before, at the same interval. The counters come
   from the answer the panel already fetched for the temperature.
2. **Three states** say what a reading means: `read`, `unsupported` (the disk is not asked) and `failed` (it should answer and did
   not). A failed reading keeps the last counters with the time they were read, and never changes the disk's health.
3. **Counters**, each shown only when the disk reports it, never as 0 otherwise: hours in use, starts, replaced and pending
   sectors, uncorrectable errors, spare blocks and, for NVMe, the data written. ATA attributes are read by number, because names
   differ per manufacturer. Data written by SATA disks is left out: the unit of its raw value differs too.
4. **Pending sectors are a warning.** They go back to 0 once the disk rewrote or replaced them. Replaced sectors and past errors are
   shown but change nothing: they never go back, so the warning could never end.
5. **New and missing.** A disk is *new* for seven days when it appears on a node whose disks were read before, or comes back. The
   first reading of a node marks nothing. A missing one keeps the time it was first missed. Both go to the activity log
   (`node_disk.appeared`, `node_disk.missing`).
6. **A page for all nodes** (*Node updates → Physical disks*, `nodes.view`, inside the resource scope) lists the disks, the worst
   first, with filters for those that need attention, are new, are missing or could not be read.

## Consequences

The panel still only reads. It does not start self-tests, light a disk's LED or predict a failure. RAID controllers hide their
disks: what is behind them needs the hardware integrations planned later in 1.1.0.
