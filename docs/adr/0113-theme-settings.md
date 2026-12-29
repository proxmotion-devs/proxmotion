# ADR 0113 — Settings of a theme

- **Status** Accepted for 1.1.0-beta.27 on 2026-12-29 (issue #501).

Each administrator may choose a theme (ADR 0067), but not adjust it. A wish such as "the everyday tasks of a server at the
side, not in a card" needed a theme of its own.

## Decision

1. **A theme declares its settings** in the optional list `settings` of its `theme.json`: `select`, `segmented`, `boolean`,
   `color`, `number`, `range` or `text`, with a key, a label and a default. The build merges the lists along the parents:
   an entry with a known key changes the parent's fields, `"removed": true` drops it, any other key adds a setting. A theme
   without the list gets its parents' settings. This is Theme API **1.3**; themes made for 1.0 to 1.2 build unchanged.
2. **The panel renders the form**, under *Settings → Appearance*. A theme supplies data, not code. Its texts are keys of the
   panel's translations or a map of languages.
3. **Values belong to one administrator and one theme** (`users.theme_settings`, by the theme's ID without the version of its
   package). Only values that differ from the default are kept, so a later default of the theme reaches everyone who did
   not choose otherwise. Changing back to a theme finds the values again.
4. **A value reaches a page in two ways.** A setting with a `cssVar` sets that custom property, in the root view before the
   first paint and in the open page after saving. Every setting is readable with `useThemeSetting(key, fallback)`.
   Branding is written after the settings, so the panel's colour keeps winning over a theme's.
5. **Nothing unchecked reaches CSS.** Definitions are checked at build time, when a package is inspected and when they are
   read; one malformed entry disables the whole list. Property names, units and option values follow fixed patterns,
   colours are `#rrggbb`, numbers are numbers, and `text` can never have a `cssVar`. A saved value is checked again on every
   page, so one that an update no longer allows falls back to the default.
6. Guests see the theme's defaults. Changes are audited as `user.theme_settings_changed` with the theme and the names of the
   settings.

The bundled themes offer *Rounded corners*. Default and Harbor also offer *Actions of a server*: buttons inside a card, or a
dock beside the content that stays in view on every tab. Below 1280 px the dock becomes a card on *Overview*.

## Not chosen

- **Settings for the whole panel.** The issue asks for a personal choice; the panel-wide look is *Branding*.
- **Free CSS.** It could hide warnings or load outside resources.
