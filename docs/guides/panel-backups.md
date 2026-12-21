# Panel backups

Proxmotion can back up its own state: the database, the branding images and the uploaded theme packages ([ADR 0068](../adr/0068-panel-backups.md)). These backups are separate from the server backups that vzdump writes on Proxmox ([ADR 0051](../adr/0051-snapshots-and-backups.md)). A panel backup holds no VM disk.

*Türkçe: [tr/panel-backups.md](tr/panel-backups.md)*

> Tested so far with the test suite only: SQLite, a faked S3 disk and no real SFTP server. It has not run against MariaDB on a real installation yet.

## 1. What a backup holds

Each backup is one file, `proxmotion-<UTC time>-<uuid>.pmxbackup`, in the backup directory. The default is `storage/app/private/panel-backups`: under `/opt/proxmotion/shared/storage` on a native install, and on the `storage` volume with Docker Compose.

- **The database:** every table as JSON lines, in primary-key order, read in one transaction. Sessions, cache, queued jobs and the migrations table are left out. A restore never needs the same database server or version.
- **Branding images** and **theme packages**.
- **A manifest** listing the panel version, the database driver, the migrations that had run, the row count and SHA-256 of every file, and a fingerprint of `APP_KEY`. The fingerprint never reveals the key.

The archive is encrypted with AES-256-GCM in 1 MiB chunks. A changed, truncated or reordered chunk makes the backup fail its check. `.env` is **not** in the backup: it holds the keys and passwords of the installation, and you keep it yourself (see §2).

Kinds: `manual` (started by an administrator or the CLI), `scheduled`, `pre_update` (taken by `proxmotion:upgrade`) and `pre_restore` (the state replaced by a restore).

## 2. The two keys

Two keys decide whether a backup can be restored. **Keep both outside the panel's server**, e.g. in your password manager:

| Key | What it is for | Without it |
|---|---|---|
| `PROXMOTION_BACKUP_KEY` | Encrypts and decrypts the archives | No backup can be opened at all |
| `APP_KEY` | Encrypts values inside the database: Proxmox token secrets, root passwords, app outputs, webhook secrets | The restored database's encrypted values cannot be read |

The installers write a random `PROXMOTION_BACKUP_KEY` on the first install. For an older installation, or with Docker Compose, add an empty `PROXMOTION_BACKUP_KEY=` line to `.env` and run:

```bash
php artisan panel-backups:key
```

It fills only an empty line and never prints a key. With Docker Compose, generate it instead with `openssl rand -base64 32`, put `base64:` in front, and add it to `.env`. Restart the containers afterwards.

A backup always uses the backup key of the time it was taken. If you change the key, keep the old one for as long as you keep backups made with it.

## 3. Schedules, retention and remote copies

Set these on *Panel settings → Panel backups*:

- **Schedule:** only by hand, every day, every Monday, or on the 1st of every month, at the time you choose. The time is in the panel's time zone. The scheduler checks every ten minutes, so a backup starts within ten minutes of that time.
- **Scheduled backups kept:** older scheduled backups are deleted, locally and on the remote targets. Manual backups stay until you delete them. The newest three pre-update and the newest three pre-restore backups are kept.
- **Remote copies:** S3-compatible storage and SFTP. Every backup is kept locally first. Ticked targets then receive a copy. A target whose settings are missing from `.env` cannot be ticked.

Remote targets are configured in `.env` only:

```dotenv
PROXMOTION_BACKUP_S3_ENDPOINT=https://s3.example.com
PROXMOTION_BACKUP_S3_REGION=us-east-1
PROXMOTION_BACKUP_S3_BUCKET=panel-backups
PROXMOTION_BACKUP_S3_PREFIX=proxmotion
PROXMOTION_BACKUP_S3_KEY=
PROXMOTION_BACKUP_S3_SECRET=

PROXMOTION_BACKUP_SFTP_HOST=backup.example.com
PROXMOTION_BACKUP_SFTP_USERNAME=
PROXMOTION_BACKUP_SFTP_PRIVATE_KEY=/opt/proxmotion/shared/backup-key
PROXMOTION_BACKUP_SFTP_ROOT=proxmotion
PROXMOTION_BACKUP_SFTP_HOST_FINGERPRINT=
```

The SFTP host fingerprint is required, so a copy never goes to a server that only claims to be yours. Give the panel credentials that may write to one bucket or directory only. The archives are already encrypted, but the remote copy is what you fall back on when the panel's server is lost.

## 4. Commands

All commands run inside `panel/`. Natively, that is `sudo -u proxmotion php /opt/proxmotion/current/artisan …`. With Docker Compose, use `docker compose run --rm migrate php artisan …`.

```bash
php artisan panel-backups:create          # back up now
php artisan panel-backups:list            # the newest backups with kind, size and status
php artisan panel-backups:verify <uuid>   # decrypt and check every entry against the manifest
php artisan panel-backups:test <uuid>     # restore into a temporary database and compare row counts
php artisan panel-backups:fetch s3 <file> # copy an archive from a remote target into the backup directory
php artisan panel-backups:restore <uuid|file|path>
```

`panel-backups:test` leaves the live database alone. Run it now and then, so you know that a backup really restores.

## 5. Restoring

A restore replaces every record of the panel and the branding and theme files with the backup. Changes made since the backup was taken are lost. It does not change anything on Proxmox: servers created since then still exist there and show up as drift after the next sync.

```bash
php artisan panel-backups:restore proxmotion-20270110T023000Z-<uuid>.pmxbackup
```

The command:

1. checks the archive and refuses a backup whose migrations differ from the code's (it names the version to install) or that was taken with another `APP_KEY` (unless you pass `--allow-different-app-key`, which leaves encrypted values unreadable);
2. backs up the current state as `pre_restore` (skip with `--no-safety-backup`, e.g. when the database is broken);
3. puts the panel into maintenance mode;
4. replaces the rows. If the database itself is on another schema, e.g. after a failed upgrade, it is emptied and rebuilt with the code's migrations first (see [ADR 0070](../adr/0070-recovery.md));
5. restores the files, signals the workers to restart and opens the panel again.

The history of backups and upgrades survives the restore. The restore is audited as `panel.backup_restored`.

The command works while the panel is down, so you can use it after a failed upgrade. To restore on a new host, see [ADR 0070](../adr/0070-recovery.md).

## 6. Upgrades

`proxmotion:upgrade` takes a `pre_update` backup before it runs pending migrations. A failed backup keeps the panel in maintenance mode and stops the upgrade. Without a backup key it only warns. `--skip-backup` skips the backup, for example when you have just taken one.
