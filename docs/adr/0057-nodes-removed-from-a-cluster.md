# 57. Nodes removed from a cluster

- **Status:** Accepted (built 2026-11-05, extended 2026-12-27: offline nodes, clusters, servers on lost nodes, history)
- **Date:** 2026-11-05

## Context

`ClusterSynchronizer` mirrors the nodes `GET /nodes` lists. A node Proxmox stopped listing, e.g. after `pvecm delnode` or a rename, was only given the status `unknown` ("Not reported"), so its servers keep a node (ADR 0005: the panel's database is the source of truth, nothing is deleted on a sync). Nothing ever removed it: the panel had no action for it, so a node taken out of a cluster stayed on the cluster page for good. Its storages stayed `is_available` and its bridges `is_active`, because the sync only touched those of the nodes Proxmox listed: the create wizard offered them, the placement group form let administrators add the node, the capacity report counted its CPU, memory and disks, and its bridge addresses stayed protected and reserved in IP pools.

A node row cannot simply be deleted: `servers.node_id` is restricted, and terminated servers keep their node as history, as do server moves.

That `GET /nodes` drops a node after `pvecm delnode` is believed from Proxmox's source (it lists the corosync node list) and has not been checked on a real Proxmox VE.

## Decision

1. **The sync takes a missing node's storages and bridges with it.** Nodes Proxmox no longer lists stay `unknown`, and their storages become unavailable and their bridges inactive in the same transaction.
2. **Administrators can remove such a node from the panel** (*Delete* on its card, `DELETE /admin/nodes/{node}`, `NodeRemover`). Only a node with status `unknown` (or `offline`, §8), without servers that are not terminated, and without a move from or to it that is queued, running or failed after Proxmox had moved the VM and not yet recorded. Nothing is changed on Proxmox. Audited as `node.removed` with its name, cluster and bridge addresses.
3. **Removal is a soft delete** (`nodes.deleted_at`). Every query on nodes leaves it out (placement, forms, reports, protected addresses, the sync's own lists), while `Server::node()` and the move's `sourceNode()` / `targetNode()` still find it for terminated servers and past moves. Its storages, bridges and disks stay as rows of the removed node.
4. **The addresses the sync reserved for it are released**: addresses on its bridges that no other node of the location has, still unassigned and reserved with the sync's note `Proxmox node`, are freed.
5. **It comes back when Proxmox lists it again** (rejoined, or the node was renamed back): the sync restores it with its placement settings instead of creating a second row (`nodes` keeps its unique `cluster_id, name`).
6. **Until removed, a node with status `unknown`** is left out of the create wizard and of the capacity report's capacity (its booked servers still count), and is listed in the placement group form only while a group still has it.

Extended on 2026-12-27 (issues 474 and 475: machines that were switched off for good could not be removed):

7. **A cluster can be removed while deleted servers and past moves still point at it.** Clusters are soft-deleted too (`clusters.deleted_at`, `ClusterRemover`), together with their nodes, templates and drifts. Only servers that are not terminated, unfinished moves and template copies stop it; whether Proxmox can be reached does not matter. Its API tokens are erased, and its backups are no longer listed (their archives stay where they are). Adding the same cluster again makes a new one. A location goes with its removed clusters unless servers or moves point at them.
8. **An offline node can be removed on its own**, with the same conditions as one Proxmox no longer reports. A dead node stays in Proxmox's list until `pvecm delnode`; it stays removed here while it is listed as offline and comes back once it is online. **Its servers** can be deleted from the panel alone: the delete dialog of a server whose node is not online, or whose cluster failed its last sync, offers *It is gone for good*. The task still tries Proxmox first and deletes the VM as usual when it answers; only when it does not, nothing is deleted there, and the addresses are freed. Never automatic, never through the billing API, since a machine that comes back would use addresses given to others; audited with `node_gone`.
9. **History.** *Clusters* lists the removed nodes (cluster, location, address, servers it had, last seen, removed) within the administrator's scope.
10. **Its address leaves the cluster's API hosts** (added on 2026-12-29), so the panel no longer asks a machine that is gone. The last host stays, and so does an address another node of the cluster has. An offline node that was not removed keeps its address there: the panel tries it last and uses it again once it answers. A node that comes back does not get its address back on the list; an administrator enters it under *Edit*.

Two related fixes of the sync come with it: an empty `GET /nodes` answer fails the sync (Proxmox always lists the node that answers) instead of marking every node `unknown`, and a node whose `/network` call fails keeps its last bridges instead of failing the sync of the whole cluster. `infra:sync` goes on with the other clusters after any error of one, not only a Proxmox error.

## Consequences

- A node removed by mistake while Proxmox does not list it comes back by itself once Proxmox lists it again.
- A server left on such a node can be terminated (2026-12-24): Proxmox fails every request to the node, so the panel deletes nothing there and only frees the addresses, once the sync has marked the node `unknown`, Proxmox does not list it and the VMID is free in the cluster. If the machine still runs outside the cluster, its VM has to be deleted there.
- Servers left on a node Proxmox no longer lists (moved in Proxmox by hand, drift `node_mismatch`) block its removal until an administrator resolves them.
- Not done: a node renamed in Proxmox is a new node; its servers are not moved to it.
