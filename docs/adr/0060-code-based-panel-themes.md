# 60. Code-based panel themes

- **Status:** Accepted
- **Date:** 2026-12-13
- **Amended:** 2026-12-14 (panel theme management)

## Context

[Branding](0053-branding.md) lets a provider set the panel name, colour, logos,
favicon and support contacts. Changing the structure of a page still requires
editing the application. For example, the server detail page combines its
markup with task polling, live statistics and server actions. Copying that page
into a theme would leave each theme author maintaining those behaviours.

Providers want to change anything from a single stylesheet to the entire
interface while keeping their changes separate from panel upgrades.

## Decision

1. **The existing design will be the `default` theme.** It will ship with every
   release under `panel/themes/default/` and use the same public frontend
   contracts as third-party themes. A fresh installation will retain the
   current appearance. The application will own the HTML bootstrap and
   Inertia setup. Themes will own the visible layouts, pages, components,
   styles, icons and fonts.
2. **Authors will work entirely in code.** A theme will live under
   `panel/themes/<id>/`. Its `theme.json` will declare its ID, name, version,
   supported theme API range and optional parent (`extends`). Authors may
   supply Vue and TypeScript files, stylesheets and local assets. They may
   choose their own styling framework and components. There will be no
   visual editor, drag-and-drop builder or database of design overrides.
   Existing branding, language and light/dark preferences will remain available.
3. **Application behaviour stays in the core.** Typed page data, Vue composables
   and actions will expose forms, validation errors, navigation, translations,
   confirmations, task tracking and live updates. Themes will render those
   states and invoke the shared actions. Laravel will continue to enforce
   authorization and validation. Themes will require no PHP changes, new
   billing endpoints or direct Proxmox access.
4. **Resolve each view independently.** For a stable page, layout or component
   name, look in the active theme, then its parents, ending at `default`.
   A missing override inherits the view. An inherited page must still resolve
   its replaceable children through the active theme. Validate parent references
   and reject cycles before activation. Load inherited styles before child
   overrides and keep unrelated themes' styles out of the page.
5. **Treat themes as trusted application code.** Theme JavaScript runs with
   the signed-in user's access. Publishers review and compile themes with
   Vite before distribution. Operators can still deploy reviewed builds
   directly. The panel accepts signed, precompiled packages from trusted
   publishers. It never builds uploaded source or runs installation scripts.
   Operators must be able to force default outside the UI if sign-in breaks.
6. **Version the theme API independently.** Document page data, actions,
   component props, events and slots. Check compatibility before activation.
   Upgrades must preserve custom theme sources. A new page can inherit its
   default view, but changes within an overridden page may require the author
   to update it.
7. **Give Themes its own top-level entry in the admin sidebar.** Show
   **Themes** (Turkish **Temalar**) to administrators with panel settings
   access and theme management permission. Enforce both on the page and
   its actions. The menu opens the list of all installed themes directly.
   Include bundled, operator-deployed and package-installed themes.
   Show each theme's name, ID, version, parent, compatibility and static
   preview when available. Mark the current theme **Active** and offer
   **Activate** beside each compatible alternative. Explain disabled choices.
   Confirm the panel-wide change, including sign-in, then return to the same
   list with the new active theme marked. Include **Restore default** on
   this page. Personal appearance preferences and [branding](0053-branding.md)
   remain independent.
8. **Ship both default and Harbor prebuilt** in native releases and matching
   panel and nginx images. Switching between installed builds must work
   without shell access, a rebuild or a service restart. Bundled and
   operator-deployed builds are read-only in the theme manager.

## Install and manage packages

Administrators with theme management permission can use **Themes → Install theme**. Enforce this permission on every management
request. Billing tokens and customers have no access. Provide English and
Turkish labels, confirmations and validation errors throughout.

