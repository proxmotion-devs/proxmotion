# 83. Copies of backups in Google Drive

- **Status:** Accepted (built 2026-12-23)
- **Date:** 2026-12-23
- **Extends:** ADR 0068 (panel backups), ADR 0074 (copies of server backups), ADR 0081 (connections)

## Context

Panel backups and copies of server backups go to S3-compatible storage and to
SFTP. The maintainers asked for Google Drive as well. ADR 0074 §3 had left it out.

## Decision

1. **Every installation uses its own Google Cloud client.** An open-source panel
   cannot ship a client secret, and one shared client would give all providers one quota.
2. **Signing in uses a code** (OAuth 2.0 for limited-input devices). The panel may
   live on an address Google accepts no redirect to, such as a private IP. The
   device code stays on the server, encrypted, until it expires.
3. **Scope `drive.file` only.** The panel reaches files it made itself. An access
   that does not include it is refused.
4. **One account per installation**, a connection like the others (ADR 0081): Owners
   only, after confirming their password, encrypted as a whole, no `.env` variables.
   Another client ends the sign-in.
5. **A backup target keeps the account it was made with.** A later sign-in to the
   same Google account (by its permanent ID) is used for it too; one to another
   account is not, so copies never move to somebody else's Drive.
6. **No package.** Four endpoints of the Drive API and three of OAuth are called with
   Laravel's HTTP client through `OutboundTarget`, to `www.googleapis.com` and
   `oauth2.googleapis.com` only, without redirects.
7. **A file has its ID before its first byte** (`files.generateIds`,
   `backup_exports.remote_id`), so an answer that is lost never leaves a file the
   panel cannot find. The upload address is a credential: it stays in the encrypted
   checkpoint. After a lost answer Google is asked how much it has, and sending goes on there.
8. **Every copy is read back and compared**, like the other targets. Deleting is
   final, not a move to the trash.

## Consequences

- Server backups are not encrypted by the panel, here as on the other targets.
  Panel backups always are.
- Google ends a sign-in after seven days while the consent screen is in *Testing*.
  The guide says to publish it.
- A new installation has no connection before its first sign-in. To restore from
  Drive an Owner connects the same client and account first, or downloads the
  archive from Drive by hand.
- Shared drives, a folder of one's own choice and service accounts are not built.
