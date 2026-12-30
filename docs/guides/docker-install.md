# Installing Proxmotion with Docker Compose

The production images run the panel, its queue worker, scheduler, Reverb, the console proxy and nginx, with MariaDB and Redis next to them ([ADR 0054](../adr/0054-production-docker-images.md)). You need a Linux host with Docker Engine and the Compose plugin (2.23.1 or newer, for the inline `configs`), and a TLS proxy in front of it (Caddy, Traefik, nginx, or your load balancer) for the panel's HTTPS address.

> Tested so far only with locally built images on Docker Desktop, not with a published release or behind a real TLS proxy.

## 1. Files

Copy `deploy/docker/production/compose.yml` and `deploy/docker/production/.env.example` into an empty directory on the host, e.g. `/opt/proxmotion`, and name the second one `.env`:

```bash
cp .env.example .env
chmod 600 .env
```

## 2. Settings

Fill in `.env`:

| Setting | Value |
|---|---|
| `PROXMOTION_VERSION` | The release to run, e.g. `0.1.0` |
| `APP_KEY` | Output of `docker compose run --rm --no-deps migrate php artisan key:generate --show` |
| `APP_URL` | The panel's HTTPS address, as administrators and billing systems reach it |
| `DB_PASSWORD` | A long random string (`openssl rand -hex 24`) |
| `REDIS_PASSWORD` | A separate long random string (`openssl rand -hex 32`) |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | Three random strings (`openssl rand -hex 16`); without them the server page polls instead of showing live figures |
| `CONSOLE_PROXY_SECRET` | A random string (`openssl rand -hex 32`) |
| `CONSOLE_PROXY_ALLOWED_ORIGINS` | Optional comma-separated browser origins for the console; defaults to `APP_URL` |
| `PROXMOTION_HTTP_BIND` | Where nginx listens: `80`, or `127.0.0.1:8080` when the TLS proxy runs on the same host |
| `TRUSTED_PROXIES` | The TLS proxy's address or network (see below) |

Everything else is set in the panel after the first sign-in. Start with *Panel settings → Notifications → Mail server*: until then, password resets and notifications are only written to the log.

Keep `REVERB_PUBLIC_*` empty: browsers reach Reverb through nginx at `/app` on the panel's address.

Each production service has a CPU and memory limit. Adjust the optional `PROXMOTION_*_LIMIT`
values in `.env.example` to suit the host and workload.

### The TLS proxy

Forward the panel's address to nginx, including WebSocket upgrades (`/app/` for Reverb, `/console-ws` for the browser console), and pass `X-Forwarded-For`, `X-Forwarded-Proto` and `X-Forwarded-Host`. Allow uploads of at least 64 MB and keep WebSocket connections open for an hour.

Set `TRUSTED_PROXIES` to the address the proxy connects from, as nginx sees it. For a proxy on the same host, that is usually the Docker network's gateway, e.g. `172.16.0.0/12`. The panel believes forwarded headers only from those addresses. Without the setting it ignores them, so a link or redirect may use `http`. With a wider setting, any client could choose the address that API token limits and the audit log see.

## 3. Install

Once, interactively. It checks the requirements, creates the tables and asks for the first administrator:

```bash
docker compose run --rm migrate install
```

When you leave the password empty, a generated one is printed once in this terminal. Then start the panel:

```bash
docker compose up -d
docker compose ps
```

Sign in at `APP_URL` and set up two-factor authentication. Continue with *Admin → Help* for the setup order.

## 4. Upgrades

When applying the production Compose file that requires Redis authentication to an existing
stack, generate and set `REDIS_PASSWORD` in the project environment before starting the updated
services. Stop the panel services (`web`, `worker`, `scheduler`, `reverb`) before recreating the
stack so their Redis connections change together. Keep the existing Redis volume.

