# Panel backups

Proxmotion can back up its own state: the database, the branding images, the uploaded icons of operating systems and the uploaded theme packages ([ADR 0068](../adr/0068-panel-backups.md)). These backups are separate from the server backups that vzdump writes on Proxmox ([ADR 0051](../adr/0051-snapshots-and-backups.md)). A panel backup holds no VM disk.

*Türkçe: [tr/panel-backups.md](tr/panel-backups.md)*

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

Set these on *Panel settings → Backups*:

- **Schedule:** only by hand, every day, every Monday, or on the 1st of every month, at the time you choose. The time is in the panel's time zone. The scheduler checks every ten minutes, so a backup starts within ten minutes of that time.
- **Scheduled backups kept:** older scheduled backups are deleted, locally and on the remote targets. Manual backups stay until you delete them. The newest three pre-update and the newest three pre-restore backups are kept.
- **Remote copies:** S3-compatible storage, SFTP, [Windows or NAS shares](backup-exports.md#windows-and-nas-shares) and [Google Drive](backup-exports.md#connect-google-drive). Every backup is kept locally first. Ticked targets then receive a copy. A target that is not set up yet cannot be ticked.

An Owner sets up each target with *Set it up* next to it, after confirming their password. *Test the target* writes a small file there, reads it back and deletes it. Passwords and keys are stored encrypted and never shown again. When the server or account changes, they have to be typed again.

After a disaster, the panel you restore on knows none of this. Keep the values with your copy of `APP_KEY` and the backup key. `panel-backups:fetch` takes them from `.env`:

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

The SFTP host fingerprint is required, so a copy never goes to a server that only claims to be yours. Give the panel credentials that may write to one bucket or directory only. The SFTP folder has to exist already. The archives are already encrypted, but the remote copy is what you fall back on when the panel's server is lost.

### 3.1 Email copies

Configure direct SMTP or sendmail and check delivery with *Send a test email* in the notification settings. The log mailer sends nothing. The panel also skips composite mailers because a fallback can write the entire message to a log.

Under *Panel settings → Backups*, enter one trusted **Backup recipient**. Leave it empty to turn delivery off. Changing the address or limit requires `settings.manage`, `panel_backups.manage` and recent password confirmation. The activity log keeps both addresses. A change cancels mail still queued for the old address. Check this setting again after a restore, which restores the saved address too.

The queue sends the encrypted `.pmxbackup` after successful verification of manual and scheduled backups, including those created from the CLI. Pre-update and pre-restore copies are excluded. Without a valid `PROXMOTION_BACKUP_KEY` nothing is sent. Keep both keys from §2 separate from the mailbox. Anyone with the attachment and the backup key can read the database.

Choose **Maximum archive size (MiB)** from 1 to 50 (default 15). Allow about a third more for base64 and room for message headers. Larger archives get one notice without an attachment. A provider can still reject a message. On *Panel backups*, check the result and choose **Send again by email** after fixing delivery or raising the limit. This requires `panel_backups.manage`, recent confirmation and the local verified file. A mail failure leaves the backup intact. The next successful delivery closes the error in *Errors*.

To restore, save the attachment, compare its byte count and SHA-256 with the email, then follow §6 using the file path. Deleting the panel copy never deletes a mailbox copy.

## 4. Commands

All commands run inside `panel/`. Natively, that is `sudo -u proxmotion php /opt/proxmotion/current/panel/artisan …`. With Docker Compose, use `docker compose run --rm migrate php artisan …`.

```bash
php artisan panel-backups:create          # back up now
php artisan panel-backups:list            # the newest backups with kind, size and status
php artisan panel-backups:verify <uuid>   # decrypt and check every entry against the manifest
php artisan panel-backups:test <uuid>     # restore into a temporary database and compare row counts
php artisan panel-backups:fetch s3 <file> # copy an archive from a remote target into the backup directory
php artisan panel-backups:restore <uuid|file|path>
```

`panel-backups:test` leaves the live database alone. Run it now and then, so you know that a backup really restores. It uses a temporary SQLite database. A native install set up before 1.0.8-beta.5 gets the PHP extension for it (`php8.4-sqlite3`) with its next upgrade.

## 5. The Panel backups page

*Admin → Panel backups* lists every backup with its kind, status, content, remote copies and the results of its checks, and shows the last attempt, the last success, the last check and restore test and when the next scheduled backup runs. Three permissions decide what an administrator may do there:

- **View panel backups** (`panel_backups.view`): the page itself.
- **Take, check, download and delete panel backups** (`panel_backups.manage`): *Back up now*, *Check*, *Test restore*, *Download* and *Delete*. These run in the queue; the page refreshes while one runs. A backup taken here or by the schedule is checked right after it was taken. A download asks for the password again and gives a link that works for five minutes and only for the administrator who asked for it; it is audited as `panel.backup_downloaded`. Deleting a backup deletes its archive here and on every remote target.
- **Restore panel backups** (`panel_backups.restore`): *Restore* asks for the password, shows what the backup holds (version, tables and rows, files) and whether its schema and `APP_KEY` match the panel, and runs only after the panel's name is typed again. The restore then runs in the queue as described below; the page shows its steps and its result.

A failed scheduled or pre-update backup sends the *A scheduled or pre-update panel backup failed* email (under *Settings → Notifications*) and shows on the dashboard until a later backup succeeds.

## 6. Restoring

A restore replaces every record of the panel and the branding, icon and theme files with the backup. Changes made since the backup was taken are lost. It does not change anything on Proxmox: servers created since then still exist there and show up as drift after the next sync.

```bash
php artisan panel-backups:restore proxmotion-20270110T023000Z-<uuid>.pmxbackup
```

The command:

1. checks the archive and refuses a backup whose migrations differ from the code's (it names the version to install) or that was taken with another `APP_KEY` (unless you pass `--allow-different-app-key`, which leaves encrypted values unreadable);
2. backs up the current state as `pre_restore` (skip with `--no-safety-backup`, e.g. when the database is broken);
3. puts the panel into maintenance mode;
4. replaces the rows. If the database itself is on another schema, e.g. after a failed upgrade, it is emptied and rebuilt with the code's migrations first (see [ADR 0070](../adr/0070-recovery.md));
5. restores the files and ends every task, bulk operation and order that was waiting or running when the backup was taken, so that nothing (a reinstall, for example) runs a second time. Servers that were being created, reinstalled or deleted then show an error: check them before you try again;
6. signals the workers to restart and opens the panel again.

The history of backups and upgrades survives the restore. The restore is audited as `panel.backup_restored`.

The command works while the panel is down, so you can use it after a failed upgrade. To restore on a new host or roll back an upgrade, see [Recovering the panel](panel-recovery.md).

## 7. Upgrades

`proxmotion:upgrade` takes a `pre_update` backup before it runs pending migrations. A failed backup keeps the panel in maintenance mode and stops the upgrade. Without a backup key it only warns. `--skip-backup` skips the backup, for example when you have just taken one.
