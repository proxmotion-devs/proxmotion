# 72. A privileged agent on the panel host

- **Status:** Accepted (native installs built in 1.0.8-beta.2, Compose in 1.0.8-beta.6)
- **Date:** 2026-12-21
- **Amends:** [ADR 0069](0069-update-center.md) §1; [ADR 0070](0070-recovery.md) remains the recovery contract.
- **Brief:** [master roadmap #209](https://github.com/proxmotion-devs/proxmotion/issues/209), design work for 1.0.8.

## Context

The Update Center prepares a target and prints a host command. Operators
also need to see why a panel service has stopped without finding its unit
and reading journalctl. PHP must not gain root, sudo, the Docker socket or
permission to replace the application to provide these features.

This agent runs on the **panel host**, never on a Proxmox node. It has no
Proxmox credentials and does not replace the API client, guest agent or
the rule against SSH to hypervisors ([ADR 0071](0071-pool-only-visibility.md)).

## Decision

### 1. One restricted local interface

A root-owned agent exposes a versioned Unix socket, accessible only to a
dedicated panel group. Native callers are authenticated by peer uid and
socket permissions. Compose uses a shared socket directory and a dedicated
uid, plus a per-installation credential mounted as a secret in the panel
and helper. There is no public listening port. Credentials rotate through
the host installer; neither credentials nor socket paths are UI settings.

Requests contain a protocol version, request uuid, action, actor snapshot,
expiry and typed parameters. The initial allow-list is `health.read`,
`upgrade.plan`, `upgrade.start` and `operation.status`. An upgrade accepts
only a release version and a previously checked plan identifier: no shell
text, executable, URL, path, environment override, unit name, Compose file
or arbitrary Docker argument. Unknown fields and actions are refused.
Request sizes and rates are bounded; request uuids are retained to reject
replays and return the existing operation on a retry.

The agent owns its installation identity, release sources, trusted release
keys, deployment paths and service allow-list. It independently checks the
target, artifact signature and digest, architecture and compatibility.
A checksum fetched beside an archive alone is not proof of authenticity.
Managed upgrades remain disabled until authenticated release artifacts
and image digests are available. The socket is a privileged capability:
a compromised panel can request the allowed actions, but cannot choose
what root executes. Password confirmation does not protect against a
compromised web runtime; keeping this capability narrow is essential.

### 2. Updates from the page

`updates.manage`, unrestricted resource scope and fresh password
confirmation (no older than five minutes) are required to start an upgrade,
in addition to the normal admin session and mandatory 2FA of
[ADR 0067](0067-roles-resource-scopes-and-audit-trail.md). The confirmation
names the chosen version and expected downtime. Authorization is checked
again before dispatch. The browser never talks to the agent directly.

The controller calls an installation domain service, which records the
request and queues its submission. The agent acknowledges an operation
uuid immediately and runs independently of PHP, Redis and the database.
It repeats the host checks and the checks of ADR 0069; failed checks stop
the managed action. A verified recovery backup and available keys are
required; the UI offers no `--skip-backup` or `--keep-database` shortcut.

- **Native:** a root systemd service stages the verified target and runs
  the host upgrader. The managed upgrade **hands over to the new release's
  own `install.sh`**, rather than continuing with the old installer's
  templates and assumptions. A small bootstrap verifies the new installer,
  preserves the lock and operation identity across handover and prevents a
  handover loop. The target installer revalidates the plan and resumes
  idempotently. This also fixes managed upgrades invoked from the host CLI.
- **Compose:** a separate updater container or host helper owns Docker
  access and a fixed project directory. It replaces only this project's
  pinned release images and runs the migration role. The web, worker and
  scheduler containers receive no Docker socket. Docker access is treated
  as root-equivalent even when the helper itself is not uid 0.

This conditionally amends “the panel never runs the upgrade itself” in
ADR 0069: the panel may request an upgrade; the installed agent executes it.
Without a compatible, reachable agent, or authenticated artifacts, the page
shows the exact native or Compose command and checks as today. It explains
the missing capability and never attempts a privileged fallback in PHP.
System health shows the agent as unavailable and retains only clearly dated
last-known observations; it does not infer healthy host services from a
working web request.

### 3. Progress, locks and recovery

The agent keeps a root-owned journal outside the release directory and
database: target, previous release or image digests, phases, timestamps,
backup reference and sanitized failures. A single host lock is shared
with CLI upgrades, rollback and restore. It coordinates with the panel
preparation and backup locks of ADRs 0068–0070. Duplicate submissions never
start another migration. A restart resumes the recorded operation, never
blindly repeats a command whose outcome is unknown.

The panel polls sanitized progress and imports it into upgrade history.
During maintenance the agent continues even if polling stops; the host CLI
can read the journal. Request, refusal, start, handover, success, failure
and recovery are appended to the audit trail with actor, target and
operation uuid. Events written while the database is unavailable are
reconciled once, with their original timestamps, after recovery.

Before migration, failure can return to the old code or image. After a
migration starts, switching code alone is forbidden. Leave maintenance
active, preserve diagnostics and use ADR 0070's matching code and database
backup. Never run `migrate:rollback` as recovery. A rollback that discards
data needs separate fresh confirmation explaining that loss; a background
health failure cannot authorize it. HTTP and component health checks must
pass before maintenance is cleared. Recovery remains possible from the
host CLI when the web application is broken.

### 4. System health

A new *System health* page needs global `system_health.view` and unrestricted
scope. The agent collects in the background, at most every 30 seconds;
the page reads snapshots with collection time, freshness and unknown states.
It reports the panel host, not customer VM resource usage:

- database and Redis connectivity, queue worker heartbeat and backlog,
  scheduler heartbeat, Reverb, console proxy, nginx and php-fpm;
- active, failed and restarting systemd units or Compose containers,
  restart counts, exit status and at most the last 50 log lines per service;
- database table and index size, host CPU, memory and disk, plus per-component
  cgroup/container CPU and memory, data-directory and log sizes. Shared
  storage is counted once; unavailable attribution is shown as unknown.

Unit state alone is not readiness. Worker and scheduler heartbeats detect
a running process that does no work. Intentionally disabled optional
components show as disabled. Missing required settings are explicit errors,
including `ALLOWED_ORIGINS must be set in production.` from the console
proxy. Log collection uses fixed sources, length limits and structured
allow-lists; unsafe lines are dropped before leaving the agent. No process
environment, configuration dump, authorization header, token, password or
signed URL is returned. Errors feed [ADR 0073](0073-error-center.md).

Failed jobs are listed by job and cause (1.0.8): the class of the job and of
the exception and its first line without secrets, statements or the trace,
for users who may see errors and have no resource scope. The panel never runs
them again; an entry is removed with `errors.resolve` and an audit entry, or
after 30 days.

Sizing advice uses measured peaks and trends: database growth, retained
history, queue wait, worker concurrency, CPU saturation, memory pressure,
disk runway and concurrent console/live-stat sessions. Show the observation
period and explain whether to add RAM, CPU, disk or workers; do not promise
a fixed number of VPS per host. Thresholds and guidance require load tests.

### 5. Agent lifecycle and later component updates

The native root installer installs the service, socket, ownership and
hardening rules. Compose operators explicitly install the helper and its
restricted mounts. Existing installations opt in using a host command;
the web process cannot bootstrap its own privilege. Agent and panel expose
protocol capabilities, support the preceding protocol during an upgrade,
and refuse incompatible mutations. The verified host installer replaces
the agent atomically, preserving its journal and recovery CLI.

Later actions may update PHP, MariaDB, Redis, nginx, Node, OS packages and
images when a supported update or CVE exists. This is a separate delivery
phase: each component needs an allow-listed operation, compatibility and
backup checks, downtime plan and recovery procedure. Database major
versions must not be downgraded by replacing an image. No generic package
manager or shell endpoint is added, and no unattended component update is
enabled by this proposal.

## Consequences

- The panel gains a small, root-equivalent capability that must be reviewed
  and tested as a separate boundary. Root-owned binaries and paths must not
  be writable by the application.
- Native and Compose need tests for replay, malformed requests, signature
  failure, loss of PHP/Redis/database, interrupted handover, lock contention
  and recovery before managed upgrades can be offered.
- This is a proposal only. The agent and the real-host recovery paths are
  not claimed to be implemented or verified by this record.

## What is built (1.0.8-beta.2)

- **Native agent.** `deploy/installer/agent.py` is installed root-owned to
  `/usr/local/lib/proxmotion-agent/` by `install.sh --with-agent`, and kept up to date by
  later runs once installed. Until 1.0.8-beta.7 every install and upgrade put its unit in place
  and so installed the agent without the option. Since 1.0.8 the unit is under
  `installer/agent/`, only the agent's program counts as an earlier choice, and
  `--without-agent` removes it. It uses the Python 3 standard library only and runs as the
  `proxmotion-agent` unit. It listens on `/run/proxmotion-agent/agent.sock`
  (`root:proxmotion 0660`) and accepts only peers whose `SO_PEERCRED` user is `proxmotion`.
- **Protocol 1.** Requests are one JSON line of at most 8 KiB with exactly the fields
  `protocol`, `request`, `expires`, `action` and `parameters`. A replayed `request` uuid returns
  the stored answer. At most 60 requests are accepted per minute. Parameters are only a release
  version matching the release pattern and uuids; the agent takes no paths, URLs or shell text.
- **Actions.**
  - `health.read`: unit states, restarts and filtered journal lines; load, memory, disk;
    sizes of the storage and database directories.
  - `upgrade.plan`: whether the target's signed checksum file verifies against
    `release-signers`. Cached for ten minutes, so no archive is downloaded.
  - `upgrade.start`: once per plan and only while no operation is queued or running. It runs
    `proxmotion upgrade --version <v>` in a transient unit of its own (`systemd-run`), outside
    the agent's sandbox, so a restart of the agent cannot end it.
  - `operation.status`: phase, exit status and the last 200 filtered log lines, from a journal
    in `/var/lib/proxmotion-agent` (root, 0700). An operation found `running` after a crash is
    never started again; when its unit is gone too, it ends as failed, so the next one can start.
- **Signatures.** The release workflow signs the archive and its `.sha256` with
  `ssh-keygen -Y sign -n proxmotion-release` when the secret `RELEASE_SIGNING_KEY` is set. A
  managed `proxmotion upgrade` verifies the signature of the archive it installs; without a
  trusted key or a signature, the page keeps showing the command.
- **Panel.** `AgentClient` talks to the socket, and System health shows the agent's
  observations (`AgentHealthSource`). On *Updates*, the confirmation dialog names the
  selected version, warns of downtime and asks only for the administrator's password.
  The page sends the selected version as both `target` and `confirm_version`. The server
  still requires an exact match, the password, `updates.manage`, an unrestricted scope
  and all required Update Center checks to pass.
  `SubmitHostUpgrade` starts the operation, checks again first, then follows it. Each
  step is audited as `panel.upgrade_requested`, `_started`, `_succeeded` or `_failed`
  (`host_upgrades`).
- **Not built:** the Compose helper, component updates.
- **Not verified on a real host:** the socket, the peer check, `systemd-run`, signature
  verification and a full upgrade through the agent have so far run only in unit tests.

## What is built for Compose (1.0.8-beta.6)

- **Updater container.** The image `proxmotion-updater` holds the same `agent.py`, started with
  `--compose`, `install.sh`, the Docker CLI and the release signers. The service `updater` in
  `compose.yml` belongs to the profile `updater`, so it runs only when the operator sets
  `COMPOSE_PROFILES=updater` in `.env`. It mounts the Docker socket and the project directory and
  has no port. The Docker socket makes it root-equivalent on the host.
- **Who may ask.** The socket lies on a volume shared with `web`, `worker` and `scheduler` only. The agent
  accepts only peers with the uid of `www-data` in the panel image. This replaces the mounted
  credential of §1: the same containers would hold it, so it would keep out nobody.
- **Signed images.** The release workflow writes the digests of the pushed images to
  `images.json` and signs it like the archive. A plan is `signed` only when that signature
  verifies. The upgrade pulls the images and compares each digest with the list before it
  changes `.env` or a container.
- **The upgrade** runs in a container of its own, since it recreates the updater, too. When that
  container is gone before the upgrade ended, the operation is `failed`. It is never started again
  by itself.
- **What it does not do.** It does not change `compose.yml`. A release that needs a change there
  says so in its notes. Health shows the containers of the project without sizes.
