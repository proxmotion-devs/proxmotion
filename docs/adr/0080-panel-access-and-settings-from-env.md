# ADR 0080: Where the panel can be opened from

- Status: Accepted
- Date: 2026-12-23

## Context

The staff panel is on the internet. Accounts are protected by passwords,
two-factor authentication and rate limits, but everyone could reach the
sign-in page. API tokens have had address limits since ADR 0008; the panel had
none, and administrators had to build one in their web server.

## Decision

*Panel settings → Security → Panel access* holds a list of addresses and
networks (IPv4 and IPv6, at most 100). An empty list, the default, opens the
panel from everywhere.

1. **What it covers.** `RestrictPanelNetworks` is the first middleware of the
   `web` group. Requests from other addresses get a plain `403` that names
   their address, before the session is read: the sign-in pages, password
   resets, every admin page and the authorization of live channels. A session
   opened before loses access with its next request.
2. **What stays open.** Customers' console pages (`/console/…`), since
   customers come from anywhere with a signed single-use link. The billing API,
   whose tokens have their own address limits. Signed backup downloads, images,
   theme files, `/up`, and the console proxy's internal routes, which have a
   secret of their own. `PanelNetworksTest` fails when a new route is outside
   the `web` group without being listed there.
3. **Whose address counts.** The client's address as `TRUSTED_PROXIES` lets it
   be known (ADR 0054). Without that setting, a panel behind a proxy sees every
   visitor as the proxy. The page shows the administrator's own address, so
   this is visible before the list is saved.
4. **No lock-out by mistake.** Only Owners change the list, after confirming
   their password. A list without the address the change comes from is refused.
   Changes are audited as `settings.updated`.
5. **The way back in.** `php artisan panel:networks` shows the list,
   `--allow=<address or CIDR>` adds to it and `--clear` empties it. The command
   needs a shell on the panel's host, which can do more than that anyway.

The list is in the database, not in `.env`. A restored panel backup brings its
own list; use the command when it was taken in another network.

## Consequences

- An administrator whose address changes is locked out until another one, or
  someone with a shell on the host, adds the new address. Offices with a fixed
  address or a VPN are the intended use.
- The list is a second barrier. Two-factor authentication stays required.
- Every page reads the cached panel settings once more. No query is added.
