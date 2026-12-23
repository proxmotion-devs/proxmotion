# 82. Notifications to Telegram and Discord

- **Status:** Accepted (built 2026-12-23)
- **Date:** 2026-12-23
- **Extends:** ADR 0044 (email notifications), ADR 0081 (connections)

## Context

Administrators get the panel's notifications by email only. The maintainers asked
for a way to send the panel's events and its log to Telegram and to a Discord
webhook, where a team reads them together.

## Decision

1. **One Telegram chat and one Discord channel per installation**, set up on
   *Panel settings → Notifications* as connections (ADR 0081): Owners only, after
   confirming their password, encrypted as a whole. The bot token and the whole
   webhook address are secrets: never shown again, never in the audit log. They
   have no `.env` variables.
2. **Each chat has its own events**, language and activity log setting. It does
   not depend on the email switch. The events and their texts are those of
   ADR 0044, sent from the same place with the same throttling.
3. **Nobody's permissions or scope apply**, like for the further mail recipients:
   everyone in the chat reads everything sent there. That is why only Owners
   connect one.
4. **The activity log** is off by default. `chats:activity` collects new entries
   once a minute into one message per chat: time, action, record, actor and a
   result other than success, at most 15 entries and a count of the rest. The
   details, IP addresses and browsers of an entry are never sent. *Sign-ins,
   access, settings and the panel itself* leaves out the daily work on servers.
5. **Fixed hosts.** Only `api.telegram.org` and Discord's own hosts are called,
   without redirects, through `OutboundTarget`.
6. **Text stays text.** Errors come from guests and Proxmox. Telegram gets no
   parse mode; for Discord Markdown is escaped and mentions are turned off.
7. **Errors never name the address that was called**, as it holds the secret
   (`ChatNotSent`). A message is tried again after up to four failures. When the
   service says it got too many, it waits as long as it is told, which is no
   failure, for at most two hours. A final failure opens `chat_delivery_failed` in the error
   center, which the next message or test resolves. It notifies nobody, or a
   broken chat would report itself for ever.

## Consequences

- Names of servers and administrators, and errors, leave the panel for
  Telegram and Discord. The guide says so.
- Two chats of the same kind, other services and a delivery history are not
  built. An entry of the activity log whose transaction takes longer than ten
  seconds can be missed.
