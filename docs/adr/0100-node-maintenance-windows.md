# ADR 0100 — Maintenance windows of nodes

- **Status:** Accepted (built 2026-12-28 for 1.1.0-beta.3).

## Context

A node can be set to *maintenance* by hand, which keeps new servers off it, and its servers can be moved away in one operation
(ADR 0093). Administrators still have to do both at the right time, remember to end the maintenance, and look by themselves
whether the node came back whole.

## Decision

1. **A window belongs to one node** and has a beginning, a planned end and a reason. Windows of a node do not overlap. Without a
   beginning it starts at once. Times are entered in the panel's time zone and stored in UTC (ADR 0077).
2. **At the beginning** (`nodes:maintenance`, every minute) the node goes into maintenance and the panel remembers its storages
   and bridges. While one window of a node goes on, the next one waits. A window that passed entirely while the panel was not
   running is cancelled with a note, never started late.
3. **Moving the servers away is optional** and off by default. It is an ordinary bulk operation inside the cluster, planned at the
   beginning and with the rights and the resource scope the planner has *then*: someone who lost them moves nothing. Servers
   without a target stay where they are and are shown. **The panel never stops a server, installs an update or restarts a node.**
4. **At the end** the panel compares what the last sync read with the beginning: the sync is recent and newer than the
   beginning, the node is online, storages and bridges that were there are back and were read since, no storage is critical, no newer kernel waits for
   a restart (a warning), no task of the panel runs on the node (a warning) and no drift is open (a warning). A failed check needs a confirmation, and what failed stays on record.
   Maintenance cannot end while servers are still being moved away.
5. **It ends by hand**, unless the window was planned to end by itself; then it ends at the planned time or later, once every
   check passes without a warning. Past the planned end administrators are told once. A node that was in maintenance before the window stays so.
6. **Access**: `nodes.view` to read, `nodes.manage` to plan, end and cancel, `nodes.evacuate` besides to move the servers; always
   inside the resource scope. Everything is audited (`node.maintenance_*`). The notification `node_maintenance` is on by default.

## Consequences

- Servers that cannot move (no room, local devices, no other node) keep running on the node during the maintenance; restarting
  the node then stops them, and the page shows how many are left.
- The servers do not move back by themselves: where they run is chosen again when somebody moves them.
- The checks know only what the panel syncs. They do not look inside the servers.
