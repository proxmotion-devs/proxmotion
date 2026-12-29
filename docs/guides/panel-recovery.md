# Recovering the panel

[Türkçe](tr/panel-recovery.md)

This guide covers what to do when an upgrade fails or misbehaves, when a container or volume is lost, and when the panel has to move to a new host. Every step works while the panel's web interface is down. The decisions behind it are in [ADR 0070](../adr/0070-recovery.md). Backups themselves are described in [Panel backups](panel-backups.md).

> **Verified on disposable installs** (2026-12-22, 1.0.8 betas): rollback and restore, also with the panel down and after an interrupted run, on a native Debian 13 install and a Compose project; a move to a freshly installed native host with the keys of the old one. Not on a production host yet.

Recovery always needs the installation's two keys: `APP_KEY` and `PROXMOTION_BACKUP_KEY`. Keep a copy of both outside the server (see [Panel backups §2](panel-backups.md#2-the-two-keys)).

## 1. Rolling back an upgrade

`proxmotion rollback` returns to an earlier release with the database it had before the upgrade. **Every change made in the panel since that backup is lost**: servers created, tasks, settings. Nothing changes on Proxmox, so servers created since then are still there and show up as drift after the next sync. The command says what it will restore and asks before it changes anything (`--yes` skips the question).

Native:

```bash
sudo proxmotion rollback              # back to the newest older release kept under /opt/proxmotion/releases
sudo proxmotion rollback --to 1.0.6   # a specific kept release
```

Compose, from the project directory (Compose keeps no older releases, so `--to` is required):

```bash
proxmotion rollback --compose --to 1.0.6
```

On a Compose host without the installed `proxmotion` command, run the installer of the current release the same way: `bash install.sh rollback --compose --to 1.0.6`.

The command:

1. takes the upgrade lock and finds the backup of the target's database. The first choice is the newest `pre_update` panel backup that `proxmotion:upgrade` took before migrating (its manifest records the schema it holds, `schema_version`). On a native host without one it falls back to the `mariadb-dump` the native upgrade took, `/opt/proxmotion/backups/before-<target>-to-*.sql`. Without either it stops and changes nothing. A panel backup older than the last upgrade from the target is not used: it would lose what was changed between the two;
2. puts the panel into maintenance mode (native) or stops its containers (Compose);
3. switches the code: `current` points at the kept release and its nginx, PHP-FPM and systemd templates are written (native), or `PROXMOTION_VERSION` in `.env` names the target and its images are pulled (Compose);
4. restores the database with the target's own code (`panel-backups:restore`), or loads the dump into a recreated `proxmotion` database with its grants;
5. starts the services, checks `/up` and opens the panel again.

If one of these steps fails after the code was switched, the panel stays closed and the target version is already the installed one. Fix the cause the error names and run the same command again: it finishes the rollback with the same backup (`/opt/proxmotion/rollback.pending`, or `.proxmotion-rollback.pending` in the Compose project). `--keep-database` still applies when you add it. A finished upgrade forgets the record, and so does the next rollback when you opened the panel yourself in the meantime (`artisan up`, or `docker compose up -d`): restoring that backup would delete what was changed since.

Migrations are never rolled back with `migrate:rollback`: many of them cannot bring dropped data back, and restoring the backup is exact.

`--keep-database` switches only the code and keeps the database as it is. Use it only after an upgrade that ran no migrations; the upgrade history on *Updates* shows how many each upgrade ran.

## 2. Restoring a backup from the host

`proxmotion restore` restores a panel backup while the panel is down, for example on a new host or after a lost volume:

```bash
sudo proxmotion restore /root/proxmotion-20270110T023000Z-<uuid>.pmxbackup
proxmotion restore --compose ./proxmotion-20270110T023000Z-<uuid>.pmxbackup
```

Natively the archive is copied into the backup directory (`storage/app/private/panel-backups`) as the panel's user. On Compose it is mounted read-only into a one-off `migrate` container. The restore itself is `panel-backups:restore` ([Panel backups §6](panel-backups.md#6-restoring)): it refuses an archive whose database schema differs from the installed version and names the version to install first.

## 3. Situations

| Situation | What to do |
| --- | --- |
| An upgrade failed and the panel stays in maintenance mode | Read the error the upgrade printed. Fix the cause and run `proxmotion upgrade` again: it resumes the pending target. If it keeps failing, run `proxmotion rollback`. |
| The upgrade was cut off (power loss, a killed session) | Run `proxmotion upgrade` again: it does not wait for the run that was cut off, and keeps the backup that run took. A migration that stopped half way can fail with *already exists*. Then run `proxmotion rollback`, which restores that backup, and upgrade again. |
| A rollback from 1.1.0-rc.1 or older stops with *The archive does not match its manifest* | The backup holds uploaded system icons the older release does not know, left by an earlier rollback. Restore the `pre_update` backup before it with `sudo proxmotion restore <archive>` (what changed since then is lost), then run `sudo proxmotion upgrade`. Upgrades to 1.1.0-rc.2 or newer leave such icons out. |
| An upgrade finished but the new version misbehaves | `proxmotion rollback`. Changes since the upgrade are lost. |
| A Compose container is lost or broken | `docker compose up -d`. Containers hold no state. |
| The Compose `storage` volume is lost | Local backups, uploaded branding and theme packages are gone. Fetch the newest remote copy with `docker compose run --rm migrate php artisan panel-backups:fetch s3 <file>` (or `sftp`) and restore it. Without a remote copy, upload branding and theme packages again. |
| The Compose `mariadb` volume is lost | `docker compose up -d` creates an empty database. Restore the newest local backup with `proxmotion restore --compose`. |
| The native host is lost, or the panel moves to a new host | Install the archive's version on the new host (`install.sh --version X.Y.Z`), put `APP_KEY` and `PROXMOTION_BACKUP_KEY` back into `/opt/proxmotion/shared/.env`, copy the archive over and run `sudo proxmotion restore <archive>`, then upgrade as usual. |
| `APP_KEY` is lost | The data restores (`--allow-different-app-key`), but encrypted columns cannot be read: enter the cluster tokens, DNS provider credentials and webhook secrets again. Stored root passwords and app outputs are gone. Nothing regenerates or guesses a key. |
| `PROXMOTION_BACKUP_KEY` is lost | Existing archives cannot be opened. Set a new key (`php artisan panel-backups:key`) and take a new backup at once. |
| The panel answers *This panel cannot be opened from your address* | Your address is not on *Panel settings → Security → Panel access*. On the host, run `cd /opt/proxmotion/current/panel && sudo -u proxmotion php artisan panel:networks --allow=<your address>` (Compose: `docker compose exec web php artisan panel:networks --allow=<your address>`), or `--clear` to open the panel to everyone. When the address in the message is your proxy's, set `TRUSTED_PROXIES`. |
