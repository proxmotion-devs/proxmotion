# 59. Live infrastructure dashboard

- **Status:** Accepted (phases 1 and 2 built 2026-12-13; the other phases follow)
- **Date:** 2026-12-13

## Context

The admin dashboard was a page of counts read from the panel's database when it loaded. It showed nothing of what the nodes were doing: CPU, I/O wait, memory, KSM, network, running guests, disk temperatures or recent Proxmox tasks. Its fixed *Needs attention* card took room even when nothing was wrong. Administrators kept the Proxmox web interface open beside it.

The dashboard must not wait for Proxmox when it opens: a cluster can be slow or unreachable. It must also not wake disks or load nodes more than once per interval, however many administrators have it open.

## Decision

1. **Read in the background, shown from the cache.** `nodes:stats` runs every 10 seconds and reads only when the last collection is older than *Panel settings → Monitoring → Read live figures every* (default 30 s, `PROXMOTION_DASHBOARD_REFRESH_SECONDS`). Per active cluster (`LiveMetrics`) it reads:
   - `/cluster/resources?type=vm`: running and stopped guests, vCPUs and memory sold to running guests, and disk reads and writes per second from the change of their counters (a restarted guest counts from the next collection);
   - per online node, `/nodes/{node}/status` (CPU, I/O wait `wait`, load average, memory, KSM `ksm.shared`) and `/nodes/{node}/rrddata` (`hour` every time, `day` every 5 minutes, `week` every 30 minutes);
   - `/cluster/tasks`: the 15 newest Proxmox tasks, plus older failures of the last 24 hours.

   The result is kept in the cache (`dashboard.live.{cluster}`). A cluster that cannot be read keeps its last figures with the error. Network rates are the newest RRD point with data. Proxmox keeps no disk I/O history for nodes, so the guests' disk rates are kept by the panel itself: every sample for an hour, 5-minute averages for a day, 30-minute averages for a week.
2. **Disks** (phase 2): SMART results and temperatures are read every 10 minutes per node (configurable, never more often), the temperature from `/nodes/{node}/disks/smart` for SATA (`Temperature_Celsius`, `Airflow_Temperature_Cel`) and NVMe (`Temperature:`, `Temperature Sensor N:`). Disks that cannot be read, time out, or are virtual show `—`. `wearout` is the rated life left (98 = 98 % left). The wear alert fires when the life left falls to or below thresholds of *Panel settings*.
3. **Alerts** (phase 4): the *Needs attention* card leaves the dashboard. A bell next to the server search shows the number of open alerts, with the alerts, a health summary and *Ignore* (ADR 0047 revision, `dashboard_dismissals`) in its popover. A banner appears at the top of the dashboard only while something is wrong. It covers: a node's memory at or above a threshold (85 %), a disk failing SMART, worn past its threshold or at 70 °C or more, a storage the panel uses at or above its warning, I/O wait at or above *Monitoring → I/O wait alert at* for 5 minutes, an IP pool 90 % used, a node not online, and a panel or Proxmox task failed in the last 24 hours. The thresholds are on *Panel settings → Monitoring*.
4. **The page** (phase 3): the dashboard is rebuilt with a summary row (panel servers by status, Proxmox guests running/stopped, infrastructure counts, IP pool use), a scope (all nodes or one node) and range (1 h, 24 h, 7 days) bar, four resource charts, a node or disk table, top packages and OS templates by servers, and recent panel and Proxmox tasks of the scope. It reloads its live props every 15–30 seconds, pauses while the tab is hidden and reloads when it comes back. Charts stay the panel's own SVG components; no chart library is added.
5. **Reuse** (phase 5): the resource cards, disk table and task list are components; the cluster page embeds them, and a node page (`/admin/nodes/{node}`) shows one node.

Nothing is written to Proxmox. The calls need `Sys.Audit` on `/` (and on nodes), which `PVEAuditor` on `/` already gives (see the permission check).

## Consequences

- One extra `status` and one `rrddata` call per online node every interval, one `/cluster/resources` and one `/cluster/tasks` per cluster; the `day` and `week` RRDs far less often.
- A panel without a running scheduler shows no live figures; the dashboard says when the last collection was.
- History is Proxmox's own averages; the hour range has about one point a minute.
- Tested with faked Proxmox responses only. The field names follow the API viewer and must be verified on a real PVE 9.x node before they are called working.
