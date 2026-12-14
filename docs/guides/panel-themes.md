# Panel themes

A theme is trusted Vue and TypeScript code. Review it with the same care as a
panel release. It can see administrator data and console credentials. Keep
secrets out of the build. Only operators with source and deployment access
can install one.

## Try Harbor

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

**Recovery.** Set `PANEL_THEME=default` and refresh configuration, or recreate
the Compose services with the updated environment. Stop any development
server serving a broken theme. The default build is independent of the
custom source. Missing registrations, mismatched IDs and incompatible API
versions fall back to default. A bad script in a valid build needs manual
recovery. A theme change also changes the Inertia asset version.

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
  `--build-arg CUSTOM_THEME=harbor` for both the panel and nginx targets.
  Use matching images and set `PANEL_THEME=harbor` in Compose's .env.
  Replacing a container discards any edits made inside it.
* **Native.** Build the production Dockerfile's `release` target with the
  same build argument, following the [archive workflow](../../.github/workflows/release.yml).
  Install the resulting archive with `install.sh --archive FILE`. The installer
  keeps `/opt/proxmotion/shared/.env` across upgrades and reuses an existing
  release directory for the same version. Keep the source checkout outside
  `/opt/proxmotion/releases`, where older releases are pruned.
* An upstream image or archive without the custom build serves default.
  Keep the custom sources and repeat the build for the target release.
