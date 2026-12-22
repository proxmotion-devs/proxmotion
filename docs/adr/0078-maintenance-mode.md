# 0078 — Customer maintenance

Date: 2026-12-22
Status: Accepted

## Context

During infrastructure work staff need to stop customers starting operations while billing, monitoring and work already in progress continue. During a panel upgrade even authentication and database access may be unavailable. Billing modules need one way to recognize either interruption.

## Decision

*Panel settings → General* has a separate customer maintenance control. The new `maintenance.manage` permission goes to the roles that manage panel settings. Starting requires confirmation. Staff see a warning on every admin page and those with permission can end maintenance there. Record manual transitions as `maintenance.started` and `maintenance.ended`.

Store the state as a single record in the cached settings table, outside the editable settings. The optional customer message is plain text (up to 500 characters). Interpret an optional future end in the panel time zone with PanelTime (ADR 0077) and store it in UTC. At or after that instant reads return inactive with both fields null. Expiry needs no job.

Group customer writes explicitly in API v1. Check maintenance after authentication, throttling, scope, bindings and billing system isolation, before idempotency. Refuse power actions, reinstalls, primary address, hostname, password and rDNS changes, firewall and rule set changes, SSH keys, snapshot and backup operations including exports and download grants, app installs, retries, upgrades, uninstalls and actions, and new console links. Keep all reads including password retrieval, server creation, termination, suspension, unsuspension, package changes, app entitlements and both app cancellations available. Test the classification of every write. Staff operations, queued and running work, scheduled backups and usage collection continue.

With `servers:read`, `GET /api/v1/status` reports `data.maintenance` with `active`, `message` and `until` (ISO 8601 or null). Server detail includes the same object. Modules should display the message as text and still handle a refusal if maintenance starts after a read.

Both causes return HTTP 503 with `error: maintenance`, a generic top-level `message` and `maintenance` containing the nullable message and end time. `Retry-After` is seconds until the end or Laravel's retry interval, bounded to 1–3600 seconds with a default of 60. A refusal never consumes an idempotency key.

Framework maintenance (`artisan down`, including upgrades and restores) takes precedence over customer maintenance for all v1 requests, even anonymous ones. Skip the early pre-rendered HTML for v1 and consult Laravel's configured maintenance driver before routing. Return only the generic response with both detail fields null, without consulting panel settings or authenticating. Browser pages keep Laravel's usual maintenance handling.

## Consequences

WHMCS and WISECP can use the same screen for both causes. Their changes ship separately. Only a 503 with the stable maintenance error identifies maintenance, since an unreachable Proxmox can also return 503.
