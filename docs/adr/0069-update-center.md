# 69. Update Center

- **Status:** Accepted
- **Date:** 2026-12-21
- **Proposed amendment (1.0.8):** [ADR 0072](0072-host-agent.md) lets the panel request an upgrade through a separately installed privileged host agent. Until accepted and implemented, the command-only boundary below stands.

## Context

The *Updates* page (ADR 0061) shows the following:

- the installed version and the channel;
- a preview of each channel built from the GitHub release catalog
  (`ReleaseCatalog`, `PanelUpdates`, `updates:check`);
- the versions this installation has run;
- the `proxmotion upgrade` command for the native and Compose hosts
  (ADR 0055, ADR 0054).

The [1.1.0 roadmap](https://github.com/proxmotion-devs/proxmotion/issues/209)
(Beta 6) asks for more: release notes for each available version,
compatibility, pre-flight checks, backups, a real upgrade history and the
exact command to run. It also asks for this without giving the web
application unrestricted shell, Docker or host access.

The panel runs as an unprivileged user: `proxmotion` natively, the image's
`www-data` in containers. An upgrade replaces its own code, restarts its
own services and needs root on a native host, or the Docker socket.
Granting either to PHP would turn every panel vulnerability into a host
compromise.

## Decision

### 1. The web application prepares and explains; the host executes

The Update Center never starts an upgrade. Its job ends with a checked
plan and the exact command, which the operator runs on the host:

- native: `sudo proxmotion upgrade --version X`;
- Compose, from the project directory: `proxmotion upgrade --compose --version X`.

Both paths already verify the archive or image, lock against concurrent
runs, refuse downgrades, keep a pending target across interruptions and
check the HTTP health afterwards (ADR 0055, ADR 0061). The panel gains no
sudo rule, Docker socket, systemd path unit or writable code directory.

A restricted updater that the panel can trigger is left for a later ADR.
It would be a root-owned service that accepts only *upgrade to the version
in this signed request*. It needs signed release artifacts first
(roadmap Beta 6, *verify artifact authenticity*).

### 2. What the page shows

- **Overview.** The installed version, the channel (configured or
  inferred), the last check and the installation type (Compose or native).
- **Available versions.** Every release newer than the installed one on
  the selected channel, newest first. Each shows its channel badge and its
  release notes (Markdown rendered as text, at most 4000 characters, as
  `ReleaseCatalog` already stores them) with a link to the release. Older
  versions are not offered: a downgrade is a recovery ([ADR 0070](0070-recovery.md)),
  not an update.
- **Pre-flight checks** for the chosen target. Each check is `ok`,
  `warning` or `failed`, with what to do about it:
  - *Requirements.* `Requirements::check()`, the checks of
    `proxmotion:install` and `proxmotion:upgrade` (ADR 0052).
  - *Pending migrations.* Migrations that should already have run point
    to an unfinished earlier upgrade. This is a warning: finish that
    upgrade first.
  - *Disk space.* Free space under `storage/` must be at least 1 GiB and
    three times the newest panel backup. Less is a failure.
  - *Panel backup.* A backup key must be configured, and the newest
    backup must have succeeded and been verified within the last 24 hours
    ([ADR 0068](0068-panel-backups.md)). Otherwise this is a warning with
    *Back up now*. The upgrade takes its own `pre_update` backup anyway.
  - *Running operations.* Running server tasks, panel backups and app
    scripts. Maintenance mode pauses the workers; staged tasks continue
    afterwards (ADR 0032). This is a warning with the count.
  - *Extensions.* Installed extensions that were not made for the target
    ([ADR 0109](0109-extensions.md) §12). This is a warning, the only one
    that does not keep the page from starting the upgrade.
  - *Target.* The target must be newer than the installed version and
    eligible on the channel. Otherwise the check fails.
- **The command** for the chosen target and installation type, with a
  copy button, and the `--check` variant that only shows the plan. The
  command is shown even when checks fail, because the operator decides.
  The page says which checks failed.
- **Upgrade history** (§3).
- **Recovery.** Links to the rollback and restore instructions of ADR 0070.

### 3. Upgrade history

`proxmotion:upgrade` records each run that changes something in the table
`panel_upgrades`:

- the from-version and to-version;
- the started and finished times;
- the result: `running`, `succeeded` or `failed`, with the error;
- the uuid of the `pre_update` backup;
- the number of migrations run.

The from-version is the version this installation last recorded, either
the previous row or the last version `PanelUpdates` saw. A run whose table
does not exist yet, which is the upgrade that creates it, is recorded once
migrations have run. Like `panel_backups`, the table describes the
installation, so panel backups leave it out.

The history replaces the list of seen versions on the page. Seen versions
stay in `panel-updates.json` for the from-version.

### 4. Permissions

The page needs `updates.manage` (ADR 0067). *Back up now* needs
`panel_backups.manage`.

## Consequences

- The operator still needs a shell on the host. In exchange, a compromised
  panel cannot replace its own code or reach the host.
- The pre-flight checks describe the panel's side only. The host-side
  checks (archive checksum, image pull, free space under
  `/opt/proxmotion`, the lock) still run in `proxmotion upgrade`, which
  stops on its own.
- Panel-triggered upgrades remain open for a later ADR, which will need
  signed artifacts.
