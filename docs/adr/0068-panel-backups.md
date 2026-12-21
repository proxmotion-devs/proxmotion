# 68. Panel backups, schedules and restores

- **Status:** Accepted
- **Date:** 2026-12-21

## Context

Proxmotion backs up customer VMs ([ADR 0051](0051-snapshots-and-backups.md)),
but not itself. The panel database is the source of truth
(AGENTS.md §3.3 rule 6): it holds every server, address, task, token,
recipe version and audit entry. Losing it orphans every VM.

The native upgrader (ADR 0055) takes a `mariadb-dump` before an upgrade. The
Compose upgrader (ADR 0054) takes none. Neither covers uploaded branding
(ADR 0053), installed theme packages (ADR 0060), scheduled copies, remote
copies or a tested restore.

The [1.1.0 roadmap](https://github.com/proxmotion-devs/proxmotion/issues/209)
(Beta 4 and Beta 5) asks for the following.

- Manual and scheduled backups, separate from VM backups.
- Encryption, integrity checks, retention, and local and remote targets.
- History of each attempt.
- A restore with a preview, a confirmation and an audit entry.
- A way to restore while the panel is down.
- Key material kept apart from the backups and never regenerated silently.

## Decision

### 1. What a backup holds

A panel backup is one file, `proxmotion-<created>-<uuid>.pmxbackup`. It is
an encrypted zip with the following entries.

| Entry | Content |
| --- | --- |
| `manifest.json` | Format version, panel version, the database driver it was read from, the ran migrations, a fingerprint of `APP_KEY` and the kind (`manual`, `scheduled` or `pre_update`). It also lists every table with its row count and every entry with its size and SHA-256. |
| `database/<table>.jsonl` | One JSON object per row. A value that is not valid UTF-8 is stored as `{"$b64": "…"}`. |
| `files/branding/…` | The uploaded logos and favicon on the `local` disk (ADR 0053). |
| `files/themes/…` | Installed theme packages under `storage/app/private/themes` (ADR 0060). |

Settings saved on *Panel settings* live in the `settings` table, so the
database covers them. `.env` is **not** included. It holds the secrets that
open everything else, which must not travel with the data they protect.

The following tables are left out. Each describes the running installation,
not its data.

- `panel_backups`, the history of this installation's own backups.
- `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches` and `failed_jobs`.

The database is exported through the query builder, one table at a time,
in primary key order. Rows are read in chunks of 500. The export runs in one
read transaction where the driver supports it. Two reasons decide against
`mysqldump`:

- The Docker images carry no database client binaries.
- A logical export restores onto any driver the panel supports. A SQLite
  development panel can be restored onto MariaDB, and the other way round.

Large BLOB-heavy databases are not expected (ADR 0021 caps app logs at
1 MiB each and prunes them).

### 2. Encryption and verification

Archives are encrypted with a key of their own, `PROXMOTION_BACKUP_KEY`
(`base64:` plus 32 random bytes) in `.env`. They are not encrypted with
`APP_KEY`. If an archive leaks from a remote target, the attacker still
needs the backup key. `proxmotion:install` fills an empty
`PROXMOTION_BACKUP_KEY=` line exactly as it fills `APP_KEY=`. It never
replaces an existing key, and no command prints a key. Without a backup key,
backups are refused and the page says how to add one.

The file format is a STREAM construction over AES-256-GCM, from OpenSSL,
which the panel already requires:

```
"PMXBAK1\n" | file id (16 random bytes)
chunk*:      final flag (1) | length (4, big-endian) | ciphertext | tag (16)
```

- Each file gets its own key, derived with
  `HKDF-SHA256(backup key, salt = file id, info = "proxmotion panel backup v1")`.
- Each chunk holds at most 1 MiB of plaintext.
- The nonce is 4 zero bytes followed by the 8-byte chunk counter.
- The associated data is the header, the counter and the final flag.

Reordered, dropped, truncated or altered chunks therefore fail to decrypt.
A file whose last chunk is not marked final is refused.

*Verify* decrypts the whole file to a temporary file. It checks the GCM
tags and the final chunk, then checks every zip entry against the
manifest's sizes and SHA-256 sums. The SHA-256 of the encrypted file is
recorded too, so a remote copy can be compared without decrypting it.

`APP_KEY` itself is never stored. The manifest keeps
`HMAC-SHA256(APP_KEY, "proxmotion backup app-key fingerprint")`, which
reveals nothing about the key. A restore compares it with the running
`APP_KEY`. When they differ, encrypted columns (cluster tokens, root
passwords, app outputs) cannot be read after the restore. The preview says
so, and a restore needs an explicit `--allow-different-app-key`. The panel
never generates a replacement key.

The administrator must keep both `APP_KEY` and `PROXMOTION_BACKUP_KEY`
outside the panel, for example in a password manager. The guide
`docs/guides/panel-backups.md` explains how, and the backups page repeats
it.

### 3. Where backups go

The local copy is always written, under `storage/app/private/panel-backups`
(mode 0700, files 0600). It is not reachable over HTTP except through the
authorized download (§6).

Optional remote targets are configured in `.env` only, because they are
secrets shared with other services (AGENTS.md §6):

- **S3-compatible** storage (`PROXMOTION_BACKUP_S3_*`: endpoint, region,
  bucket, prefix, key, secret, path style). It uses
  `league/flysystem-aws-s3-v3`.
- **SFTP** (`PROXMOTION_BACKUP_SFTP_*`: host, port, user, password or
  private key, root path). A host key fingerprint is required, so a backup
  is never sent to an unverified host. It uses `league/flysystem-sftp-v3`.

*Panel settings → Panel backups* chooses which configured targets receive
copies. Each target has a *Test* action that writes, reads back and
deletes a small file. One failed target marks the copy failed, but not the
backup. The local copy stays, and the failure is shown and mailed.

### 4. Schedules and retention

*Panel settings → Panel backups* holds the following.

- `panel_backup_schedule`: `none`, `daily`, `weekly` or `monthly`.
  Weekly backups run on Mondays and monthly ones on the 1st.
- `panel_backup_time`: `HH:MM` in the panel's time zone.
- `panel_backup_keep`: the number of scheduled backups to keep, default 7.
- The remote targets to use.

`panel-backups:schedule` runs every ten minutes. It creates a backup when
one is due and none was taken for that slot. It holds a cache lock, so two
schedulers never start two backups.

Retention deletes the oldest **scheduled** backups beyond
`panel_backup_keep`, locally and on every target. Manual backups stay until
an administrator deletes them. The newest three pre-update backups are
kept.

### 5. History

The table `panel_backups` records each attempt with the following:

- uuid and kind;
- status: `running`, `succeeded` or `failed`;
- file name, encrypted size and SHA-256;
- manifest summary: version, tables and rows;
- started and finished times, and the error;
- the actor: user, or `null` for schedules and upgrades;
- per-target copy results.

These moments are tracked separately and shown separately, as the roadmap
asks:

- the last attempt;
- the last success;
- the last integrity check (`verified_at`, with its result);
- the last successful restore test (`restore_tested_at`, with its result).

A failed scheduled or pre-update backup emails administrators who chose
the new event `panel_backup_failed` (ADR 0044). The dashboard's attention
list shows it until the next success. Archives are never attached to failure
notification mail. Proposed opt-in archive delivery is described in §9.

### 6. Administration

A new admin page, *Panel backups*, mapped in `RoutePermissions` (ADR 0067),
offers these actions:

| Action | Permission |
| --- | --- |
| List backups, view their history and preview their content | `panel_backups.view` |
| Back up now, verify, run a restore test, delete | `panel_backups.manage` |
| Download | `panel_backups.manage` |
| Restore | `panel_backups.restore` |

- **Download.** Gives a temporary signed URL, valid for five minutes, which
  also needs the same session. Every download is audited.
- **Restore test.** Restores the archive into a temporary SQLite database.
  It migrates the same migration set, inserts every row and compares the
  row counts. The live database is never touched.
- **Restore.** Shows the preview first: version, created time, tables and
  rows, files, `APP_KEY` match and migration compatibility. It then needs
  the password confirmation and the panel's name typed again
  (`TypedConfirmDialog`). It is audited before it starts and again after it
  ends. The second entry is written after the data has been replaced, so it
  survives the restore.

All long operations run in the queue as `RunPanelBackup`,
`VerifyPanelBackup`, `TestPanelBackupRestore` and `RestorePanelBackup`.

### 7. How a restore works

1. Decrypt and verify the archive (§2).
2. Check compatibility. The migration files of the running code must be
   exactly the archive's ran migrations. A mismatch is refused with the
   version to install first. A newer schema is reached afterwards by
   upgrading as usual.
3. Take a `pre_restore` backup of the current state when it can. This is a
   recovery point, and retention keeps it like a pre-update backup.
4. Enter maintenance mode, with the upgrade marker of ADR 0052.
5. Wipe the database (`db:wipe`) and run the migrations.
6. Insert the rows with foreign key checks off. Then restore `files/`,
   replacing the branding and theme directories.
7. Clear the caches, signal `queue:restart` and leave maintenance mode,
   unless the administrator's own maintenance mode was active.

A restore that fails after step 5 leaves the panel in maintenance mode and
names the `pre_restore` backup to restore instead.

The CLI provides the same steps for a panel that cannot serve pages:

```
php artisan panel-backups:create [--kind=manual]
php artisan panel-backups:list
php artisan panel-backups:verify <file|uuid>
php artisan panel-backups:test <file|uuid>
php artisan panel-backups:restore <file|uuid> [--force] [--allow-different-app-key]
php artisan panel-backups:fetch <target> <name>   # copy a remote archive into the local directory
```

`panel-backups:restore` asks for confirmation unless `--force` is given. It
reads archives from the local directory, or from any path given, so an
archive copied onto a fresh host can be restored.

### 8. Pre-update backups

`proxmotion:upgrade` takes a `pre_update` backup after entering
maintenance mode and before migrating, whenever migrations are pending.

- If it fails, the upgrade stops and the panel stays down, as with any
  failed upgrade step. `--skip-backup` lets an operator continue knowingly.
- Without `PROXMOTION_BACKUP_KEY` it warns and continues, so existing
  installations keep upgrading. The Update Center ([ADR 0069](0069-update-center.md))
  reports the missing key as a failed pre-flight check.

The archive holds the old schema's ran migrations, so it restores with the
previous release's code ([ADR 0070](0070-recovery.md)).

### 9. Email delivery (Proposed, 1.0.8)

This extension is proposed under [master roadmap #209](https://github.com/proxmotion-devs/proxmotion/issues/209).
It adds an opt-in delivery target, separate from the failure alerts of
[ADR 0044](0044-admin-email-notifications.md). Existing targets, schedules,
encryption, verification, restore compatibility and retention remain as
decided above. Customer VM backups and their downloads are separate
([ADR 0074](0074-customer-backups.md)).

*Panel settings → Panel backups* offers email delivery for successful
manual and scheduled backups, with pre-update backups a separate opt-in.
Only unrestricted administrators with `panel_backups.manage` and fresh
password confirmation may change delivery or send an archive manually
([ADR 0067](0067-roles-resource-scopes-and-audit-trail.md)). Settings changes
require the corresponding settings permission too. Default is off.

Recipients are selected active administrators with verified addresses,
unrestricted scope and `panel_backups.manage`, rechecked at send time.
These are not the general extra notification addresses of ADR 0044. A
team mailbox must be represented by an authorized staff account; arbitrary
customer or typed recipient addresses are not accepted. A backup contains
the whole panel, so a scoped administrator cannot receive it. Each
recipient gets an individual message in their language.

Send only the already encrypted `.pmxbackup` archive after a successful
integrity check. Never attach a decrypted zip, include `APP_KEY` or
`PROXMOTION_BACKUP_KEY`, or send keys in another message through this flow.
The recipient keeps the keys separately as §2 requires. Email headers,
subject and filename contain no manifest contents or customer details.

Use a default maximum **encoded attachment size of 10 MiB**, configurable
downwards in Panel settings and capped by the deployment's mail limit.
Account for base64 and MIME overhead before queueing. For larger archives,
send a signed download link valid for 24 hours instead. This is a separate
email grant, not the five-minute session link of §6: bind it to backup and
recipient, require a signed-in session for that same authorized account,
and check current permissions, expiry and archive availability on opening.
Store only a hashed single-use nonce and consume it atomically when the
download begins. Mail scanners cannot redeem it with an unauthenticated
GET; an authenticated, CSRF-protected confirmation starts the download.
No storage credential or reusable public-object URL reaches the recipient.

Queue one delivery per backup/recipient with an idempotent delivery id,
bounded retries and status recorded separately from backup success. SMTP
can accept a message before a connection fails, so duplicate mail is still
possible; retries never create another archive. An explicit provider
size rejection retries with a link, not another large attachment. Pin the
local archive until delivery and any grant expire (at most 24 hours), then
apply normal retention. Deletion/revocation invalidates outstanding grants;
attachment copies already delivered cannot be recalled. Failed email does
not fail or remove the local backup or another target's copy.

Audit settings changes, request, attachment/link delivery result, grant
issuance, redemption, expiry/revocation and failures, using backup,
recipient and delivery ids, size and mode. Never audit bearer links, nonce,
keys or archive contents. The signed URL is excluded from access and mail
diagnostic logs. Delivery errors feed [ADR 0073](0073-error-center.md)
without recursive email alerts. A link requires a working panel; operators
still need local or remote copies for [ADR 0070](0070-recovery.md) recovery.

Implementation needs mail-size boundary tests, fake mail delivery, revoked
recipient/expired/replayed/wrong-session grants, retention pinning and
redaction tests. This amendment does not claim real SMTP delivery verified.

## Consequences

- Every installation needs one more secret. Losing it makes its backups
  useless, and losing `APP_KEY` makes encrypted columns useless. The guide,
  the install output and the page all say this.
- Exporting through PHP is slower than `mysqldump` on very large
  databases. It is portable and works in every image. The native
  installer's `mariadb-dump` before upgrades stays as a second net.
- A restore needs the matching code version. That is explicit, and it is
  what makes rollbacks safe.
- Two dependencies are added: `league/flysystem-aws-s3-v3` (Apache-2.0,
  through `aws/aws-sdk-php`) and `league/flysystem-sftp-v3` (MIT, through
  `phpseclib/phpseclib`). Both are AGPL-3.0-compatible.
- Not covered: the Redis contents (queues and cache are transient),
  `.env`, TLS certificates and the host's own configuration. ADR 0070
  covers those.