1. **Upload and inspect.** Accept a `.proxtheme` or `.zip` archive containing a signed
   manifest, compiled assets and an optional static PNG preview. Include the
   theme metadata, publisher and key ID, package format, compatible panel
   releases, entry points and SHA-256 digest of every payload file. Bundle
   inherited views and styles so installation needs no parent download,
   Node.js, Composer or server-side compilation.
2. **Verify before preview.** Stage privately. Limit upload size, expanded
   bytes and file count. Reject unsafe paths, duplicate entries, links,
   undeclared files and server-side code. Verify the Ed25519 signature over
   the exact manifest bytes against a built-in official key, an operator
   key, or a key an administrator pinned in the panel,
   then check every digest, entry point, theme API and panel version.
   Reject revoked keys, reserved IDs and attempts to replace another
   publisher's theme. For an unknown publisher, inspection may verify against
   the key carried in the signed manifest or supplied separately. The
   inspection does not grant trust or allow any package assets to be loaded.
3. **Confirm installation.** Show the verified publisher, version, size,
   compatibility and static preview without loading theme JavaScript.
   Explain that activation grants the theme access to administrator data.
   A signature authenticates the publisher and contents. Operators still
   must explicitly confirm that they trust the publisher's code before installation.
   Only an Owner may approve a new publisher or restore a revoked one, since its
   code also runs in an Owner's session.
   For a new publisher, display the exact SHA-256 fingerprint for comparison
   against an independent source. Require the approved fingerprint and the
   inspected manifest digest before pinning the key. Never replace a pin
   automatically. Administrators can revoke or restore the pinned key
   separately. Install inactive.
4. **Activate or deactivate.** Let the administrator activate the installed
   version separately. Deactivating the current theme restores default.
5. **Check for updates.** On request, check an operator-configured publisher
   feed for signed release metadata. Show available compatible versions
   and changes. Support manual package updates without a feed. Require
   confirmation and the same verification as an upload. Keep the current
   version active until the administrator switches to the new one.
6. **Roll back or uninstall.** Retain the previous version for rollback.
   Recheck trust and compatibility before switching back. Confirm removal
   of inactive package versions. Protect selected and active versions from
   removal and explain how to switch away first.

Signed package asset URLs include the SHA-256 digest of the verified manifest. Reinstalling the same version with different signed contents gives the browser new URLs. Relative imports keep the digest path segment. Include the digest in the Inertia asset version so sessions reload even when the theme key is unchanged.

Personal theme assets use a separate session-aware route with private,
non-cacheable responses. The panel-wide theme keeps a sessionless route for
sign-in and guest pages. Both routes verify the signed manifest and file digest.

Persist the package registry and immutable versioned assets across native
and Docker upgrades. Serve only registered assets at versioned URLs with
fixed content types and no server-side execution. Keep staged files private.
Serialize changes per theme and publish a version only after its files are
complete and available to all web instances. A failed install or update
leaves the previous version usable. Reject different contents for an existing compatible
ID and version. For an incompatible panel release or API only, allow a
rebuild if the old and new manifests verify under the same trusted publisher.
The core Themes layout shows a single review dialog, including a replacement
warning. Installation must match the reviewed digests of both manifests.
Stage and verify the rebuild before moving the previous directory aside,
restore the previous directory if publication fails and clear a stale
selection to Default. Activation remains separate. Audit management actions and failures with actor, publisher,
theme, version and outcome. Recheck installed packages on panel upgrade or
trust changes. A revoked publisher makes its packages unavailable.

### Community appearance packages

Both archive extensions also accept the versioned `appearance-v1` format.
The archive contains exactly one root manifest. It may only select light
and dark accents, a font preset, and a radius preset. The panel generates
CSS from the validated settings and loads Default's views and application
code. The package carries no scripts, raw CSS, images or external references.
It is installed inactive with the same permission, digest confirmation and
versioned registry as signed packages. It does not require a publisher key,
and may never claim a bundled or official ID. Signed and appearance packages
cannot take over each other's existing ID.

The panel includes the Material public key with scope limited to the
`material` theme and publisher. Operators can disable that trust with
`PANEL_THEME_OFFICIAL=false`. Additional code publishers use the existing
operator configuration or panel approval.

