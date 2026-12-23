# 0077 — Internet time and the panel's time zone

Date: 2026-12-22
Status: Accepted

## Context

The panel took its time from the host. On a development host whose time service was stopped, the clock was 41 seconds ahead of the internet while the Proxmox nodes were right. Live figures looked stale, graphs ended before "now", and expiry times and two-factor codes were at risk. Containers follow the host's clock and cannot correct it.

The panel also had no time zone of its own: pages used the browser's, while the backup window and the traffic months used UTC. An administrator who entered 01:00 got 04:00 in Turkey.

## Decision

### 1. Internet time

`clock:measure` asks two or three well-known HTTPS servers for the time (the `Date` header of a `HEAD` request) and records how far the host's clock is off. Two answers within 1.5 seconds have to agree; one server that is wrong or lies changes nothing. HTTPS passes the firewalls the panel's other requests pass, and the certificate says who answered. NTP would be more exact but is often blocked, unauthenticated, and nothing in the panel needs less than half a second. The answers carry no data of the installation; the user agent is `Proxmotion`.

Each host measures its own clock: the note is a file in `storage/framework`, which the containers of one host share. The scheduler measures every five minutes, and within a minute after the clock changed. A failed measurement is not an error of the panel and is tried again after five minutes.

### 2. Correction

A difference of at least two seconds is added to every `now()` of the panel through Carbon's test clock. That hook is documented for tests; it is used because it is the only place that `now()`, `Carbon::now()` and Laravel's own expiry times (queues, cache, sessions, signed links) all read. `time()` and `microtime()` stay the host's and are only used to measure how long something took. Two-factor codes are checked against the corrected time. The expiry of cookies is put back on the host's clock before a response leaves (`HostTimeCookies`), because Symfony counts `Max-Age` from `time()`.

The note also holds the host's steady clock. Once both clocks no longer moved on by the same time (the clock was set, or the machine slept) the correction ends at once, so a repaired clock is never corrected twice. Without internet the last measurement counts for at most a day.

*System health* shows the difference and how to turn on time synchronization. The panel never sets the host's clock.

Pages carry the time they were written at. The browser compares it with when the answer arrived, so ages and gaps are right on a computer with a wrong clock (`serverNow()`). Pages from the browser's cache are not compared, and the difference is dropped once the computer's clock is set. The console proxy gets the seconds a session has left instead of only its end.

*Panel settings → General → Time and updates* switches this off or names other servers (ADR 0081). `PROXMOTION_INTERNET_TIME` and `PROXMOTION_TIME_SOURCES` give the values until then.

### 3. Time zone

*Panel settings → General → Time zone* (`PROXMOTION_TIMEZONE`, default `Europe/Istanbul`, the maintainers' decision) is the zone every date is shown in, whatever the browser says. The backup window, the schedule of the panel's own backups, the traffic months, the monthly report and the dates of the activity log's filter follow it.

The database keeps UTC (`app.timezone`), which must never change: stored times would mean something else. A local time is converted with `->utc()` before it goes into a query. Hourly and daily rollups stay on UTC borders, or a changed zone would mix two kinds of days.

A new zone moves the start of the next traffic month and the backup window; nothing that was counted is lost.

## Consequences

- After the upgrade, a backup window entered as UTC runs at the same hours of the panel's time zone.
- Daily bars of the usage graphs start at midnight UTC (03:00 in Turkey).
