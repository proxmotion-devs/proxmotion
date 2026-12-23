# 81. Mail server, backup targets and other settings out of `.env`

- **Status:** Accepted (built 2026-12-24)
- **Date:** 2026-12-24
- **Amends:** ADR 0038 §4 (mail stays in `.env`), ADR 0044 §3 (SMTP stays in
  `.env`), ADR 0068 §3 (remote targets in `.env` only), ADR 0077 §2 (switches
  of internet time)

## Context

An installation started with a `.env` file of more than a hundred lines. Most
of them were defaults of settings that already had a field in the panel. The
mail server and the S3 and SFTP targets of the panel's own backups could be set
nowhere else, so an administrator needed a shell to change an SMTP password and
had to rebuild the configuration cache afterwards. The maintainers asked for
everything that does not have to be in `.env` to move into the panel.

ADR 0044 kept SMTP in `.env` for a reason: whoever points the panel at another
mail server can read the password reset links of every administrator. That
reason still holds and shapes the rules below.

## Decision

1. **Connections have pages of their own.** The mail server, S3-compatible
   storage and SFTP server are set up from *Panel settings → Notifications* and
   *Panel settings → Backups*. Each is one value of the `settings` table,
   encrypted as a whole with `APP_KEY` (`Domain/Settings/Connections`).
2. **Owners only, after confirming their password.** `settings.manage` is not
   enough. A stolen reset link alone does not open the panel, because
   two-factor authentication stays required (ADR 0067).
3. **Secrets never leave the server.** The page learns only that one is saved.
   A field left empty keeps the saved secret while the server and account stay
   the same. After a change of either, the secret has to be typed again, so
   nobody can send a saved password to a server of their own. Audit entries
   (`settings.connection_saved`, `settings.connection_removed`) name a changed
   secret without its value.
4. **Encryption of mail is not optional by accident.** With *STARTTLS* the
   panel refuses to send when the server does not offer it. *Only when the
   server offers it* is a separate choice.
5. **Addresses of backup targets are checked** like those of customer backup
   targets (ADR 0074): never this host, link-local or cloud metadata addresses.
   SFTP connects to the address that was checked. The SFTP host key fingerprint
   stays required.
6. **`.env` remains the fallback.** A connection or setting never saved in the
   panel follows its variable, so existing installations change nothing. *Use
   the values of .env again* deletes the saved connection. A connection that
   cannot be decrypted (another `APP_KEY`) falls back too, and the page says
   so. Fetching a backup onto an empty panel after a disaster
   (`panel-backups:fetch`) needs the variables, as no database exists yet.
7. **Running workers follow a change.** `PanelMail` applies the saved mail
   server when something first sends mail in a request and before every queue
   job.
8. **More settings on *Panel settings*:** the session lifetime (*Security*),
   the daily update check, internet time and its sources (*General*). Only Owners
   change the session lifetime and the clock: a wrong time would make expired
   codes and links valid again.

What stays in `.env`:

| Kept | Why |
|---|---|
| `APP_KEY`, `PROXMOTION_BACKUP_KEY` | They encrypt the database's secrets and its backups |
| `APP_URL`, database, Redis, queue, cache, session driver, Reverb, `TRUSTED_PROXIES` | Needed before the database can be read, or shared with nginx and other services |
| `CONSOLE_PROXY_SECRET`, `CONSOLE_WEBSOCKET_URL` | Shared with the console proxy |
| `PROXMOTION_REQUIRE_ADMIN_2FA`, `PANEL_THEME_KEYS` | A signed-in session must not weaken them |
| `PANEL_THEME_FORCE_DEFAULT` | The way back from a broken theme |
| `PROXMOTION_CHANNEL` | Read by the upgrade command on the host |

The example files and the installer's template hold only these. Other variables
named in `config/proxmotion.php` keep working as defaults.

## Consequences

- A new installation is set up from the browser after `APP_URL` and the
  database. Without a mail server, password reset mails go to the log. The
  *Notifications* page warns about it.
- A panel backup holds the connections, encrypted with `APP_KEY`. Restoring it
  elsewhere needs the same `APP_KEY`, as for every other secret.
- The mail password is in the database instead of a file only root and the
  panel's user can read. Both need `APP_KEY` to be of use to anyone.
