# 92. Details of the task history

- **Status:** Accepted (built 2026-12-24)
- **Date:** 2026-12-24
- **Extends:** ADR 0032 (staged tasks)

## Context

The task list of a server showed the kind, the steps and the time of a task. It did not say who started it,
where the server was then or what the task changed.

## Decision

1. `tasks.details` (JSON) keeps names and values **of the task's time**: who started it, the server's
   hostname, location, cluster, node, storage and VMID, facts of the operation (OS template, backup,
   snapshot, move target), and every resource, address or place that differs once the task has ended.
2. It is built from named columns only (`TaskDetails`), never from the task's inputs as a whole, so a
   password, key or script input cannot end up in it.
3. The comparison also runs for failed and cancelled tasks: some values may already have changed.
   A failure while writing the details never fails the task.
4. The server page shows the last 25 tasks with who started them, how long they took and what changed.

## Consequences

- Older tasks have no details. The billing API's task is unchanged.
