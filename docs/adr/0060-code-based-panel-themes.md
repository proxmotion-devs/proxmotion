# 60. Code-based panel themes

- **Status:** Accepted
- **Date:** 2026-12-13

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

## Implementation

[Theme API 1.0](../guides/panel-themes.md) uses a Vite build per theme and
`PANEL_THEME` to select a registered build. Default ships independently for
recovery. Harbor demonstrates wrapping sign-in, dashboard and server details
and replacing a heading inside inherited pages. The production Dockerfile
accepts `CUSTOM_THEME` for the panel, nginx and native release targets.
Keep custom sources in a separate checkout across upgrades.
