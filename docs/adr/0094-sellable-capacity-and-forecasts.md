# 94. Sellable capacity and forecasts

- **Status:** Accepted (built 2026-12-24)

## Context

The capacity report shows what is booked and what is free. It does not say how many servers of a package still fit, what runs out first, or when.

## Decision

1. **Sellable capacity** (`Domain/Capacity/SellableCapacity`, *Reports → Sellable capacity*) counts how many more servers of a package fit, by the rules `NodePlacer` places with: bookings and held moves, over-commit, the node's server limit, maintenance, the cluster firewall, bridges, OS templates (local or shared), placement groups and their storages, and free IPv4 addresses.
   - Shared storages and IP pools are used up by every node that reaches them. Nodes with the fewest ways to go are filled first, and each takes what only it reaches before what is shared. The result can be reached; it never promises more than fits.
   - Every package is counted alone. Packages share the same free room, so their numbers are never added up.
   - Each figure names what stops the next server.
   - All servers of one order take their IPv4 addresses from one pool, as orders do, so a pool's rest smaller than the package needs does not count. IPv6 pools do not run out.
   - An order without a chosen pool takes the first pool with free addresses. When that pool's bridge is only on full nodes, the order is refused although another pool still has room; the report counts that room, because an administrator can choose the pool.
2. **History** (`capacity_samples`, `capacity:record` every six hours, the last run of a day counts, kept 400 days): booked memory and vCPU per node, booked and really used space per storage (a shared one once per cluster), taken addresses per IPv4 pool. What cannot be read leaves a gap.
3. **Forecast** (*Reports → Forecast*): a least-squares line through the last 90 days.
   - It needs 7 measured days over at least 14 days; before that it says so.
   - Confidence is high from 60 days with a line that explains at least 80 % of the values, medium from 30 days with 50 %, else low.
   - Beyond two years it only says *More than 2 years*. The page says it is an estimate, not a promise.
4. **Alert** `forecast`: what is expected to be full within *Panel settings → Monitoring → Forecast alert within* (30 days, 0 off) with at least medium confidence.
5. *Reports → Operations* also shows work per day or week, moves and the backups kept.

Everything follows the administrator's resource scope.

## Not done

Seasonal patterns, and forecasts per package: what is sold next is not known.
