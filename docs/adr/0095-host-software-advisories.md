# 95. Advisories and support periods of the host software

- **Status:** Accepted (built 2026-12-24). Extends [ADR 0079](0079-component-vulnerabilities.md), which covers the panel's own packages.

## Decision

1. **Inventory** (`HostSoftware`): only what the software says of itself. PHP's own version, `select version()`, Redis `INFO`, the name nginx hands to PHP with a request, Node.js from `node --version` or the header the console proxy sends when it redeems a ticket, Docker from the optional updater container, `/etc/os-release`, and the Proxmox VE versions the sync recorded. What cannot be read is *Unknown*. Nothing is scanned or tried.
2. **Sources**, every 15 minutes (`advisories:check`, in the background) and with *Check for updates* (queued), while *Component checks* are on:
   - OSV's Bitnami list for PHP, MariaDB, MySQL, Redis, nginx and Node.js: product name and version are sent.
   - endoflife.date for support periods, also of the operating systems of active OS templates: only the product's name is sent.
   - The published security advisories of Proxmotion's GitHub repository.
   - Debian, Ubuntu, Docker, Windows and Proxmox VE have support periods and a link to their makers' notices. Their support periods alone do not establish whether a package is affected.
3. **Limits** are those of ADR 0079 (pinned address, no redirects, 512 KiB, 20 seconds). Advisories already read are kept, so a check may run up to three times in a row. A failed check keeps the last result and says so.
4. **Classification.** *Applies*: the version of the makers' own build is in the affected range. *May apply*: a distribution's package, which can hold the fix under the old version number. *Unknown*: an own advisory without a fixed version. *No longer found*: advisories gone after a version changed, kept 90 days.
5. **Alerts**: `host-software` on the dashboard, and email, Telegram and Discord through the event `component_vulnerability`, once each, for critical and high advisories that apply and for software no longer supported. *May apply* is never an alert: on a well-kept Debian it would never go away.
6. The panel never updates the host. The page says how to, and links to the makers.

## Public bulletins and saved results (2027-01-01)

**Check security now** queues the component and installed software checks.
**Refresh results** loads the saved reports, including the public catalog.
It keeps the selected filters and reports unchanged data or a request failure.
A completed reload can still show an old report if a check is queued or failed.

With component checks enabled, the scheduler queues a public catalog refresh
every 15 minutes. Jobs are spaced 35 seconds apart and check the switch again
before contacting NVD. **Check this component** requests one catalog entry.
Only fixed public keywords, dates and paging parameters go to NVD. Lifecycle
queries send a product identifier. Neither query includes a server name,
a customer identifier, or an inventory version.

Each entry shows up to 20 recent NVD keyword matches from the last 30 days.
The source count may include older or rejected results. A family counts unique
displayed CVEs. Entries can overlap, especially QEMU and VirtIO. A failed
request retains the last saved data and displays a warning. Keyword matches
never count as installed findings or trigger alerts. Node names and package
versions come from the existing read-only sync, subject to node permissions
and scope. An offered package is not evidence that a CVE was fixed.

CVE publication, affected version boundaries, the latest release per series,
and the date a fix shipped are different facts. The host report supplies a fix
date only when the recorded fixed version exactly matches a dated lifecycle
release. For distribution backports or unavailable dates consult vendor notes.
The panel does not scan guests or report public matches to customers.

The nginx web server inventory excludes the NGINX Unit Java advisory
[CVE-2025-1695](https://www.cve.org/CVERecord?id=CVE-2025-1695). The product
correction does not create a remediation history entry or assess Unit itself.
