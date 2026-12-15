# 61. Release channels and automatic upgrade discovery

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

The [native installer](0055-native-installer.md) and the
[Compose updater](0054-production-docker-images.md) share a release resolver
in `deploy/installer/install.sh`. Without an explicit version it asks GitHub
for `releases/latest` and rejects any tag containing a prerelease suffix.

On 2026-12-14 that endpoint returned `v0.1.9-rc.5`, marked as a regular
release. The installer rejected it and stopped. The published prereleases
`v0.1.9-rc.6` and `v0.1.10-beta.1` were invisible to that lookup. An older
stable release existed, but installing it would downgrade an RC or beta panel.

Administrators need a predictable answer to two questions. Which releases
will this installation follow, and what will the next upgrade do?

## Decision

### 1. Resolve one channel for both installation modes

Use the same discovery and selection rules for native and Compose upgrades.
A channel defines which versions may be selected automatically.

| Channel | Eligible versions | Example |
| --- | --- | --- |
| `stable` | Stable only | `1.2.3` |
| `rc` | Stable and release candidates | `1.2.4-rc.2` |
| `beta` | Stable, release candidates and betas | `1.3.0-beta.1` |

Resolve the target in the following order.

1. **Pending upgrade.** Resume the recorded target without querying GitHub
   for a replacement. Validate it against the current version. Reject a
   conflicting explicit version or a channel flag that excludes it. A
   changed configuration never redirects a recovery attempt.
2. **Exact version.** `--version X.Y.Z` or a valid explicit prerelease
   bypasses channel discovery. Keep the existing validation, artifact checks
   and downgrade protection. Reject combining a version with a channel flag.
3. **One-time override.** Accept exactly one of `--stable`, `--rc` and
   `--beta`. These flags never rewrite the channel preference.
4. **Saved preference.** Read an optional `PROXMOTION_CHANNEL` from
   `/opt/proxmotion/shared/.env` on native hosts or the project's `.env` for
   Compose. Parse this key as data without sourcing the file. Reject duplicate,
   empty or unknown values with an actionable error. Leave the example
   setting commented out so upgrades preserve inference.
5. **Inferred preference.** With no saved preference, infer the channel from
   the native panel's `VERSION` or Compose's validated `PROXMOTION_VERSION`
   pin. Show the running Compose version separately. If it differs from the
   pin, refuse a new upgrade until reconciled. Permit pending recovery.
   Infer `stable` for a stable version, `rc` for an RC and `beta` for a beta.
   For an unknown suffix require an explicit choice.
6. **Fresh installation.** Default to stable. Keep explicit version and local
   archive installation available. Leave existing repair semantics intact.

Inference runs on every invocation. A beta panel that moves to a stable
release follows stable next time unless the operator saved
`PROXMOTION_CHANNEL=beta`. Similarly, a one-time override can change the
next inferred channel by changing the installed version. Persist a preference
by editing the environment file. The host command reads it on the next run.

### 2. Discover published versions independently of GitHub's Latest label

Fetch the repository's paginated GitHub releases list over HTTPS. Use a JSON
parser available before panel bootstrap, with an explicit dependency check
for both host modes. Keep the command usable before Laravel is installed.
Follow pagination to completion with request timeouts and bounded responses.
If a page fails, report incomplete discovery and stop. Never choose a target
from a partial result.

- Skip drafts and unpublished entries. Accept a single leading `v` followed
  by a version accepted by the installer's `version_is_valid`.
- Recognize `X.Y.Z`, `X.Y.Z-rc.N` and `X.Y.Z-beta.N` for automatic selection,
  where N is a non-negative integer without leading zeroes. Exclude other
  suffixes from automatic discovery.
- A historical RC or beta tag stays in its named channel even when GitHub
  marks it as a regular release. Exclude a plain version marked prerelease
  from automatic selection. Ignore the Latest label and publication order.
- Deduplicate and compare eligible versions with `is_newer`. Compare the
  numeric core first. For the same core, stable outranks RC, which outranks
  beta. Compare numeric suffixes numerically, so `rc.10` follows `rc.9`.
- Select the highest eligible version. If it is equal to or older than the
  installed version, report no newer eligible release and exit successfully.
  An explicit downgrade remains an error. Distinguish an empty channel from
  an API failure, rate limit, malformed response or incomplete release.
- Check availability of the selected native archive and checksum or the
  exact versioned Compose images before switching. If the newest target is
  incomplete, report it and stop. Never silently substitute an older build.

Keep the release workflow's tag and `panel/VERSION` consistency check.
Publish beta and RC tags as GitHub prereleases with exact image tags only.
Reserve floating image tags and GitHub Latest for stable releases.

### 3. Expose the decision before making changes

