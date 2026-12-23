# 74. Customer backups, monthly schedules, exports and downloads

- **Status:** §§1–5 built in the panel (2026-12-22, fake Proxmox and storage only). Billing module changes and real transport checks pending.
- **Date:** 2026-12-21
- **Amends:** [ADR 0051](0051-snapshots-and-backups.md) §1, §6, §7 and Answered questions 3.
- **Brief:** [master roadmap #209](https://github.com/proxmotion-devs/proxmotion/issues/209), design work for 1.0.8.

## Context

Customers can already request a manual backup through the billing API and
the modules. With full slots the API returns `409 backup_slots_full`, even
when the slots hold only scheduled backups. There are daily and weekly
schedules, but no monthly schedule, export or customer download.

This is a new record rather than a replacement section in ADR 0051 because
it changes the explicit no-download decision and adds a transport boundary
outside Proxmox. The earlier behavior and verification history stay in
that record. Sections 1 and 2 supersede its full-slot and schedule rules.

## Decision

### 1. On-demand backups and slots

A customer may request a backup through `POST /servers/{id}/backups` and
WHMCS at any time, outside the scheduled backup window. Existing server
state, busy-task, node/storage concurrency and capacity checks still apply;
"at any time" does not bypass them. A customer backup is `manual` and uses
the same `backup_slots`, not an extra quota.

Without a free slot the request is refused with `409 backup_slots_full`,
with one exception: when the occupied slots are all scheduled backups,
delete the oldest scheduled backup to make room. A full set containing
manual backups is still refused; manual backups are never evicted. Slots
of zero disable the operation. Lowering a quota below the existing count
does not trigger bulk deletion to satisfy a new request.

Under the per-server operation lock and a database transaction, reserve
the requested slot and, when eligible, the oldest scheduled victim. Count
queued/running creations and deletions so concurrent requests cannot both
claim the same space. The accepted request returns `202` with a staged
task: delete the selected volume, confirm completion and remove its row,
then start the new backup. Deletion failure fails the task without starting
vzdump or pretending the slot is free. An uncertain deletion is reconciled
before retry; never select another victim merely because a response was
lost. A busy export/download pins its source and cannot be chosen.

The UI explains before submission that the oldest scheduled recovery point
will be removed. If the new backup then fails, that old point is already
gone; do not promise the success-before-prune guarantee of scheduled
rotation. The task and audit trail record the eviction and the requester.
Idempotency replay returns the same task without deleting another backup.

The backup list includes `replaces`, either null or the scheduled backup's
`id`, `label` and `created_at`. Administrators confirm its UUID. The billing
API needs no additional field. The task keeps this UUID and runs
`delete_oldest_backup` before starting vzdump. A pinned backup is passed
over for the next oldest; when all are pinned the request is refused with
`backup_pinned`.

### 2. Monthly schedules

Add `monthly` beside `none`, `daily` and `weekly`. Preserve the implemented
package inheritance and server override of ADR 0051, Phase 3. A monthly
server is due on day `1 + (server id mod 28)` of the panel's local calendar
month, during the existing backup window and spreading interval. It has
one scheduling key per server and calendar month. A window crossing
midnight belongs to its start date. DST repeats cannot queue it twice;
a missed month is not caught up outside its window.

Existing daily/weekly behavior, node/storage concurrency, retention and
manual-backup protection remain unchanged. The page shows the effective
schedule, time zone and next scheduled time. Monthly is an additive enum
value in package administration, server overrides and API list responses.

### 3. Export targets and source transport

**Release scope.** The panel uses a read-only mount or host-key-checked storage SFTP account and exports to S3 or SFTP. FTP and FTPS remain proposals. Google Drive was added by [ADR 0083](0083-google-drive.md). Providers enforce destination quotas. Copies use their own UUIDs, survive source deletion until expiry and then lose their remote object. Download access ends with the source. See the [operator guide](../guides/backup-exports.md) for limits and verification status.

Administrators register export destinations: S3-compatible storage,
FTP/SFTP and Google Drive. Customers choose only a destination the provider
allows for their service; they cannot submit arbitrary hosts, paths or
credentials. Use encrypted credentials, validated target paths, bounded
timeouts, destination quotas and SSRF checks, including DNS pinning and
redirect checks. SFTP requires host-key verification. Prefer FTPS; plain
FTP requires an explicit administrator opt-in with a warning that transport
credentials and data lack transport encryption.

For Google Drive the administrator registers **their own OAuth app** and
configures its client id, secret and exact redirect URI. The callback is
staff-only with state/CSRF protection; use the narrowest supported file
scope. Encrypt refresh tokens, mask them everywhere, handle expiry and
revocation as target errors, and provide disconnect. Reconnecting never
silently grants access to another account's exports. Provider limits and
OAuth consent requirements must be verified before release.

Exports run as resumable queued operations with byte progress, a checksum,
bounded retry and final verification. `backup_exports` records uuid, source
backup, target, object reference, status, size/checksum, actor, times,
expiry and safe failure; credentials and public URLs are never stored on
tasks. The original backup remains the restore source. Exports do not add
restore slots or become cross-server restore points. Remote-copy retention
is configured separately; the UI says whether an export remains when its
source is deleted. Failed/partial objects are cleaned up idempotently.

**Transport is a prerequisite, not an assumption.** Proxmox `vzdump`
metadata does not itself provide a downloadable archive. Add only a
verified API-based reader through `app/Proxmox/` or an administrator-managed
storage reader restricted to the recorded backup object. Never add SSH to
a hypervisor, host filesystem browsing or broader Proxmox VM/storage
privileges ([ADR 0071](0071-pool-only-visibility.md)). PBS backups are not
single vzdump files (downloads since [ADR 0085](0085-proxmox-backup-server-downloads.md)): export stays unavailable there until an API-supported
materialization path and its permissions are verified. Unsupported sources
return a stable `backup_export_unavailable` reason. The panel-host agent of
[ADR 0072](0072-host-agent.md) must not become a hypervisor agent to solve
this. No source transport is claimed working by this proposal.

### 4. Customer downloads

WHMCS asks the panel for a download grant after checking the signed-in
customer owns the service. This is a sensitive action covered by
[ADR 0075](0075-billing-step-up-verification.md). The panel requires
`servers:secrets`, billing-system isolation and a ready downloadable copy.
It returns a signed, opaque, single-use link valid for at most 60 seconds.
The grant is bound to the billing system, server and exact backup/export;
its nonce is stored hashed and consumed atomically when opened. Verify
signature, expiry, revocation and record ownership before consumption.

The download endpoint streams the authorized object with `no-store`, a
safe attachment name and no referrer. It never redirects to a reusable
storage URL or reveals storage credentials, volume ids or object paths.
An active stream pins its source, has a bounded lifetime and releases the
pin on completion or timeout. A failed stream needs a newly authorized
grant; range requests cannot reuse the link as multiple downloads. Issuing
another grant is rate-limited. Links and response bodies are excluded from
access logs, analytics, audit properties and module logs. Audit grant
issuance, redemption and outcome by ids, not by the bearer URL.

### 5. API and module delivery

- Keep existing create/list/restore/delete routes, scopes, task polling and
  webhooks. Update `backup_slots_full` documentation for the eviction
  exception, and describe a possible delete stage in `create_backup`.
- The panel implements `POST /servers/{id}/backups/{backup}/exports` with an allowed
  target uuid (`servers:write`, idempotent, `202` plus the export resource),
  `GET …/exports` (`servers:read`, safe progress and availability), and
  `POST …/download` with an optional export uuid (`servers:secrets`,
  `201` plus the short-lived link). Pending copies answer `409
  backup_export_not_ready`; unsupported sources answer `422
  backup_export_unavailable`. All bound ids must belong to this server
  and billing system. Target catalogs expose only permitted opaque ids
  and labels, never configuration.
- Extend `docs/api/openapi.yaml` when implementing: monthly enum, slot
  semantics, safe export resources, grants, expiry, refusals and task
  responses. All of these are in the panel's OpenAPI document; the additions are optional for older clients.
- WHMCS adds on-demand availability/eviction wording, monthly display,
  export progress and download actions. WISECP gets the corresponding
  Backups tool actions and messages in its own repository (ADR 0056).
  Both need English/Turkish translations, ownership checks, masked logs,
  idempotency and fixtures. Their releases must tolerate older panels
  that expose no export/download capability; real module behavior remains
  to be verified.

## Consequences

- Backup slots, server ownership, source storage selection, staged vzdump,
  restore reconciliation and snapshot semantics remain those of ADR 0051.
- [Panel backups](0068-panel-backups.md) protect the installation; these
  exports protect customer disks. Their targets, keys and retention remain
  separate. Failures feed [ADR 0073](0073-error-center.md).
- Delivery is gated on transport validation, quota/eviction races, failed
  deletions, monthly/DST tests and expired/replayed/cross-tenant grant tests.
  No provider dependency is selected here; any implementation dependency
  needs an AGPL-3.0 compatibility review.
