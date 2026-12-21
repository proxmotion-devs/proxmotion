# Running the tests in Docker

`deploy/docker/run-tests.sh` runs the panel's checks in a throwaway container of the development image. Use it on any machine where PHP is not installed locally, and always instead of running tests inside the `app` container of the development stack.

## Why not the `app` container

The development containers set `DB_CONNECTION=mariadb` and other variables of the stack. `phpunit.xml` forces in-memory SQLite, but a test run inside `app` once wiped the development database (see `AGENTS.md` §5). The script starts the command with `env -i`, so nothing of the stack's environment reaches it. It also never connects to the stack's database or Redis.

## Why not a bind mount

On Docker Desktop for Windows and macOS, a folder mounted from the host goes through a file share between the host and Docker's Linux VM. Each file access crosses that share. A PHP test run opens and checks thousands of files for every test: the framework, the application code and the views. Docker's volumes avoid this for `vendor/` and `node_modules/`, but the application code itself was still mounted.

The script copies the source instead. It packs the tracked and new source files under `panel/`, `deploy/`, `docs/` and `.github/` with `tar`, along with the built frontend assets, and preserves that repository layout inside the container. Installer and API contract tests can therefore read their repository fixtures. Ignored dependencies, caches and deployment environment files are excluded; only environment examples are copied. Every later source read is local to the container. `vendor/` and `node_modules/` still come from the development stack's volumes. The copy takes a few seconds and lives only as long as the container.

Measured on the maintainers' Windows 10 workstation (Docker Desktop 4.103 with Engine 29.10, WSL 2 back end, 16 CPUs):

| Run | Through the host share | Streamed copy |
|---|---|---|
| `tests/Feature/Admin`, source bind mounted | 7 min 31 s (tests 446 s) | 55 s (tests 49 s) |
| `--filter=DashboardTest`, source copied inside the container from a bind mount | 50 s | 10 s (tests 4 s) |

Most of the bind-mount time is spent before and between tests reading files, not in the tests themselves.

## Usage

Run it from the repository root or from a worktree of it. The development stack's image and volumes must exist; build them once with `docker compose -f deploy/docker/compose.yml up -d`, then `composer install` and `npm ci` in the `app` container.

```bash
deploy/docker/run-tests.sh                          # php artisan test
deploy/docker/run-tests.sh --filter=DashboardTest   # arguments are passed to php artisan test
deploy/docker/run-tests.sh tests/Feature/Admin
CMD='composer ci:check' deploy/docker/run-tests.sh  # everything CI runs
CMD='npm run test' deploy/docker/run-tests.sh       # Vitest
```

Feature tests resolve Inertia pages from the Vite manifest, so `panel/public/build` must exist. In a new worktree, either build it or point `BUILD_FROM` at another checkout's `panel/`, whose build is then copied in.

| Variable | Default | Meaning |
|---|---|---|
| `CMD` | `php artisan test` | the command to run inside `panel/` |
| `IMAGE` | `proxmotion-dev-app` | the image to run |
| `VENDOR` | `proxmotion-dev_vendor` | the volume holding `vendor/` |
| `NODE` | `proxmotion-dev_node-modules` | the volume holding `node_modules/` |
| `BUILD_FROM` | none | a `panel/` directory to copy `public/build` from |

The container gets a fresh random `APP_KEY` on every run. Changes it makes to the source are thrown away with it. `composer lint` (Pint fixing files) therefore changes nothing on the host; run `composer lint:check` there and fix locally, or run Pint against a bind mount on purpose.

## Other set-ups

- **Linux with Docker Engine:** bind mounts are native there and as fast as the copy. The script still works and keeps the empty environment.
- **Windows with the code inside WSL 2** (a path under `\\wsl$\`): bind mounts from the WSL file system are fast too. The copy gains little, but costs little.
- **Docker Desktop's synchronized file shares** (a paid feature) cache a host folder inside the VM and remove most of the bind-mount cost. Without them, use the copy.
- **PHP installed on the host** (for example with Laravel Herd on Windows): run `php artisan test` inside `panel/` directly; no container is needed.

Whatever the set-up, never run the tests in the development stack's `app` container.
