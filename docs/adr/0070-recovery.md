# 70. Recovery for Docker and native installations

- **Status:** Accepted
- **Date:** 2026-12-21

## Context

[ADR 0068](0068-panel-backups.md) gives the panel encrypted backups and
a CLI restore. [ADR 0069](0069-update-center.md) keeps upgrades on the
host. Operators still need defined steps for these cases, which the
[1.1.0 roadmap](https://github.com/proxmotion-devs/proxmotion/issues/209)
(Beta 9) lists:

- an upgrade that failed or misbehaves after it finished;
- a lost container or Docker volume;
- a panel to rebuild on a new host.

The steps must work while Laravel is broken. Each is documented in a
guide and, where it can be, scripted in the `proxmotion` host command.

Today the native installer keeps the newest releases under
`/opt/proxmotion/releases` and a `mariadb-dump` per upgrade under
`/opt/proxmotion/backups`. It has no rollback command. The Compose path
keeps neither an old image reference nor a database backup.

## Decision

### 1. Rollback: `proxmotion rollback`

`sudo proxmotion rollback [--to X.Y.Z]` (native) and
`proxmotion rollback --compose --to X.Y.Z` (Compose) return to an earlier
release with the data it last saw. Native defaults to the newest kept
release older than `current`. Compose has no kept releases, so `--to` is
required.

1. Take the upgrade lock and enter maintenance mode with the upgrade
   marker (ADR 0052).
2. Find the database to return to. The preferred source is the newest
   `pre_update` panel backup whose manifest version is the target version.
   On a native host without one, the source is the newest `mariadb-dump`
   named `before-<target>-to-*.sql`. Without either, the command stops
   with nothing changed, unless `--keep-database` is given. That option is
   for the rare upgrade without migrations.
3. Switch the code:
   - native: point `current` at `releases/<target>` and render the
     templates;
   - Compose: write `PROXMOTION_VERSION=<target>` and pull the images.
4. Restore the database with the target's own code:
   - `php artisan panel-backups:restore <uuid> --force` (natively, or with
     `docker compose run --rm migrate php artisan …`);
   - or, natively, `mariadb proxmotion < dump` after dropping and
     recreating the database with its grants.
5. Restart the services and check `/up`, then leave maintenance mode.
6. Print what was restored and what changes since the backup were lost.

A rollback discards every change made after the pre-update backup. The
command says so before it asks for confirmation (`--yes` skips the
question). Migrations are not rolled back with `migrate:rollback`. Many
`down()` methods cannot restore dropped data, and restoring the backup is
exact.

### 2. Restore: `proxmotion restore`

`proxmotion restore <archive> [--compose]` copies an archive into the
panel's backup directory and runs `panel-backups:restore` as the panel's
user (natively) or in a one-off `migrate` container (Compose). The archive
must match the installed version (ADR 0068 §7). A mismatch is refused with
the version to install first.

### 3. Documented scenarios

The guide `docs/guides/panel-recovery.md` (with a Turkish translation)
covers each case with commands:

| Situation | Recovery |
| --- | --- |
| Upgrade failed with the panel left in maintenance mode | Read the error. Fix the cause and run `proxmotion upgrade` again, which resumes the pending target. If it keeps failing, run `proxmotion rollback`. |
| Upgrade finished but the new version misbehaves | Run `proxmotion rollback`. Changes since the upgrade are lost. |
| Compose container lost or broken | `docker compose up -d`. Containers hold no state. |
| `storage` volume lost | The local backups and uploads are gone. Fetch the newest remote copy (`panel-backups:fetch`) and restore it. Without a remote copy, branding and theme packages must be uploaded again. |
| `mariadb` volume lost | `docker compose up -d` recreates an empty database. Restore the newest local backup. |
| Native host lost, or a move to a new host | Install the archive's version on the new host (`install.sh --version X`), put `APP_KEY` and `PROXMOTION_BACKUP_KEY` back into `.env`, copy the archive and run `proxmotion restore`, then upgrade as usual. |
| `APP_KEY` lost | The data restores, but encrypted columns cannot be read. Re-enter the cluster tokens, DNS provider and webhook secrets. Root passwords and app outputs are gone. Nothing regenerates or guesses a key. |
| `PROXMOTION_BACKUP_KEY` lost | Existing archives cannot be opened. Set a new key and take a new backup at once. |

### 4. Tests

The PHP side (restore compatibility, maintenance mode, a failure after the
wipe) runs in the panel's feature tests with fake disks. The `proxmotion`
script changes pass shellcheck. The host commands passed in the lab on a
disposable native install and a disposable Compose project (2026-12-22,
1.0.8 betas). That round found three faults, fixed for 1.0.8-beta.5:

- A restore emptied the database with `db:wipe`, which Laravel prohibits in
  production without an error. The old rows went into the newer schema, and
  the next upgrade had no migrations to run and took no backup. Tables are
  dropped through the schema builder now. `proxmotion rollback` lifts the
  prohibition when it runs the restore of an older release.
- A fresh installation recorded its version nowhere, so its first pre-update
  backup was filed under the new version and not found. Installations and
  every upgrade record the running version now. `proxmotion upgrade
  --compose` has older releases record theirs with `updates:check`.
- A second rollback could restore the backup of the first upgrade.
  `panel-backups:find` skips backups older than the last upgrade from the
  asked version.

## Consequences

- Rolling back always costs the changes since the pre-update backup. This
  is stated before the command runs.
- Compose rollbacks rely on the pre-update panel backup. A Compose
  installation without `PROXMOTION_BACKUP_KEY` cannot roll back with data,
  and the Update Center reports this before an upgrade.
- Recovery never needs the web interface, but it does need the
  installation's two keys.
