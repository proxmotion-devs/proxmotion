# 86. An address of its own for backup downloads

- **Status:** Accepted (built 2026-12-23)
- **Date:** 2026-12-23
- **Extends:** ADR 0074 (customer backups), ADR 0080 (panel access by address)

## Context

A customer's download link led to the panel's own address. Providers want to keep that address
to themselves, and to give long downloads a name, a line or a proxy of their own.

## Decision

1. *Panel settings → Backups → Address for downloads* takes another host name. Links then read
   `https://mirror.example.com/<server>/<backup>?expires=…&nonce=…&signature=…`, both UUIDs.
   Without it they have the same path on the panel's address.
2. **The address serves only downloads.** Every other path answers 404 there, the sign-in page
   and the API included (`DownloadAddress`).
3. The rules of a link stay: signed, single use, 60 seconds to open. The path alone gives
   nothing. The signature leaves out the host, so a proxy may rename it, and covers the path.
4. It is a name of the same panel, not another program: the web server or proxy in front passes
   it on. `install.sh --download-domain` sets it up on native installs, with its certificate.
5. The panel's list of allowed addresses (ADR 0080) does not apply to downloads, as before.

## Consequences

- A fixed address without a signature, as on public mirrors, is not offered: whoever learned it
  could fetch a customer's whole disk.
- The name must point to the panel before it is saved, or customers' links lead nowhere.