## Selection and recovery

On each change, Laravel must recheck permissions, the registered ID, API
compatibility and required assets before saving. Reject invalid choices
without changing the active theme. Store the selected ID and package version through
[PanelSettings](0038-panel-settings.md), audit the actor and previous and
new IDs and versions, invalidate shared settings caches and refresh the Inertia asset
version. Reload the initiating browser. Other sessions pick up the change
on their next navigation.

Resolve the theme in this order.

1. An explicit emergency override (`PANEL_THEME_FORCE_DEFAULT=true`) always
   serves default, even when the saved theme breaks sign-in. Explain the
   override on the Themes page and allow administrators to restore default
   before the operator clears it.
2. Use the saved selection, including an explicit `default` after recovery.
3. With no saved selection, honour the existing `PANEL_THEME` setting so
   upgrades preserve operator choices. Fresh installations use `default`.

If a selected build disappears or becomes incompatible, serve default,
retain the selection and show a warning with the reason and a recovery
action. Display both the saved and effective themes when they differ.

## Scope

The scope includes the admin panel, settings, authentication, errors and the
browser console interface. Console sessions and transport stay in the core.
Mail templates and the [billing modules](0056-billing-module-repositories.md)
are outside this decision. The [billing-only customer model](0007-billing-only-no-client-panel.md)
is unchanged.

## Consequences

A theme with only a manifest and a stylesheet can restyle the default UI.
Adding `pages/admin/servers/Show.vue` can replace just the server detail page.
A full theme can replace every view. Editing theme source requires rebuilding
the frontend. Preserving the files alone does not guarantee compatibility.

## Implementation in 0.1.9-rc.6

[Theme API 1.0](../guides/panel-themes.md) uses a Vite build per theme and
`PANEL_THEME` to select a registered build. Default ships independently for
recovery. Harbor demonstrates wrapping sign-in, dashboard and server details
and replacing a heading inside inherited pages. The production Dockerfile
accepts `CUSTOM_THEME` for the panel, nginx and native release targets.
Keep custom sources in a separate checkout across upgrades.

This release ships only the default build.

## Implementation after 0.1.9-rc.6

The admin sidebar links to `/admin/themes`. Staff access is restricted with
`PANEL_THEME_ADMINS`. The publisher ID selects a built-in official key or
an operator-configured key in `PANEL_THEME_KEYS`, or a key approved in Themes.
Code packages target an exact panel version and bundle their
inherited assets. The optional signed update feed announces versions for
manual installation. See the [operator and publisher guide](../guides/panel-themes.md).

## Acceptance checks for the amendment

- Open Themes directly from the sidebar in both languages. Switch between
  two installed themes from the list and verify exactly one Active marker
  after reload. Verify unauthorized users see no entry and cannot open
  the page by URL.
- On clean native and Docker installations, preview and activate Harbor,
  verify sign-in and dashboard rendering in a second session, then restore
  default. Check both languages and light and dark modes.
- Verify that unauthorized requests and forged or incompatible IDs leave
  settings unchanged. Check the audit log after successful changes.
- Upgrade an existing installation with a custom environment selection.
  Test a missing build and recover from broken JavaScript using the override.
- On native and Docker installations, upload a trusted package, preview it
  without executing its code, install, activate, update, roll back, deactivate
  and uninstall. Verify persistence after a restart and panel upgrade.
- Reject tampered, unsigned, oversized and incompatible packages, unsafe
  archives, publisher changes and unauthorized removal. Interrupt an update
  and verify the active version still works. Revoke its key and check fallback.

## Amendment: themes on the appearance page (1.0.8)

The panel-wide theme, theme packages and each user's own choice (ADR 0067) are
on one page, *Settings → Appearance*, with a preview per theme. The menu has no
Themes entry. `GET /admin/themes` redirects there; the management requests keep
their address and permission. The page's `manage` prop is null for users who
may not manage themes.
