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
5. **Treat themes as trusted application code.** Theme JavaScript runs in the
   signed-in browser. Operators will review and build themes with Vite as part
   of deployment. The panel will select a registered build by ID. It will
   provide no browser upload or code editor for executable themes. Operators
   must be able to force the bundled default outside the UI if sign-in breaks.
6. **Version the theme API independently.** Document page data, actions,
   component props, events and slots. Check compatibility before activation.
   Upgrades must preserve custom theme sources. A new page can inherit its
   default view, but changes within an overridden page may require the author
   to update it.
7. **Administrators manage deployed themes under Panel settings → Themes.**
   Use the same authorization as other panel settings. List registered builds
   with their name, ID, version, parent, API compatibility and a static preview
   when supplied. Show which theme is active and explain why an unavailable
   or incompatible choice cannot be activated. Offer **Activate** and
   **Restore default** in English and Turkish. Confirm that the change affects
   everyone, including the sign-in page. Personal appearance preferences and
   [branding](0053-branding.md) remain independent.
8. **Ship both default and Harbor prebuilt** in native releases and matching
   panel and nginx images. Switching between installed builds must work
   without shell access, a rebuild or a service restart. Operators install,
   update and remove custom builds through deployment. The settings page
   never accepts executable uploads or runs a build.

## Selection and recovery

On each change, Laravel must recheck permissions, the registered ID, API
compatibility and required assets before saving. Reject invalid choices
without changing the active theme. Store only the selected ID through
[PanelSettings](0038-panel-settings.md), audit the actor and previous and
new IDs, invalidate shared settings caches and refresh the Inertia asset
version. Reload the initiating browser. Other sessions pick up the change
on their next navigation.

Resolve the theme in this order.

1. An explicit emergency override (`PANEL_THEME_FORCE_DEFAULT=true`) always
   serves default, even when the saved theme breaks sign-in. Explain the
   override on the settings page and allow administrators to restore default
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

This release ships only the default build. The settings page, prebuilt
Harbor and emergency override described in the amendment are planned.

## Acceptance checks for the amendment

- On clean native and Docker installations, preview and activate Harbor,
  verify sign-in and dashboard rendering in a second session, then restore
  default. Check both languages and light and dark modes.
- Verify that unauthorized requests and forged or incompatible IDs leave
  settings unchanged. Check the audit log after successful changes.
- Upgrade an existing installation with a custom environment selection.
  Test a missing build and recover from broken JavaScript using the override.
