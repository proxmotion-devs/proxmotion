# Installing Proxmotion on Debian or Ubuntu

`install.sh` installs the panel directly on a server, without Docker ([ADR 0055](../adr/0055-native-installer.md)). For Docker Compose, see [docker-install.md](docker-install.md).

> Tested so far only in containers (with locally built archives and the downloaded 0.1.0 release), not on a real server or with Let's Encrypt. Use 0.1.1 or later: 0.1.0's archive cannot be installed.

## Requirements

- A fresh server of its own with Debian 12 or 13 or Ubuntu 22.04 or 24.04, amd64 or arm64. The panel becomes nginx's default site.
- 2 GB of memory and 10 GB of disk for the panel, its database and logs.
- For HTTPS with Let's Encrypt: a DNS name pointing to the server, and ports 80 and 443 reachable from the internet.
- Root access.

The installer adds the package repositories of Ondřej Surý (PHP 8.4) and NodeSource (Node.js 22), plus MariaDB's own on Ubuntu 22.04.

## Install

Download the installer of the release you want from the [releases page](https://github.com/proxmotion-devs/proxmotion/releases), read it, then run it:

Choose an installer release from GitHub and set `VERSION` to its version without the leading `v`. Pinning the initial installation also works for beta and RC releases.

```bash
sudo apt-get update && sudo apt-get install -y curl python3
read -r -p "Installer version (without v) " VERSION
curl -fsSLo install.sh "https://github.com/proxmotion-devs/proxmotion/releases/download/v$VERSION/install.sh" &&
sudo bash install.sh --version "$VERSION" --domain panel.example.com --letsencrypt --email you@example.com
```

`--letsencrypt` accepts the Let's Encrypt Subscriber Agreement. Without it the panel is served over HTTP: use that only with a TLS proxy in front, and set `TRUSTED_PROXIES` in `.env` to its address.

The installer asks for the first administrator's name, email and password; a password left empty is generated and shown once. Without a terminal, give `--admin-name` and `--admin-email` (a first install without them stops before installing anything). Do not save the installer's output to a file: it holds that password.

When it is done, sign in at the address it prints and set up two-factor authentication. *Admin → Help* shows the setup order.

### Options

| Option | |
|---|---|
| `--domain NAME` | The panel's host name; without it, any name over HTTP |
| `--download-domain NAME` | A second host name for customers' [backup downloads](backup-exports.md#a-download-address-of-its-own) only |
| `--letsencrypt` | A Let's Encrypt certificate for `--domain` and `--download-domain`, and HTTPS |
| `--email ADDRESS` | Contact address for Let's Encrypt |
| `--version X.Y.Z` | The release to install (fresh installs default to stable) |
| `--archive FILE` | Install from a downloaded `proxmotion-X.Y.Z.tar.gz` |
| `--admin-name`, `--admin-email` | The first administrator, without questions |

`--domain`, `--download-domain`, `--letsencrypt` and `--email` are remembered for later runs.

## Settings

The settings are in `/opt/proxmotion/shared/.env`, written once by the first install. It holds only what the panel needs to start. After changing the file, run the installer again: it rebuilds the cached configuration and restarts the services.

Everything else is on *Admin → Panel settings*. Start with *Notifications → Mail server*: until an Owner sets it up, password resets and notifications are only written to the log.

## Upgrades

### Updates page

Open **Panel → Updates** and choose **Check for updates** to refresh the
public GitHub release list. Review the version and release notes, preview
Stable, Release candidate or Beta and copy the command for your installation.
The page never executes it. Confirm the actual target on the host with
`--check`. Version history records when checks first saw a change.

Daily checks run at 04:15 in the scheduler timezone. Turn them off on
*Panel settings → General → Time and updates*.
Manual checks remain available. Refresh the panel configuration after changing
`PROXMOTION_CHANNEL` so the panel and the host command see the same choice.
The last successful catalog and observed version history live under
`storage/app/private/panel-updates.json`. Failed checks mark the catalog stale.

The sidebar and bell indicate a new eligible version. Dismissing it hides
that version for your account. For email, enable mail under **Panel settings →
Notifications**, then select **A panel update is available** under your own
**Settings → Notifications**. Additional panel-wide recipients also receive
the announcement. A check never sends a second announcement for the same
recently announced version.

### Release channels

The host updater follows the installed version unless you set a preference.
Fresh installs without a version select stable. Read the target's release notes
and check the proposed change before upgrading.

```bash
sudo proxmotion version
sudo proxmotion upgrade --list
sudo proxmotion upgrade --check
sudo proxmotion upgrade
```

`version` works offline. `--list` shows recognized releases with links and
channel eligibility. Neither it nor `--check` installs anything. Discovery
requires curl and Python 3. The installer includes both on new hosts.

| Flag for this run | Saved value | Eligible releases |
| --- | --- | --- |
| `--stable` | `stable` | Stable only |
| `--rc` | `rc` | Stable and release candidates |
| `--beta` | `beta` | Stable, release candidates and betas |

Use `sudo proxmotion upgrade --beta --check` to preview the beta channel.
To keep following betas after a stable upgrade, add one unquoted line
`PROXMOTION_CHANNEL=beta` to `/opt/proxmotion/shared/.env`. The host command
reads it on the next run. Remove the line to infer the channel each time.
A flag overrides the saved value for one run. Without a saved value, an
upgrade to stable makes the next run follow stable. Selecting a channel
whose newest version is older leaves the installation unchanged.

A pending upgrade takes priority. Rerun the original command without a
conflicting override to resume. If GitHub is unreachable, rate limited or
returns an incomplete list, discovery stops. An exact `--version` skips
discovery but still needs access to the release files. Use it without a
channel flag. A check only resolves the version. Download and verification
happen during the upgrade.

**Upgrading the updater.** Hosts on 0.1.10-beta.1 or earlier need one
explicit upgrade to a release containing [ADR 0061](../adr/0061-release-channels.md).
Install `python3` if missing and pass that release to `--version` once.
The native upgrade replaces the host command with the target's installer.

Use `sudo proxmotion upgrade --version X.Y.Z` to select a specific release. If your installation predates this command, download `install.sh` from a release that includes it and run the installer once. It installs `/usr/local/bin/proxmotion` for future upgrades. Use that target release's installer directly when the release notes require new system packages. For a database outside the default local MariaDB configuration, make your own backup before using the installer:

```bash
sudo bash install.sh --version 0.2.0
```

The host command downloads and checks the archive, then hands over to that release's installer when its contents differ. The target installer runs with the same arguments and the native installation lock held throughout. It takes a local database snapshot, puts the panel into maintenance mode, rewrites service configuration, switches to the new release and runs its migrations. It checks the units and the local HTTP endpoint. An administrator's pre-existing maintenance mode stays in place. The billing systems get `503` during maintenance and retry. The pending target is recorded only after a successful backup; a resumed upgrade reuses that backup.

If a migration or health check fails, check the panel logs and run `sudo proxmotion upgrade` again. The updater remembers the interrupted target and reuses the backup. If recovery requires restoring the earlier version after migrations ran, restore its database backup and matching release together. Keep copies of the shared `.env` and storage with your regular backups.

### Console proxy fails after an upgrade

Older host commands run their own installer steps even after downloading a newer
release. They can leave `shared/console-proxy.env` without `ALLOWED_ORIGINS`, causing
`proxmotion-console-proxy.service` to exit with `ALLOWED_ORIGINS must be set in production.`
The handover fix applies once the host command contains it; it cannot repair an
older copy already running on a host.

To repair a stuck host, run the downloaded target release's installer directly
(replace `<version>` with that release's version):

```bash
sudo bash /opt/proxmotion/releases/<version>/installer/install.sh --version <version>
```

If `/opt/proxmotion/upgrade.pending` exists, use the target installer in managed
mode so it resumes the pending upgrade and retains the existing backup:

```bash
sudo bash /opt/proxmotion/releases/<version>/installer/install.sh upgrade --version <version>
```

Alternatively, add `ALLOWED_ORIGINS=<APP_URL>` to
`/opt/proxmotion/shared/console-proxy.env`, replacing `<APP_URL>` with the panel's
actual public origin, such as `https://panel.example.com`, then restart the unit:

```bash
sudo systemctl restart proxmotion-console-proxy.service
```

Retain the existing `CONSOLE_PROXY_SECRET` and file permissions. Set
`CONSOLE_PROXY_ALLOWED_ORIGINS` or `APP_URL` in `/opt/proxmotion/shared/.env` as well,
so later installer runs regenerate the correct allowlist. An empty allowlist now
produces an installer warning; the proxy still refuses to start in production.
After the temporary repair, rerun the pending managed upgrade to finish its checks.

For `proxmotion upgrade --compose`, image updates still use the project's local
Compose file and settings. Before upgrading, compare them with the target release's
`deploy/docker/production/compose.yml` and `.env.example`, applying new keys and
service settings while preserving local customizations. The updater does not
automatically replace these files.

### Installing updates from the panel

With the optional host agent, an administrator can install a signed release from
**Panel → Updates** instead of running the command. Install the agent once on the host:

```bash
sudo bash install.sh --with-agent
```

The agent runs as root and listens on `/run/proxmotion-agent/agent.sock`. Only the
`proxmotion` user can reach the socket, and the agent accepts only four actions: read
health, check a release, start an upgrade, read an upgrade's state. You can start an
upgrade on *Updates* when all of the following apply.

- the release is signed and its signature verifies against
  `/usr/local/lib/proxmotion-agent/release-signers`;
- every required check on the page passes;
- the administrator holds *updates.manage* with an unrestricted scope.

Select *Update to* followed by the version. The dialog shows the selected version,
warns that the panel will be unavailable and asks only for your password.

The upgrade then runs as `sudo proxmotion upgrade --version <version>` would, in its own
systemd unit, and the page shows its phase and output. Without the agent, or for an
unsigned release, the page shows the command as before and says why. `--with-agent` also
installs `openssh-client` when `ssh-keygen` is missing: the agent verifies signatures with
it. A host set up with 1.0.8-beta.4 or older may still need `apt-get install openssh-client`.

When an upgrade started from the panel fails, the panel stays closed and says that the
update stopped. On the host, run `sudo proxmotion upgrade` to see the error and finish it,
or `sudo proxmotion rollback` to go back to the previous release and its database
([recovery guide](panel-recovery.md)). *Updates* shows the output of the failed run again
once the panel is open.

Releases from 1.0.8-beta.2 to 1.0.8-beta.7 installed the agent on every native host, also
without `--with-agent`. Later releases keep it where it is. If you do not want it, remove it
with the installer of the release you run (replace `<version>`):

```bash
sudo bash /opt/proxmotion/releases/<version>/installer/install.sh --version <version> --without-agent
```

The installer puts the project's public release key into `release-signers`, so a host
installs only releases signed with the project's private key. There is nothing to enter
during the installation. A file you changed is kept on upgrades:

- **Stop trusting the key:** empty the file. Updates from the panel are then off, and
  `sudo proxmotion upgrade` checks only the release's checksum, and says so.
- **Trust another key** (your own fork's, or a new project key): replace the line. The
  file must be owned by root and not writable by others.
- **Reset to the shipped key:** delete the file and run the release's
  `install.sh --with-agent` again.

Without the agent, `sudo proxmotion upgrade` checks the signature with the keys the
installed release came with.

A host whose agent was installed with 1.0.8-beta.2, which shipped without a key, gets the
key at its next upgrade. The `proxmotion upgrade` command of 1.0.8-beta.2 to beta.4 stops
with *No trusted release signing keys* on a host without the agent, and with *Release
signature verification failed* on a host that still has the empty key file of beta.2. Upgrade
such a host once with the new release's `install.sh`; the command works from then on.

Maintainers of a fork create their key once with
`ssh-keygen -t ed25519 -N '' -f release-signing -C proxmotion-release`, store the private
key as the repository secret `RELEASE_SIGNING_KEY` and put the public key into
`deploy/installer/release-signers`. The release workflow then signs
`proxmotion-<version>.tar.gz` and its `.sha256`.

## What goes where

| Path | |
|---|---|
| `/opt/proxmotion/current` | The running release (a link into `releases/`) |
| `/opt/proxmotion/releases/` | The last three releases |
| `/opt/proxmotion/shared/.env` | Settings |
| `/opt/proxmotion/shared/storage/` | Uploaded logos, logs, sessions |
| `/opt/proxmotion/backups/` | Root-only database snapshots from the host upgrade command |
| `/usr/local/bin/proxmotion` | The host upgrade command, installed by `install.sh` |
| `/etc/nginx/sites-available/proxmotion`, `/etc/nginx/snippets/proxmotion-panel.conf` | nginx, written again on every run |
| `/etc/php/8.4/fpm/pool.d/proxmotion.conf` | The php-fpm pool, written again on every run |
| `/etc/systemd/system/proxmotion-*.service` | Worker, scheduler, Reverb, console proxy |

Files the installer writes are replaced on every run. Put your own nginx settings into separate files.

### The `proxmotion` user

The installer creates a system user `proxmotion` (no password, no login shell, home `/opt/proxmotion`). php-fpm, the queue worker, the scheduler, Reverb and the console proxy run as this user, never as root or as nginx's `www-data`. The code belongs to root and the user may write only `shared/storage/` and its release's `bootstrap/cache/`; `.env` is `root:proxmotion 0640`. So a flaw in the panel or one of its libraries cannot change the panel's code or settings, read other services' files, or take over the server, and `APP_KEY`, which decrypts the stored Proxmox tokens, stays readable only by root and the panel. Run Artisan as this user too (see below): files root creates in `storage/` would be unwritable for the panel.

## Day to day

- Status: `systemctl status 'proxmotion-*'`.
- Logs: `journalctl -u 'proxmotion-*'` and `/opt/proxmotion/shared/storage/logs/`.
- Artisan: `cd /opt/proxmotion/current/panel && sudo -u proxmotion php artisan about`.
- Back up the `proxmotion` database (`mariadb-dump proxmotion`), `/opt/proxmotion/shared/.env` and `/opt/proxmotion/shared/storage/`. `APP_KEY` in `.env` decrypts the stored Proxmox tokens and passwords: without it, a restored database is unusable.
- The database users `proxmotion@localhost` and `proxmotion@127.0.0.1` (the address the panel connects to, which needs a user of its own when MariaDB runs with `skip-name-resolve`; the installer adds it to older installs with the password of `.env`) may only read and write rows and change the schema (`SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES` on `proxmotion.*`). Every run of the installer sets exactly these grants again, so extra ones you add to those users are removed.
- A first install gives the local Redis a password (`REDIS_PASSWORD` in `.env`) and the loopback addresses only, in `/etc/redis/proxmotion.conf` (`root:redis 0640`), which it includes once at the end of `/etc/redis/redis.conf`. Later runs never change Redis. To protect the Redis of an older install the same way, write that file with a long random password, include it, restart `redis-server`, add the same `REDIS_PASSWORD` to `.env`, and run the installer again so the services reconnect together.
