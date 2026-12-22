# 73. One error center with explanations and fixes

- **Status:** Accepted, built for 1.0.8-beta.3 (host units and required settings of the host agent are read only where the agent of ADR 0072 is installed)
- **Date:** 2026-12-21
- **Brief:** [master roadmap #209](https://github.com/proxmotion-devs/proxmotion/issues/209), design work for 1.0.8.

## Context

Failures are scattered across tasks, failed jobs, logs, mail, the browser
and the host journal. Even a small configuration error can prevent a
feature from working without telling the operator where to look. For
example, the console proxy can report `ALLOWED_ORIGINS must be set in
production.` only in journalctl. A bell count without a cause and a fix
does not help the administrator resolve it.

## Decision

### 1. Capture every source through one domain service

An error center records failures, including recoverable warnings, with
severity, what happened, where it happened and what to do next. Adapters
submit structured events to a domain service; controllers remain thin.
Sources include:

- failed tasks and pipeline stages, failed queue attempts and exhausted
  jobs, scheduled command exceptions, non-zero exits and missed heartbeats;
- Proxmox responses and UPID failures, guest-agent operations, webhook
  attempts, mail delivery, DNS publishing and backup-target failures;
- reported exceptions in web and API requests, and frontend runtime errors
  and unhandled promise rejections through an authenticated, CSRF-protected
  same-origin endpoint;
- installer, upgrade and panel-backup failures, including host failures
  imported from the durable journal of [ADR 0072](0072-host-agent.md);
- failed/restarting host units and containers, and missing required settings
  from that agent, including the console-proxy example above.

Expected form-validation responses do not each become incidents. An
adapter still records an operational refusal such as an unsupported backup
export with a useful explanation. Errors from anonymous requests are
captured server-side; there is no anonymous browser-log submission API.
Client reports are untrusted and never choose severity, fix text or scope.

Capture must not throw into the original operation. If database or queue
storage is down, write only sanitized bounded events to a rotating local
spool, then replay with an event uuid for deduplication. The agent has its
own spool while PHP is unavailable. Spool overflow increments a dropped
event counter shown after recovery; the system cannot promise unlimited
history during a host outage.

### 2. Data and grouping

Four tables separate an incident from its occurrences, its history and the reader:

| Table | Fields |
| --- | --- |
| `error_groups` | uuid, stable code, severity, source/component, fingerprint, affected type and uuid with safe label, billing system and location/cluster/node context, first/last seen, repeat count, current generation, last safe summary, recovery time and how it was confirmed |
| `error_occurrences` | event uuid, group, time, release, request/operation correlation id, task/job/stage reference, safe structured parameters and bounded diagnostic sample |
| `error_episodes` | group, when an earlier time it was there began and ended, how that was confirmed, when it was last seen then, its occurrences; the latest 20 per group |
| `error_resolutions` | administrator, group, resolved generation, resolved time; unique administrator/group |

Fingerprint = code + source/operation + affected record uuid + scope
context + catalog discriminator. Unknown exceptions use `unknown_error`
and a normalized, sanitized message: replace timestamps, request ids,
addresses, paths and volatile numbers with placeholders. Never merge
different billing systems or affected resources merely because their text
matches. Context-free errors are global. Message normalization happens
after redaction, before storage, with a versioned algorithm.

Repeated occurrences increment counts and update the last-seen time, with
only a bounded sample retained per interval. A new occurrence advances the
generation: *Resolved for me* hides only the generation that administrator
has seen. Another occurrence reopens it for that reader; it never resolves
the underlying failed task or marks an error fixed for other staff.
Recovery observations are recorded separately. Resolving and reopening
are audited; entries in the append-only audit trail are never edited.

What counts as an open error:

- A job attempt that will be tried again is not recorded, only the last one.
- A success closes the errors of the same operation only: each action of an
  app and each `model:prune` schedule is an operation of its own.
- A verification closes every check error of the server except those that
  failed or could not run this time, a reinstall what went wrong inside the
  old system, a termination everything about the server.
- An outage of Redis or the database that a page or job met ends once the
  health check reaches the service again and it was not met for ten minutes.
  A wrong query is not an outage.
- Errors of pages, jobs, scripts in the browser and the panel itself have no
  success that would close them: they end when they did not come back for 36
  hours: longer than a day, so what fails once a day stays one open error.
  Coming back later opens them again.
- One service that is down is one error: while Redis or the database does not
  answer, the checks that need it are not judged. The scheduler asks the worker
  for its heartbeat, so the worker is judged only once the scheduler has run
  for three minutes. The same service seen by the panel and by the host agent,
  and a cluster that the sync, the dashboard and the usage collection cannot
  reach, are one error too.
- The worker's heartbeat is not missing while the worker is busy with a job,
  at most as long as a job may run.
- An ignored alert returns when an error comes back after it had recovered or
  was resolved, not on every repeat.
- Besides the samples, a group keeps its latest 50 reference numbers, so the
  number on an error page finds the error also when it got no sample.

An error that is over leaves the list and is under *Past problems* at the
bottom of the page, loaded further while scrolling, with when it ended, how
long it was there and how that is known (`ErrorEnd`):

| `recovered_by` | Shown as | Meaning |
| --- | --- | --- |
| `success` | Solved | the same operation succeeded afterwards; for mail, any message that went out, unless the mail server had refused the failed one |
| `check` | Solved | a check of what was wrong passed |
| `quiet` | Not seen again | not confirmed: it did not come back for 36 hours; its length counts until it was last seen |
| `gone` | Closed | the record was removed or reinstalled, or the service switched off |

Only the first two are called solved. An error resolved by the reader and
still there is under *Past problems* too, marked as resolved for them. An
open error says what will close it. Where the panel can tell without
repeating what failed, *Check now* looks at once: health checks and outages
through the same checks as *System health*, checks from inside with a
*Check again* of the server, a failed sync with another sync. It needs the
permission of what it runs, and only the result closes the error; nobody can
mark an error as solved for everyone.

### 3. A catalog of codes, explanations and fix steps

The catalog lives in code, keyed by stable codes that are not translated.
Each entry declares severity, safe parameter names, grouping discriminator,
permission requirements, an English explanation and ordered fix steps with
a guide or Help section. Translate those English keys through Laravel lang
files and `panel/lang/tr.json`, shared with the frontend. Do not store
rendered translations or vendor messages as translation keys. This record
specifies the catalog; runtime strings and translations ship with its
implementation.

Initial examples (guide paths are existing documents; additional Help
anchors must be delivered with the catalog):

| Code | Plain explanation | Fix text and destination |
| --- | --- | --- |
| `proxmox_unreachable` | The panel could not reach the cluster. | Check its address, TLS trust and API token, then retry the connection check. [Proxmox verification guide](../guides/real-proxmox-verification.md). |
| `guest_agent_unavailable` | The server did not answer the guest agent. | Start the server, check the agent installation and retry. [OS templates](../guides/os-templates.md). |
| `pipeline_stage_failed` | A server operation could not finish its current step. | Open the linked task, follow the underlying error's fix, then use the supported retry or recovery action in Help. |
| `queue_job_failed` | A background job failed. | Check worker health and the linked job's cause before retrying it; use Help's queue troubleshooting section. |
| `scheduled_command_failed` | A scheduled command failed or missed its heartbeat. | Check scheduler health and its last result using the installation guide. |
| `webhook_delivery_failed` | A billing system did not accept an event. | Check the endpoint's reachability and response, then retry the delivery from Billing systems Help. |
| `mail_delivery_failed` | A message could not be delivered. | Check the deployment mail settings and use Send a test email in Notifications Help. |
| `dns_publish_failed` | A reverse-DNS change was not published. | Check the pool's DNS provider, zone and credentials, then retry from the server's rDNS section in Help. |
| `web_request_failed` | A panel or API request failed. | Open the affected record and use the correlation id in Help to identify the failed operation. |
| `browser_runtime_failed` | This page could not finish an action in the browser. | Reload the page, check whether the operation already started and report its correlation id through Help if it recurs. |
| `panel_install_failed` | Panel installation stopped before completion. | Fix the failed requirement and rerun the chosen version's installer. Use the native or Compose installation guide. |
| `panel_backup_failed` | The panel backup could not be completed or verified. | Check the key configuration and available space, then create and verify a new backup using the panel-backup guide. |
| `console_origins_missing` | The console proxy has no allowed production origin. | Set the panel's HTTPS origin in `ALLOWED_ORIGINS`, restart the proxy and check its health. [Native installation](../guides/native-install.md) or [Compose installation](../guides/docker-install.md). |
| `host_service_failed` | A required panel component has stopped. | Check the masked last log lines, fix the reported setting or resource shortage, then follow the service restart instructions in the installation guide. |
| `panel_backup_target_failed` | The backup exists locally but its remote copy failed. | Check target connectivity, credentials and capacity; test the target and retry the copy. [Panel backups](../guides/panel-backups.md). |
| `panel_upgrade_failed` | The chosen release could not be installed. | Read the failed phase, resume the pending upgrade or follow the matching-version recovery steps. [Recovery](../guides/panel-recovery.md). |
| `unknown_error` | This operation failed without a cataloged cause. | Keep the correlation id, check the affected operation and consult Help; send a sanitized report if it recurs. |

The implementation adds these codes, each with its explanation and steps
in `App\Domain\Errors\ErrorCatalog`: `proxmox_access_denied`, `proxmox_tls_failed`, `proxmox_task_failed`, `proxmox_request_failed`, `storage_full`, `network_bridge_missing`, `vm_locked`, `foreign_vm`, `task_deadline_exceeded`, `server_order_failed`, `template_copy_failed`, `guest_command_disabled`, `guest_command_failed`, `guest_script_failed`, `guest_gateway_unreachable`, `guest_address_missing`, `guest_dns_failed`, `guest_check_failed`, `app_install_failed`, `app_run_failed`, `heartbeat_missed`, `database_failed`, `redis_unavailable`, `panel_health_failed`, `errors_dropped`.
`guest_gateway_unreachable` names the bridge and VLAN tag of the pool the
gateway belongs to and whether the bridge is VLAN aware, for VMs and
containers alike.

Existing exception classes and machine-readable API error codes map
explicitly first: `ProxmoxUnreachable` to `proxmox_unreachable`,
`GuestAgentException::notReachable()` to `guest_agent_unavailable`, and
backup-target failures to a target-specific code. Other guest-agent errors,
such as disabled commands or timeouts, need their own catalog entries
rather than the unavailable explanation. Test each mapping. A failed UPID
maps its operation
and safe exit status; stage context is attached without copying its state.
Only fixed, tested patterns map known third-party messages such as
`ALLOWED_ORIGINS`; everything else uses `unknown_error`. Do not change
existing API status codes or exception responses to collect errors.

A task, queue failure and exception handler can see the same failure.
Propagate one event/correlation id and use a unique ingestion key to count
it once. A later retry is a separate occurrence with its own outcome.

### 4. Access, secrets and bounded ingestion

`errors.view` and `errors.resolve` are scoped permissions under
[ADR 0067](0067-roles-resource-scopes-and-audit-trail.md). A resource error
also needs the permission to view its affected record. Global host,
settings and installation errors need unrestricted scope and the relevant
global permission. Lists, filters, counts, direct links and notifications
apply the same rules; unauthorized records answer 404. A shared dependency
failure has a global incident and separate safe resource incidents, so its
host logs cannot leak through a scoped task. Deleted resources retain
scope snapshots; records without reliable scope are global only.

Allow-list metadata at the source. Never ingest raw request bodies,
headers, query strings, environment dumps, password fields, app inputs or
outputs, cookies, tokens, private keys, console tickets or signed links.
Sanitize vendor errors and log lines before disk, database, spool or mail;
drop unsafe free text rather than relying on regex masking alone. Browser
reports accept only a bounded message, release, local asset basename and
line/column; no DOM, storage contents, remote URL or source text. Server
context determines the record and scope. Render all samples as text.

Default ingestion limits: 10 browser reports per administrator per minute
and 100 per source per minute. Persist at most one diagnostic sample per
group per minute, at most 4 KiB per sample and 20 samples per group per day.
Coalesced repeats still increase counts; new-group floods have a global
cap and an overflow counter. Bounded buffers flush counters in batches.
These limits apply to local spools too. Limit and sanitize before queueing,
so reporting cannot exhaust the queue or database.

### 5. Retention and notifications

Retain occurrence samples for 30 days and groups/resolution rows for 90
days since last seen by default, including unresolved groups. *Panel
settings* exposes these limits to unrestricted administrators; cleanup
runs daily and audits counts. Active conditions are collected again even
after old history expires. Error history is operational data, not the
append-only audit trail; its retention does not shorten audit retention.

The bell and dashboard banner of [ADR 0059](0059-live-infrastructure-dashboard.md)
link to visible unresolved groups. Existing task/cluster alert categories
reuse the incident id rather than double counting it. Email uses
`AdminNotifier`, event preferences and the repeat window of
[ADR 0044](0044-admin-email-notifications.md), with permission and scope
checks at send time. Extra mailboxes receive only configured safe global
summaries, never resource diagnostics without an authorization model.
Sources with a notification of their own (tasks, app scripts, cluster
syncs, webhooks, panel backups) are not mailed a second time.
Mail contains explanation and a panel link, not raw logs. Notification or
ingestion failures cannot recursively send another failure notification;
record a throttled local diagnostic and show the mail failure in the center.

## Consequences

- Small failures become discoverable without replacing existing task,
  job, audit and host histories. A fix link advises; it never executes a
  privileged repair.
- Delivery needs catalog coverage, English/Turkish parity, cross-scope
  tests, duplicate-event tests, flood limits and secret-redaction fixtures.
- Capture is best effort during outages and explicitly reports lost
  events. No real host or billing behavior is verified by this proposal.
