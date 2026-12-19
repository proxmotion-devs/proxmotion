# Proxmotion threat model

This model covers the management plane, billing API and guest console. Protect the
confidentiality of infrastructure credentials and customer data, the integrity of
server operations and allocation records, and the availability of the panel and
its workers. Report vulnerabilities through [the security policy](SECURITY.md).

## Trust boundaries

```mermaid
flowchart LR
    A[Admin browser] -->|HTTPS and private Reverb channels| P[Panel and workers]
    B[Billing system] -->|HTTPS bearer API| P
    P -->|Signed events| B
    C[Customer browser] -->|Signed console grant| P
    A -->|WebSocket| X[Console proxy]
    C -->|WebSocket| X
    X -->|Internal ticket and heartbeat API| P
    X -->|Proxmox console WebSocket| H[Proxmox VE]
    P -->|Proxmox HTTPS API| H
    H -->|Guest agent| G[Customer guest]
    P -->|Private service network| D[Redis and MariaDB]
```

| Boundary | Threats and controls |
| --- | --- |
| Browser to panel | Treat requests, URLs and rendered data as untrusted. Fortify authentication, verification, 2FA, CSRF, throttling and server-side policies protect administrator actions. Session data is encrypted by default. Trusted proxy configuration governs forwarded addresses and scheme. Security headers enforce a compatible CSP and observe stricter script restrictions in Report-Only mode. Reverb authorizes private channels through the administrator middleware. |
| Billing system to panel | A stolen token, replayed request or guessed UUID must not grant cross-billing-system access. Authenticate before resource binding, require suitable scopes, apply tenant scoping and rate limits, and use idempotency keys for retried mutations. Billing modules are responsible for verifying their own customer's ownership of a service. |
| Browser to console proxy to panel | Treat every WebSocket origin, frame and ticket as untrusted. Production requires an explicit origin allowlist, and the proxy limits messages and uses a shared secret on its internal panel calls. Only the panel determines the upstream destination and authorizes the console. |
| Panel/proxy to Proxmox VE | Use scoped Proxmox API tokens and verified TLS in production. Token secrets are encrypted in the database and kept out of browser responses. The proxy only receives the upstream material required for an authorized console. A compromised hypervisor can falsify guest observations and controls its guests. |
| Proxmox VE to guest agent | Guest output, files, addresses and script results are untrusted. Guests may be controlled by customers. Provisioning and recipe commands run inside their authorized guest, and network isolation rules restrict lateral access to protected infrastructure. |
| Panel to Redis/MariaDB | Treat the databases, Redis, queues, locks, signing keys, backups and deployment host as trusted infrastructure. Restrict their network exposure and account permissions. Production Compose requires Redis authentication, drops unnecessary container capabilities and imposes resource limits. Protect backups and the installation key separately. |

## Authentication and token lifecycles

- Administrator accounts are staff-only. Passwords, passkeys, TOTP and recovery
  mechanisms are handled through Fortify. Authenticate, verify identity and apply
  the administrator policy before performing sensitive actions. Rotate or revoke
  compromised credentials and invalidate affected sessions.
- Billing API tokens are secrets shown on creation, stored as SHA-256 hashes, and
  checked for revocation, expiry, scopes and any configured IP allowlist on use.
  They are tied to one billing system. See [ADR 0008](docs/adr/0008-billing-api-tokens-and-idempotency.md).
- Console links are signed, valid for 60 seconds and redeemed once. A WebSocket
  ticket is single-use, and the session has a bounded lifetime. Heartbeats
  recheck authorization and token usability. A customer gets console access to
  one guest through the billing system, with no panel account. See
  [ADR 0002](docs/adr/0002-console-websocket-proxy.md).
- Proxmox credentials, the console proxy shared secret, the application key and
  webhook endpoint secrets need restricted storage and rotation. Never disclose
  them in logs, audits, browser data or test evidence. Outgoing webhooks use a
  timestamped HMAC-SHA256 signature. Receivers must verify the signature, reject
  stale timestamps and handle duplicate events. The sender validates and pins
  the destination address to restrict SSRF. See [ADR 0013](docs/adr/0013-webhooks.md).

## Untrusted parsers and security-critical dependencies

| Dependency | Attack surface and review focus |
| --- | --- |
| `ws` | WebSocket handshake, frames and messages from browsers and upstream servers. Keep origin checks, authentication and payload limits in place. |
| `symfony/yaml`, `js-yaml` | Recipe definitions and editor previews. Validate schema and inputs on the server. Bound archive entries and expanded YAML nodes, depth and bytes. Reject unsafe paths and malformed definitions. |
| `web-auth/webauthn-lib`, `@simplewebauthn/browser` | Passkey registration and assertions. Preserve challenge, origin, relying-party and credential verification. |
| `dompurify` | Sanitization of browser-rendered HTML in UI dependencies. Keep untrusted markup on safe rendering paths and review any changes to sanitization. |

Pin dependencies in the lockfiles, review advisories and update affected packages.
Exercise the PHP, frontend, proxy and installation checks when changing these
surfaces. See [the lab verification backlog](docs/guides/test-backlog.md).

## Core invariants

- Only staff use the administrator panel. Billing tokens and customer console
  grants cannot become administrator sessions or reach another billing system's
  servers, tasks or secrets.
- Check VM identity before operations and console access. The panel database
  is the source of truth for ownership and reservations. Drift is reported and
  must not cause automatic deletion of unrelated VMs.
- Schedule infrastructure mutations through authorized, idempotent queue tasks.
  Per-server task exclusion and transactional reservations prevent overlapping
  mutations, duplicate VMIDs, IP addresses and NAT ports. Preserve reservations
  while uncertain hypervisor operations settle.
- Keep privileged management traffic and credentials away from guests. Guest
  scripts and app recipes are intentionally privileged inside the selected guest,
  so administrators must trust the code they publish. Imported definitions and
  guest results remain untrusted data at the panel boundary.
- A compromise of the deployment host, administrator, Proxmox host or trusted
  theme/recipe publisher can have broad consequences. Network separation,
  least-privilege credentials, updates and recovery of protected backups remain
  operator responsibilities. See [ADR 0034](docs/adr/0034-guest-isolation.md) and
  [the Docker installation guide](docs/guides/docker-install.md).