Read the release notes and apply any Compose changes before starting the new images. For the upgrade from 0.1.2 to 0.1.6, update your local `compose.yml` to the [0.1.6 production Compose file](https://github.com/proxmotion-devs/proxmotion/blob/v0.1.6/deploy/docker/production/compose.yml). If you maintain a customized file, set the `console-proxy` service's `PANEL_URL` to `http://nginx:8081`. The new nginx image serves the console's internal requests on that port.

From the Compose project directory, use the host command with Docker access. Download `install.sh` from a release that includes the updater, then run:

```bash
bash install.sh upgrade --compose --check
bash install.sh upgrade --compose
```

If the host already has the `proxmotion` command, use `proxmotion upgrade --compose`. Update the host installer separately when moving from 0.1.10-beta.1 or earlier. Pulling new images leaves the host script unchanged. Automatic discovery needs curl and Python 3 on the host.

```bash
bash install.sh version --compose
bash install.sh upgrade --compose --list
bash install.sh upgrade --compose --beta --check
```

Use the [Updates page](native-install.md#updates-page) to compare releases.
Choose **Docker Compose** to copy commands for the project directory.
Recreate the panel services after changing `PROXMOTION_CHANNEL` in the
project environment so web and scheduler see the same value. Keep the storage volume across upgrades.

The [channel rules](native-install.md#release-channels) also apply to Compose.
By default the updater infers the channel from `PROXMOTION_VERSION`. Add
`PROXMOTION_CHANNEL=stable`, `PROXMOTION_CHANNEL=rc` or `PROXMOTION_CHANNEL=beta`
to the project `.env` to persist a preference. Use `--stable`, `--rc` or
`--beta` for one run, or `--version X.Y.Z` to select an exact target.
If the running web container is unavailable or reports a different version,
reconcile it with the pin before starting a new upgrade. A pending target
can still be resumed.

The updater pulls the panel, nginx and console proxy images before writing `PROXMOTION_VERSION` to the project `.env`. For a failed apply, check the logs and rerun the command in the same directory to complete the same target.

### Updates from the panel

The *Updates* page can install a release itself. This needs one more container, the updater, which is off by default. It holds the Docker socket, so whoever controls it controls the host. The panel can only ask it for a release version, and it installs only images whose digests the release was signed with.

1. Use the `compose.yml` of 1.0.8-beta.6 or newer.
2. Set `COMPOSE_PROFILES=updater` in `.env`.
3. Run `docker compose up -d`.

*System health* then lists the containers. Once all required checks pass, select *Update to* followed by the version on *Updates*. The dialog shows the version and asks only for your password. The panel is unavailable during the upgrade. You can read the output afterwards under *History*.

When `docker compose logs updater` shows a refused pull, the images need a login. The updater has none of its own, so use the command on the host instead.

The updater leaves `compose.yml` as it is. Read the release notes first, and apply changes to that file yourself. To turn it off, remove the setting and run `docker compose --profile updater rm -sf updater`. Do that before a rollback to a release older than 1.0.8-beta.6, too: those have no updater.

For a manual update, set the new `PROXMOTION_VERSION` in `.env`, then:

```bash
docker compose pull
docker compose up -d
```

The `migrate` service runs `php artisan proxmotion:upgrade --when-needed` first. When the new version brings migrations, it puts the panel into maintenance mode, migrates, and opens the panel again; otherwise it only checks the requirements ([ADR 0052](../adr/0052-install-and-upgrade-commands.md)). The new panel containers start after it. When a migration fails, the panel stays in maintenance mode: `docker compose logs migrate` says why.

## 5. Day to day

- Logs: `docker compose logs -f web worker scheduler`.
- Artisan: `docker compose exec web php artisan about`.
- Failed queue jobs: `docker compose exec web php artisan queue:failed`.
- Back up the `mariadb` and `storage` volumes (database, uploaded logos, logs) and `.env`. `APP_KEY` decrypts the stored Proxmox tokens and passwords: without it, a restored database is unusable.
- The panel's database user may only read and write rows and change the schema (`SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES` on its database), set by the `mariadb-privileges` config when MariaDB creates the database. A stack whose database was created before that keeps the image's `ALL PRIVILEGES`; to narrow it, run the two statements of that config in `compose.yml` as root (`docker compose exec mariadb mariadb -uroot -p`, with the `GENERATED ROOT PASSWORD` from the first `docker compose logs mariadb`).
