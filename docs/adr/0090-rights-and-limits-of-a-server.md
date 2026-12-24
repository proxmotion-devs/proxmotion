# 90. Rights and limits of a server

- **Status:** Accepted (built 2026-12-24)
- **Date:** 2026-12-24
- **Extends:** ADR 0034, 0039, 0045, 0051

## Context

What a server may use is spread over its page: resources copied from the package, limits that follow the
package until the server has its own, slots and the backup schedule. Nobody could see at a glance what
differs from the package.

## Decision

1. The tab *Rights and limits* lists every limit with the server's value, the package's value and whether
   it comes from the package or is custom. Rights to paid apps stay on the *Apps* tab.
2. **Reset to the package** starts the usual change of resources with the package's values. Addresses are
   kept, a smaller disk grows, a larger one stays, and no snapshot or backup is deleted. It needs every
   resource permission, because it sets every resource.
3. *Follow the package* removes the server's own reinstall limit or backup schedule, with the permission
   and the audit entry these already have.

## Consequences

- A server without a package shows everything as custom and cannot be reset.
- The next package change by the billing system may set the resources again, as before.
