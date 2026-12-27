# 93. Operations on many servers

- **Status:** Accepted (built 2026-12-24)
- **Date:** 2026-12-24
- **Extends:** ADR 0037 (moving servers), ADR 0058 (template copies and disk moves), ADR 0067 (roles and scopes)

## Context

Before a node's updates every server has to leave it. A storage that is replaced has to be emptied. Until
now an administrator did this server by server, or queued every move of a node at once, which copied all
disks at the same time and left no overview of what had failed.

## Decision

1. **One engine.** Power actions (start, shut down, restart), moves to other nodes and disk moves of many
   servers are one `bulk_operations` row with one `bulk_operation_items` row per server. Emptying a node is a
   bulk move with a source node, emptying a storage a bulk disk move with a source node and storage.
2. **Same services, same checks.** Each server goes through the service its own page uses (`ServerPower`,
   `ServerMover`, `DiskMover`), as an ordinary task, with the rights and the resource scope the administrator
   has at that moment. The bulk operation adds nothing to what they may do.
3. **A plan first.** The page shows, per server, where it goes, whether its disk is copied and why it cannot
   be done now. Without a chosen node every server gets one of its cluster: the largest servers first, each
   to the node with the most memory left, counting what the plan already gave to that node and its storages.
   Everything but starting servers asks for a typed phrase. Moves to another location stay on the server's
   own page, as they change addresses. Cutting the power is not offered for many servers.
4. **A few at a time.** At most `concurrency` servers (1 to 10) are worked on. `servers:advance-operations`
   runs every ten seconds and `AdvanceBulkOperation` once per operation; one lock per operation keeps two
   runs from starting the same server twice. A request is accepted once (`request_uuid`).
5. **Planned again when due.** Servers placed automatically get their node at the moment they start, since
   capacity may have changed. A server busy with another task is tried again every 30 seconds for about 20
   minutes, an unreachable cluster four times.
6. **Done means recorded.** An item succeeds only once its task succeeded and the panel records the server
   where it should be. A move whose outcome Proxmox has not confirmed stays *Checking with Proxmox*, keeps
   its place among the running ones and its reservations (ADR 0037), and is settled by `moves:recheck`.
7. **Pause and cancel** start nothing more; what runs finishes. Nothing is rolled back. Failed and not
   started servers can be tried again, one or all. An emptied node or storage lists the panel's servers
   still on it, also those that were not part of the operation.
8. **Rights.** `servers.power.*`, `servers.move`, `servers.disk_move` or `nodes.evacuate` for the kind of
   operation. An operation is visible only to administrators whose scope holds all its servers.
   Audited as `server.bulk_started`, `.bulk_paused`, `.bulk_resumed`, `.bulk_cancelled`, `.bulk_retried`,
   next to the entries of each server.

## Consequences

- At most 100 servers per operation. A larger node is emptied in rounds; the plan says so.
- `POST /admin/nodes/{node}/evacuate` and `useNodeEvacuation` stay for themes that use them.
- Containers and VMs the panel does not manage stay on an emptied node; the panel cannot see VMs outside
  its resource pool (ADR 0071).
- The billing API and the modules are unchanged. Operations are kept for 180 days.
