# 79. Known vulnerabilities in shipped components

Accepted for 1.0.8-beta.6.

## Decision

Show advisories and the newest offered fix on **Updates**. The only remediation
is a Proxmotion release. No dependency manager runs on the installed host.

### Inventory and privacy

`Components` reads Composer's installed packages, excludes dev names and removes
the leading v from numeric versions. The npm packages built into the pages come
from the panel's own lock, without dev, optional and peer ones. A few build
tools that those packages name themselves are included. The native archive includes the adjacent
console proxy lock. The panel container cannot read the proxy image, so the
production build mounts the same lock and writes `panel/components.json` for
both targets. Both proxy builds use `npm ci --omit=dev`. The inventory holds
`release` and a list of `packages` with ecosystem, name and version. Missing or
empty ecosystems mean unknown. The check covers the bundled proxy version.
It cannot detect drift in an independently replaced proxy container.

`components:check` runs every 15 minutes in the background when enabled. Release discovery stays daily at 04:15. *Check security now* queues both security checks separately from release discovery.
**Check for updates** refreshes both. Opening a page reads local results.
**Panel settings → Monitoring** controls both manual and scheduled component
checks (default on, `PROXMOTION_COMPONENT_CHECKS`, ADR 0038). Release discovery
has its own switch. Turning off checks preserves prior findings and dates
and ends an open `component_check_failed`.

[OSV querybatch](https://google.github.io/osv.dev/post-v1-querybatch/) gets
only Packagist or npm, package name and version, plus OSV's continuation token
for paginated queries. OSV sees the outbound connection's IP. No installation
identifier, panel version, hostname or admin data is included. Look up details
by validated ID. Group intersecting aliases, discard withdrawn advisories,
keep the highest reported database severity (moderate maps to medium) and
use unknown when no supported label is available. Show summaries as plain
text and build links from the ID. A clean check only describes OSV's findings
at that time.

### Limits and trust

One 20-second budget covers resolution and HTTP. Resolve a public IPv4 address
with Linux getent and pin it with cURL. Limit connection time to two seconds,
each request to five seconds and each body to 512 KiB. Disable redirects.
Accept up to 500 packages per inventory, 100 per batch, four pages per batch,
1024 hits per inventory, 256 distinct advisories per check and 32 aliases per advisory.
Cache a validated advisory by its ID and modification date for 30 days, so a panel with
many of them finishes in the next check. An incomplete
answer, timeout or exceeded limit fails the check. Keep the last complete
snapshot for this panel version on the private disk. Two consecutive failures
open `component_check_failed` (ADR 0073). Success recovers it. Never store
response bodies or transport exception messages.

Use the latest local release catalog and the installation channel (ADR 0061),
even while previewing another channel. Try its eight or fewer offered targets
newest first. Fetch the version-bound GitHub asset over HTTPS, allowing one
explicit GitHub asset handoff to `release-assets.githubusercontent.com`.
Cache validated inventories and missing assets for one hour. A 404 or absent
package gives no evidence of a fix. Query OSV for every matching candidate
package version. Recommend the first target with all affected packages present
and no matching advisory or alias. Never infer a fix from version ordering.

The workflow requires the signing key and signs the inventory, checksum and
archive. The web image lacks the host trust store and SSH verifier. The panel
uses the asset for information only. **Review upgrade** selects the target.
The existing signed plan, access, backup, preflight, confirmation and archive
verification continue to govern upgrades, native ones and those of a Compose install with its
updater (ADRs 0069 and 0072). Other Compose installs keep the host commands. See [emergency releases](../guides/emergency-releases.md).

### Alerts and upgrades

Only administrators with `updates.manage` see the findings and the high or
critical alert. Use the optional `component_vulnerability` event and the normal
verified recipients and team addresses of ADR 0044. Remember announced IDs
and aliases across successful snapshots. One mail lists
everything a check found for the first time. A vulnerability itself creates no
error-center entry.

The installer accepts an explicit newer version. The target ships cumulative
migrations. `proxmotion:upgrade` runs all pending migrations in filename order
under maintenance, and records the jump. There is no intermediate-version
requirement today. If a future release needs one, add a signed minimum source
version to release metadata and enforce it in both installer and agent before
switching code. Show the required intermediate target in preflight and run
each hop as a separate fully checked upgrade. This is a proposal only.