| Command | Behaviour |
| --- | --- |
| `proxmotion version` | Show installed version and channel source offline. |
| `proxmotion upgrade` | Resolve and apply the eligible target. |
| `proxmotion upgrade --check` | Show installed version, effective channel, source, target and outcome. |
| `proxmotion upgrade --list` | List recognized published versions in descending order with channel, eligibility and release link. |
| `proxmotion upgrade --beta --check` | Preview a one-time beta selection. |
| `proxmotion upgrade --rc` | Allow release candidates and stable releases for this run. |
| `proxmotion upgrade --stable` | Wait for a newer stable release if the installed version is ahead. |
| `proxmotion upgrade --version 0.1.10-beta.1` | Request that exact version. |

Support `--compose` on version and upgrade commands from the Compose project
directory. Preserve the standalone installer entry point for Compose users.
Reject conflicting flags before network or filesystem changes. Treat
`--list` and `--check` as mutually exclusive read-only modes. Listing may
filter by channel and cannot be combined with an exact version.

Read-only commands must never pull images, download archives, edit settings,
create pending targets, back up data, run migrations or enter maintenance.
A check during recovery shows the pending target. A list during recovery
may show the catalog but must identify the pending target separately.
Return a nonzero status for invalid input or failed discovery. Give a useful
retry message and the explicit version alternative when discovery fails.

### 4. Preserve the upgrade transaction

Change discovery before the existing upgrade steps. Keep locks, backups,
checksum verification, maintenance ownership, migrations and health probes
from [ADR 0055](0055-native-installer.md). Keep
[the panel upgrade command](0052-install-and-upgrade-commands.md) independent
of host release selection.

Native recovery uses `/opt/proxmotion/upgrade.pending`. Compose recovery uses
`.proxmotion-upgrade.pending`. Pull all three exact images before changing
the Compose pin. Check the running version and health before clearing the
pending target. Never write an inferred channel into either environment file.

## Rollout

1. Implement and test discovery, command options and recovery in the host
   installer. Update both installation guides, CLI help, example configuration
   and release notes together.
2. Existing hosts with the old resolver need one explicit
   `sudo proxmotion upgrade --version <first-version-with-channels>` or the
   updated standalone installer. Compose operators must also update their
   host-side installer script. Pulling an image alone cannot replace it.
   Do not advertise a specific version until the release includes the change.
3. The English and Turkish **Updates** page previews all three channels.
   A preview only changes the displayed commands. The host remains responsible
   for channel configuration, final target selection, recovery and upgrades.

## Panel checks and notifications (2026-12-15)

The scheduler runs `updates:check` daily at 04:15 in the scheduler timezone
unless `PROXMOTION_UPDATE_CHECKS=false`. A rate-limited admin POST runs the
same check. A shared lock prevents overlapping requests. Opening the page
or switching channels never contacts GitHub. The panel uses its configured
channel or infers it from the running version. The host command remains
authoritative if a Compose pin or cached configuration differs.

Keep a snapshot in private persistent storage. Replace it atomically after
successful discovery. Keep the prior catalog and mark it stale if discovery
fails. Display plain text excerpts and links built from verified version
syntax. Record the last 30 observed version changes. Observation times do
not establish when an upgrade completed or whether host health checks passed.

A newer eligible release raises a dismissible [dashboard alert](0059-live-infrastructure-dashboard.md)
and sidebar badge. A different version gets a new signature. Use the existing
administrator mail settings and a distinct optional notification event.
Remember announcements across scheduled and manual checks. The web process
never invokes the installer, changes the host environment or mounts a Docker
socket. Browser-triggered upgrades require a separate decision.

## Consequences and acceptance checks

Listing releases costs more API requests than one Latest lookup. Exact
versions remain usable during discovery outages if artifacts are reachable.
The scope covers host release selection. It does not change tenant access,
billing APIs, Proxmox operations or database migration policy.

Extend `deploy/installer-upgrade-test.sh` and
`panel/tests/Unit/Installer/InstallerVersionTest.php` with offline fixtures.
Run ShellCheck and exercise both host modes.

- Reproduce the historical Latest mismatch with stable `0.1.8`, RCs
  `0.1.9-rc.5` and `0.1.9-rc.6`, and beta `0.1.10-beta.1`. From RC 5,
  default discovery selects RC 6, `--beta` selects the beta, and
  `--stable` reports no newer stable version without downgrading.
- Cover unsorted pages, duplicate tags, drafts, unknown suffixes, conflicting
  metadata, numeric suffix ordering and promotion to stable at the same core.
- Verify saved and inferred channels, one-time overrides, invalid flags,
  Compose pin drift and an unavailable running container.
- Simulate an offline API, rate limiting, malformed JSON, a failed second
  page, missing assets, checksum failure and a failed image pull. Confirm
  the current release remains usable and no new pending target is written.
- Verify read-only runs leave installations unchanged. Interrupt each
  upgrade mode, publish a newer release in the fixture, then confirm a retry
  still finishes the original target before a new selection is possible.
