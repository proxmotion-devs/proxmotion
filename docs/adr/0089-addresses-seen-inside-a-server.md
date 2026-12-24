# 89. Addresses seen inside a server

- **Status:** Accepted (built 2026-12-24)
- **Date:** 2026-12-24
- **Extends:** ADR 0032 §6 (checks from inside), ADR 0028 (address edits)

## Context

Support often needs to know which addresses a server really uses. An address the customer added by hand,
one left over from another provider or one that belongs to another server was only visible in a console.

## Decision

1. The server page shows what the guest agent reports: interfaces with their MAC and addresses
   (`network-get-interfaces`), the host name (`get-host-name`) and the system (`get-osinfo`).
2. Each address on one of the server's network cards, matched by MAC, is *assigned here*, *not assigned
   here* or *belongs to another server*. Pools of the server's location only: private ranges repeat
   elsewhere. Addresses of bridges and tunnels inside the guest are *internal*. Loopback and link-local
   addresses are left out. Assigned addresses that no interface has are named as missing.
3. The other server is named only when it is in the administrator's resource scope.
4. It is **shown only** (since [ADR 0097](0097-address-recovery.md) *Assign…* next to a free pool address opens the address dialog with it; the administrator still decides). Nothing is stored, assigned or released: whoever controls the guest decides what
   its agent answers. Texts are limited in length and shown as text.
5. It is read when the page opens and with *Read again*, as a request of its own, only while the VM runs.

## Consequences

- Containers have no guest agent and no such card. The billing API does not give these data.
- The VM firewall already drops traffic from addresses that are not assigned (ADR 0033), so an unassigned
  address is a hint for support, not a leak.
