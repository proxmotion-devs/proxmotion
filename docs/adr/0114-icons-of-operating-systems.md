# ADR 0114 — Icons of operating systems and OS templates

- **Status** Accepted for 1.1.0-beta.28 on 2026-12-29 (issue #502).

Lists, the server wizard and billing systems name an OS template with text only. Administrators know a system faster by its
icon, and customers expect one when they choose a system.

## Decision

1. **Systems and OS templates have an icon each**, in two nullable columns: `icon_source` (`preset`, `upload` or `url`) and
   `icon_value` (the key, the stored file's name or the address). Both null means: not chosen here.
2. **The first one found is shown** (`Domain/Infrastructure/OsIcons`): the template's own, its system's, the built-in icon of
   the distribution (by the system's slug; every Windows system gets the Windows one), else a generic symbol of the page. The
   built-in icon is also sent as `fallback`: a page shows it when a picture cannot be loaded.
3. **Built-in icons** are files in `public/images/os`, shapes from Simple Icons or drawn for the panel, with their licences in
   `NOTICE.md` there.
4. **Uploads** are SVG, PNG or WebP up to 512 KB. PNG and WebP lose their metadata without being decoded (ADR 0053). An SVG is
   built again from an allow-list of drawing elements and attributes (`Support/Images/SvgSanitizer`): scripts, event
   handlers, `foreignObject`, animations, embedded pictures, links, comments, entities and CSS that loads something are left
   out. Branding still takes no SVG.
5. **Files are public under a random name** (`GET /os-icons/{file}`), like branding images, because billing systems show them
   to customers. They are served with `nosniff` and a policy that runs and loads nothing. A replaced or no longer used file
   is deleted once the change is stored. Panel backups hold the directory.
6. **An address must be HTTPS.** The browser loads it, never the panel, so it cannot be used to reach the panel's network.
   Pages ask for it without a referrer. The panel's content policy allows pictures from any HTTPS site for this. The form says
   that this site learns the addresses of everyone who sees the icon.
7. **The billing API** gives `icon_url` with each OS template, an absolute address or null.

## Not chosen

- **Loading an address once and keeping a copy.** It would let the panel request any address an administrator types.
- **Icons per version.** A template's own icon covers it.

## Consequences

- A broken address shows the built-in icon in the panel. A billing module must handle it itself.
- LXC templates use no icon yet.
