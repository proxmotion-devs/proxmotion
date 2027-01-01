# 95. Advisories and support periods of the host software

- **Status:** Accepted (built 2026-12-24). Extends [ADR 0079](0079-component-vulnerabilities.md), which covers the panel's own packages.

## Decision

1. **Inventory** (`HostSoftware`): only what the software says of itself. PHP's own version, `select version()`, Redis `INFO`, the name nginx hands to PHP with a request, Node.js from `node --version` or the header the console proxy sends when it redeems a ticket, Docker from the optional updater container, `/etc/os-release`, and the Proxmox VE versions the sync recorded. What cannot be read is *Unknown*. Nothing is scanned or tried.
2. **Sources**, every 15 minutes (`advisories:check`, in the background) and with *Check for updates* (queued), while *Component checks* are on:
   - OSV's Bitnami list for PHP, MariaDB, MySQL, Redis, nginx and Node.js: product name and version are sent.
   - endoflife.date for support periods, also of the operating systems of active OS templates: only the product's name is sent.
   - The published security advisories of Proxmotion's GitHub repository.
   - Debian, Ubuntu, Docker, Windows and Proxmox VE have support periods and a link to their makers' notices. Their notices are per package, which the panel cannot see.
3. **Limits** are those of ADR 0079 (pinned address, no redirects, 512 KiB, 20 seconds). Advisories already read are kept, so a check may run up to three times in a row. A failed check keeps the last result and says so.
4. **Classification.** *Applies*: the version of the makers' own build is in the affected range. *May apply*: a distribution's package, which can hold the fix under the old version number. *Unknown*: an own advisory without a fixed version. *No longer found*: advisories gone after a version changed, kept 90 days.
5. **Alerts**: `host-software` on the dashboard, and email, Telegram and Discord through the event `component_vulnerability`, once each, for critical and high advisories that apply and for software no longer supported. *May apply* is never an alert: on a well-kept Debian it would never go away.
6. The panel never updates the host. The page says how to, and links to the makers.
