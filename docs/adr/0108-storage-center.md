# ADR 0108 — One page for every storage and its parts

- **Status** Accepted for 1.1.0-beta.11 on 2026-12-28.

## 1. A page over what the sync already recorded

Betas 4 to 10 gave physical disks, pools, network storage, SAN, Ceph and server backups a page each. An
administrator had to know which one to open. *Storage* now shows all storages, their space, and one list
of everything wrong in any of those parts. Every row links to the page that explains it.

`StorageCenter` reads the panel's database only. It adds no table, no job and no request to Proxmox, and
no record gets a second identity: rows and links use those of the existing pages.

## 2. What counts once

- A shared storage counts once per cluster, and storages on the same file system share their space, by the
  rules of the dashboard (`Overview::storage()`).
- A LUN seen by several nodes is one entry, as the node that sees it worst.
- Backups are one entry per cluster and kind (missing, failed verification) with their number.
- The list shows at most 50 entries, the worst first, and says how many are left.

Readings of a node that is not online, or of a cluster whose last sync failed, are old. Such disks, pools,
LUNs and Ceph are left out of the list, and the storages are shown as *Unknown* instead of with the health of their last reading.

The page filters by cluster and by node, and passes the filter on to the pages it links to. Everything is
limited to the administrator's scope. Backups appear only with `servers.view`.

## 3. History and outlook

The chart adds up the daily samples of ADR 0094 for the storages on the page, over 90 days. A day on which
a storage was not read counts its last value for up to seven days, so a short outage is no dip. The outlook
of each storage is the forecast of the reports, for the space used.

## 4. Storages from plugins

Proxmox reports the content types and usage of a storage whatever its type, so the panel lists a storage of
a vendor's plugin and can place servers on it. It does not say whether the plugin takes snapshots or linked
clones. *Storage capabilities* therefore names such a storage as one from a plugin; the panel makes full
copies on it and offers no snapshots.

## 5. The menu

The storage pages are the children of one *Storage* entry under *Infrastructure*. The links between them on
the pages themselves are gone. The storage alert of the header leads to this page.
