# Panel themes

## Switch themes

1. Open **Themes** (**Temalar**) in the admin sidebar. The active theme
   has a check mark. Native and Docker builds include Default and Harbor.
   The published 0.1.9-rc.6 predates this page and ships only Default.
2. Choose **Activate** on a compatible theme and confirm. This changes
   sign-in, admin and console pages for everyone. The current page reloads
   and other sessions switch on navigation. Branding and light/dark
   preferences remain independent.
3. Choose **Restore default** to deactivate the selected theme. The saved
   choice overrides `PANEL_THEME`, which still applies before the first save.

All staff can manage themes by default. To restrict this, set
`PANEL_THEME_ADMINS` to a comma-separated list of administrator UUIDs.
Refresh the Laravel config cache or recreate Compose services after editing
environment settings. Switching themes in the panel needs neither step.

**Recovery.** If a script breaks sign-in, set `PANEL_THEME_FORCE_DEFAULT=true`,
refresh cached configuration with `php artisan config:cache` or recreate
Compose services, then use **Restore default** before clearing the override.
Stop a running Vite development server first. Missing or incompatible builds
fall back to Default and leave the saved selection visible.

## Install a signed theme

A theme runs with the administrator's browser access, including console
credentials. A signature identifies a publisher. Review their code before
trusting them. An operator must configure the trusted keys first. For example,
replace the placeholder with the publisher's verified base64 Ed25519 public key.

```dotenv
PANEL_THEME_KEYS='{"studio":"BASE64_PUBLIC_KEY"}'
```

1. Choose **Install theme** and select a `.proxtheme` file. The panel
   verifies the publisher, exact panel release, theme API and file hashes.
   It shows the publisher, size and optional static preview.
2. Choose **Confirm installation**. The panel uploads the same file again,
   checks it against the preview and installs it inactive. Choose **Activate**
   separately. No build tools are needed on the panel server.
3. To update, install a newer signed package from the same publisher.
   Activate the previous version to roll back. **Uninstall** removes an
   inactive, unselected package. Bundled and operator-deployed builds stay
   read-only. Removing a key from the trusted set disables its packages.
4. To enable **Check for updates**, set `PANEL_THEME_FEED` to an HTTPS URL
   returning a JSON array of up to 50 objects (1 MiB total). Each contains
   `manifest` (the exact package.json text, optionally including signed
   `notes`) and `signature` (package.sig text). Publish compatible manifests
   only. Checks are manual and never install a download automatically.

Packages live in `storage/app/private/themes`. Persist this directory across
upgrades and share it between web instances. Back it up along with the database.
Packages must be rebuilt for each panel release with a new theme version.
The maximum upload is 16 MiB, with 64 MiB expanded and 1,500 payload files.
PHP and proxy limits may be lower. PHP requires ZIP and sodium.

## Publish a package

From a separate build checkout with PHP, Composer and npm dependencies installed,
create the theme as described below. An optional `preview.png` in its source
directory must be at most 512 KiB. Keep the private key outside the checkout.
The signing tool reads a base64-encoded 64-byte Ed25519 secret key on stdin.

```sh
cd panel
THEME_PACKAGE=1 PANEL_THEME=coast npm run build
php tools/pack-theme.php coast studio ../coast.proxtheme < /secure/studio.key
```

Use a clean build checkout without a deployed build of this ID on the target.
The ZIP contains compiled assets, a signed manifest and a detached signature.
Only trusted publishers should supply packages. Keep all secrets out of assets.

## Build themes from source


From `panel/`, use the normal PHP, Composer and npm development environment.
The examples use a POSIX shell. In PowerShell set `$env:PANEL_THEME='harbor'`
before a command and restore it to `'default'` afterwards.

```sh
PANEL_THEME=default npm run build
PANEL_THEME=harbor npm run build
```

Build default first. It refreshes `public/build/`, including any previous
custom builds. Each subsequent custom build writes to its own
`public/build/themes/<id>/`. Deploy the whole build directory together.
Set `PANEL_THEME=harbor` in the panel environment and refresh cached Laravel
configuration with `php artisan config:cache`. Reload the page. For local
development use `PANEL_THEME=harbor npm run dev`. The running Vite server
chooses the theme in development. Restart it after adding overrides or
changing the manifest.

## Create a theme

Start with `panel/themes/coast/theme.json`.

```json
{
    "id": "coast",
    "name": "Coast",
    "version": "1.0.0",
    "api": "^1.0",
    "extends": "harbor"
}
```

The directory and ID must match. Use up to 63 lowercase ASCII letters,
digits and hyphens, starting with a letter. Version uses three numbers.
API ranges use `^major.minor`, accepting that minor or later within the same
major. Theme API 1.0 is independent of panel and billing API versions.
Omit `extends` to inherit default directly. Vite checks each ancestor and
rejects missing parents and cycles. A broken unrelated theme does not enter
the build.

