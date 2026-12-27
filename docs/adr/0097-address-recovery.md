# ADR 0097: Giving a server an address back from its page

Status: accepted (2026-12-24)

## Context

*Edit IP addresses* (ADR 0028) was disabled for a server without addresses: one adopted
without any, or one whose address was released. An administrator had to change its
resources to get one. When no pool could be used, the page did not say why.

## Decision

1. The dialog also opens for a server without addresses and starts with one row. The first
   address of an IP version is its primary. A new network takes a network card as before
   (ADR 0076).
2. `Provisioning/Network/AddressPools` sorts the pools of the server's location into those
   it can use and the others, each with one reason: not active, another network model, a
   bridge its node does not have, or no network card left. The page lists both. Pools
   without a free address are named as such.
3. Without a chosen pool, *the next free address* only comes from pools whose bridge the
   server's node has. Before, the first pool of the location was taken and the change was
   refused afterwards.
4. The dialog shows the addresses after the change before anything is sent, why
   anti-spoofing cannot work on the cluster (ADR 0033), and that a server that is off or
   has a silent guest agent gets the address inside only through *Apply again*.
5. An address the guest agent reports (ADR 0089) that lies in a pool and belongs to nobody
   has *Assign…*, which opens the same dialog with that address. Nothing the guest says is
   assigned without the administrator submitting it, and the allocator checks it like any
   other address.

## Consequences

- Ignoring an alert on the dashboard hides it for that administrator; the notice on the
  server page stays until the server has an address.
- The billing API is unchanged.
