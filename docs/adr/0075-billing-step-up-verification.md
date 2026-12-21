# 75. Extra verification for sensitive customer actions in billing modules

- **Status:** Proposed
- **Date:** 2026-12-21
- **Brief:** [master roadmap #209](https://github.com/proxmotion-devs/proxmotion/issues/209), design work for 1.0.8.

## Context

A signed-in billing session currently suffices to ask for operations that
destroy data or change access to a VPS. A confirmation dialog explains the
effect but does not verify the person again. Customers have no panel
accounts, so their extra verification belongs in WHMCS and WISECP, not in
the panel's staff authentication or API.

## Decision

### 1. Operations covered

Require extra verification for customer-initiated:

- reinstall and any rebuild that replaces a disk;
- backup restore and snapshot rollback;
- root/administrator password changes or resets;
- deletion of snapshots, backups or exported recovery copies;
- SSH-key replacement/removal, firewall replacement or a policy that can
  remove access, and primary-address replacement where offered;
- app uninstall, upgrade and recipe actions marked destructive or changing
  credentials, including VPN-client revocation;
- forced stop/reboot, and termination if a module later exposes it;
- issuing a backup download link ([ADR 0074](0074-customer-backups.md)),
  because the disk contains credentials and private customer data.

Ordinary reads and on-demand backup creation need no extra challenge.
Existing destructive-action wording and hostname confirmations remain.
The panel's staff permissions and fresh confirmations of
[ADR 0067](0067-roles-resource-scopes-and-audit-trail.md) and the host-agent
boundary of [ADR 0072](0072-host-agent.md) are independent.

### 2. Baseline: emailed one-time code

The module sends a code through the billing system's own mail facility
and template to the customer's established account email. The request
cannot choose a recipient. It never uses the panel mailer or sends the
code to Proxmotion. If the address is unverified or mail fails, the action
does not proceed; use the billing system's account-recovery procedure.
Changing the account email invalidates outstanding challenges.

Generate an eight-digit code with the platform's secure random source.
Keep only a protected verifier in server-side module storage, with
challenge uuid, customer/user id, session identity, service id, operation,
canonical parameter digest, expiry and attempt count. Use a server-side
secret for the verifier so a leaked row does not reveal a low-entropy code.
The challenge expires after five minutes, allows five attempts and is
single-use. Bind it to the exact destructive inputs, not merely the action
name: selecting another backup or changing a password requires a new
challenge. Store no plaintext password in the challenge; bind sensitive
inputs with a keyed digest and discard temporary values promptly.

The confirmation POST checks login, service ownership, CSRF, session,
expiry, parameters and code, and consumes authorization atomically before
calling the panel API. No GET or alternate module handler may perform the
action without that gate. Resending invalidates the preceding code, with
a 60-second cooldown and at most five sends per customer/service per hour,
plus session and address rate limits. Attempts and limits are server-side,
shared between workers; clearing a browser cookie cannot reset them.

After consumption, keep a short-lived operation receipt containing the
parameter digest and API idempotency key. A transport retry uses that same
receipt and key; it cannot authorize another operation. A new operation or
changed input needs another challenge. Recheck ownership and service state
before dispatch even after a correct code. Do not store a general-purpose
"verified for the session" flag.

### 3. WHMCS and WISECP integration

Implement independent adapters in `proxmotion-WHMCS` and
`proxmotion-WISECP` (ADR 0056), using each platform's authenticated identity,
mail templates, CSRF mechanism and persistent module storage. Keep WHMCS's
PHP 7.2 compatibility. Add English and Turkish challenge, expiry, retry and
failure text in the modules' language files. The panel's `lang/tr.json`
does not become a billing-module translation source.

Using the customer's existing WHMCS 2FA instead of an email code is
**to be verified on a real WHMCS**. A 2FA-enabled flag or an old login-time
2FA check is insufficient: the module needs a supported way to obtain a
fresh, action-bound verification without reading or handling the customer's
2FA secret. Until that integration is verified, use the email baseline.
WISECP's mail hooks, identity and challenge UI also need real-platform
verification. Failure to find a supported hook must not silently skip the
challenge. Email verifies control of the mailbox; it is not an independent
factor when the mailbox and billing session are both compromised.

Administrative provisioning, cron, webhooks and staff actions retain their
existing billing-platform authorization. They cannot call a customer
handler to bypass the challenge; customer-triggered platform callbacks such
as password change must carry the module's operation receipt. Classify
each entry point and test the boundary before release.

### 4. Audit, cleanup and API boundary

The billing system records challenge requested, delivery failed, refused,
expired, verified and action dispatched, with actor/service/action ids,
time and result. Never log the code, verifier, digest of sensitive inputs,
password, API token or download link. Retain challenge state for its short
validity and retry receipt lifetime (at most 24 hours), then prune it.
Retain sanitized security events under the billing platform's audit policy.
Generic verification failures do not disclose whether another account or
service exists.

The panel API is **unchanged**: no customer code, verification header,
account or new scope. Its existing token isolation, state checks,
idempotency and audit entries still apply. A direct API client is not
protected by this module-only measure, and a compromised billing token
remains a separate risk. Panel failures can be correlated with
[ADR 0073](0073-error-center.md) by safe request/task ids without forwarding
challenge material.

## Consequences

- Customers perform an extra step for sensitive actions. Mail failure
  blocks those actions rather than reducing verification.
- Both module repositories need tests for expiry, brute-force limits,
  resend, concurrent redemption, changed inputs, ownership/CSRF failures,
  alternate entry points and idempotent transport retries.
- No real WHMCS or WISECP verification is claimed. Existing WHMCS 2FA
  reuse remains an explicit release investigation, not a promised feature.