Add `theme.css` for a style-only theme. Styles load from default through the
parents to the active theme. Use relative URLs for local fonts and images.
The root view supplies branding variables and the `.dark` class. Prefer
`var(--primary)` for branded controls. Use `$t` with English keys and keep
Turkish translations in `lang/tr.json`.

## View and action contracts

Paths under [default](../../panel/themes/default) are the view names. The
initial inventory has 30 admin, 6 authentication, 4 settings, 2 console
and 1 error page, 8 layouts and 255 components. Mirror a path to override
one view. Imports through `@/components/`, `@/layouts/` and `@/pages/` resolve
independently, even inside an inherited view. Use `@default/` to wrap the
bundled implementation without importing your override recursively. Harbor
uses this for its three pages and `components/Heading.vue`. Import private
helpers relatively.

The [screen modules](../../panel/resources/js/screens) follow the page paths.
Import the exported `Props` type and call the corresponding composable once
during setup with the reactive props. Its return type describes the available
refs, computed values and actions. A wrapper rendering the bundled page
should let that page call the composable. Keep layout metadata on the outer
page. Pages without input or local state can use shared components directly.

| View | Inputs and behaviour |
| --- | --- |
| `auth/Login` | Optional status and `canResetPassword`. Bind `login()` to Inertia Form, reset the password on success and use the slot's errors and processing state. `resetPassword()` supplies the link. Keep passkey verification available. |
| `admin/Dashboard` | `useDashboard(props)` derives setup progress, alerts, live updates and node details from the server-supplied summary. |
| `admin/servers/Show` | Keep the default for the deferred Boolean `agent` explicitly undefined. `useShow(props)` owns polling, task and VM state, tabs, password reveal and power actions. Use `busy` and `vmBlocked` to disable controls. Render `TaskAnnouncer` with tasks and `ServerStatsCards` with server UUID and port speed, or call `useServerStats(uuid)` for history and live samples. |
| `console/Show`, `console/Terminal` | Bind `container` and `screen` refs to the outer and display elements. Render state, errors, reconnect and full screen controls. The composables own connection, transport and cleanup. Keep console props out of logs and persistent storage. |
| `layouts/AppLayout`, `layouts/AuthLayout` | Render the default slot. Accept breadcrumbs for the app and title and description keys for authentication. Preserve the unsaved changes guard and navigation. |
| `components/Heading` | Required title key, optional description key and variant (default or small). Render an h1 or h2 respectively. |
| `components/admin/FormField` | Label key, optional for, hint and error, default slot for the input. Keep the accessible error and hint associations. |
| `components/admin/FormDialog` | Bind `v-model:open`, supply a title and default slot, handle `submit`. Respect processing and submitDisabled. |
| `components/admin/ServerQuickFind` | Default and Harbor share the grouped combobox. Bind `useServerQuickFind()` to both layouts, use the supplied positions and route objects, and keep the full server search available. A server-only override can still use `admin.servers.search`. |
| `components/admin/SearchFocus` | Mount once on the locations, packages, OS templates, apps and administrators lists. Put `data-search-key` on each row with its public UUID or app slug so a `focus` query can highlight it. |
| `components/admin/ConfirmDialog` | Bind `v-model:open`, pass title, translated description, confirmLabel and optional destructive. Emit `confirm` before closing. Keep hostname checks in TypedConfirmDialog for destructive server actions. |

For other components the corresponding default SFC declares its props,
models, emits and slots. Keep these signatures when replacing it. Shared
actions use Wayfinder routes and Inertia forms. Laravel still validates and
authorizes each request. The panel bootstrap, billing modules and mail stay
outside the theme.

## Upgrades

Keep custom source in version control outside deployment directories. Copy
it into the build checkout under `panel/themes/<id>/` before building each
new release. Include its parents too. Rebuild against the new release even
when the API version is unchanged. Run `npm run types:check` and
`PANEL_THEME=harbor npm test` for the included example. Check sign-in, server
actions, task updates, the console and both appearance modes before switching.

* **Docker.** Use the [production build](docker-install.md) with
  `--build-arg CUSTOM_THEME=coast` for both the panel and nginx targets.
  Use matching images and activate the build on the Themes page.
  Replacing a container discards any edits made inside it.
* **Native.** Build the production Dockerfile's `release` target with the
  same build argument, following the [archive workflow](../../.github/workflows/release.yml).
  Install the resulting archive with `install.sh --archive FILE`. The installer
  keeps `/opt/proxmotion/shared/.env` across upgrades and reuses an existing
  release directory for the same version. Keep the source checkout outside
  `/opt/proxmotion/releases`, where older releases are pruned.
* An upstream image or archive without the custom build serves default.
  Keep the custom sources and repeat the build for the target release.
