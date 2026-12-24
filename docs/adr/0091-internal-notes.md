# 91. Internal notes

- **Status:** Accepted (built 2026-12-24)
- **Date:** 2026-12-24
- **Extends:** ADR 0067 (roles, resource scopes, audit trail)

## Context

Staff had no place to leave a note for each other on a server, node or cluster.

## Decision

1. Servers, nodes and clusters have notes: plain text up to 5,000 characters, at most 100 per record, with
   author and time. Pinned ones come first and also show on a server's overview.
2. Two permissions: `notes.manage` (write, edit, pin) and `notes.delete`. The migration gives them to
   built-in roles that operate and terminate servers. Reading a note needs the permission to see its
   record, and the record must be in the administrator's resource scope.
3. The activity log records that a note was written, changed or deleted, never its text: the log cannot
   be edited, and a note may hold something that must go.
4. Notes are never part of the billing API or its webhooks and are shown as text, not as HTML.

## Consequences

- Notes stay with a terminated server and a removed node. Deleting a cluster deletes its notes and those
  of its nodes.
- Notes are not encrypted. The form says not to write passwords.
