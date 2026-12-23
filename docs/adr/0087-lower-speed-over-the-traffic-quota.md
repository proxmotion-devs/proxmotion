# 87. A lower port speed once the traffic quota is used up

- **Status:** Accepted (built 2026-12-24)
- **Date:** 2026-12-24
- **Extends:** ADR 0039 (traffic quotas and usage limits)

## Context

Over its traffic quota a server could only be recorded or suspended. A suspension takes a paying
customer offline for the rest of the month. Many hosts instead let the server go on, slower: a
1 Gbps plan with 1 TB runs at 100 Mbps, without a limit on traffic, once the 1 TB is used up.

## Decision

1. *When a server is over its quota* on *Panel settings* gets a third choice, `throttle`
   (*Lower its port speed*), next to recording and suspending. Nothing changes until it is chosen.
2. **The speed** is the package's *Port speed over the quota*, else the one of *Panel settings*
   (100 Mbps). Like the reinstall limit it is not copied to servers: a change applies to every
   server of the package, also to one that is slow already. A server whose own port speed is not
   higher is left alone.
3. **How.** A `throttle` task sets `rate=` on each of the server's network cards and nothing
   else. Proxmox applies it to a running VM without a restart. `servers.throttled_mbps` holds the
   lower speed, and `port_speed_mbps` keeps the server's own. Everything that writes a network
   card uses the lower of both (`Server::effectivePortSpeed()`), so a reinstall, a move, a
   rollback, a restore or an upgrade does not give the speed back early. An adopted server may
   have a limit somebody set in Proxmox, which adoption does not record: when that is slower it
   becomes the server's port speed before the first change, so it is kept and given back.
4. **Back again.** An `unthrottle` task restores the speed when a new period starts, or when the
   quota is raised or removed, at the next collection (at most 5 minutes later). Exempting the
   server from usage limits does the same.
5. **Compared at every collection.** A suspension happens once per violation, so that an
   administrator can undo it. The speed is instead compared with what it should be each time: a
   server that was busy is slowed down 5 minutes later, and a change that failed is tried again
   after an hour. To give one server its speed back early, raise its quota or exempt it.
6. The choice belongs to the violation, as in ADR 0039: changing the setting applies to servers
   that go over their quota from then on. A server suspended or slowed down already stays so
   until its period ends.
7. **Shown** on the server page, in the traffic report and the email about the violation, and
   audited as `server.speed_lowered` / `server.speed_restored`. The API's `traffic` gains
   `throttled_mbps`; `server.usage_exceeded` may carry the action `throttle`, and tasks the types
   `throttle` and `unthrottle`.

## Consequences

- Traffic is counted every 5 minutes, so a server may use a few gigabytes beyond its quota at
  full speed before it is slowed down (at most about 37 GB at 1 Gbps).
- Proxmox limits each direction on its own: 100 Mbps in and 100 Mbps out.
- With several network cards each gets the lower speed, as with the port speed.

## Verification

2026-12-24, Proxmox VE 9.3.1, a Debian 13 server on a standalone node, with real TCP traffic:
about 1000 Mbit/s before, 88 (out) and 98 (in) Mbit/s once the quota was used up, about 1000 again
in the new period, the server running throughout. A package's own speed, a restart, a rollback to a
snapshot taken at full speed, a raised quota and an exemption behaved as decided. A failed change
and its retry, an adopted server's own limit, and a move or restore while slowed down are covered
by tests only. On an Ubuntu 24.04 server with two network cards both were slowed down, also through a
reinstall.
