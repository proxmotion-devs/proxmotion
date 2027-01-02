# ADR 0109 — Optional panel extensions

- **Status** Accepted for 1.1.0-beta.12 on 2026-12-28. That beta has the decisions, the manifest, the
  separate process and the check for authors; 1.1.0-beta.13 has packages (§7) and
  1.1.0-beta.14 the Extension Center (§8). The lifecycle, trust, integration and recovery follow in betas 15
  to 18, each in a section added here.

## 1. What an extension is

An extension reads one kind of device next to the panel, such as a server's management controller or a
NAS, and reports what it found. The first two are IPMI and QNAP. An extension reads; it never changes a
Proxmox server, a customer's VPS or billing. App recipes (ADR 0042) run inside a VPS and billing modules
(ADR 0056) on the billing server: neither is an extension.

Extensions are optional. The panel provisions servers the same way with none installed, with one that
fails, and with a device that does not answer.

## 2. The extension decides, the panel acts

An extension is a directory with `extension.json` and PHP classes under `src/`. The manifest names the
publisher, the version, the extension API it needs, the settings of a device, and **every request the
extension may send**, for example `GET /redfish/v1/*`. A `POST` names its exact path, because some
devices sign in that way. The administrator sees this list before anything is installed.

`collect(Device): Observation` is the only function the panel calls. It gets the settings, the state it
returned last time and the time. It returns the device's identity, measured values, parts with their
health, and a new state. Whatever it wants from the device it asks the panel for.

The panel stores the results in its own tables and draws them with its own components. Extensions bring no
database migrations, no routes and no JavaScript, so they look the same in every theme and a removed
extension leaves nothing running. Labels are English with translations in the package.

## 3. What keeps an extension in its place

The first line is trust: only packages signed by a publisher the administrator accepted can be installed
(beta.16). The second line limits what a faulty or malicious extension reaches:

- It runs in a **process of its own**, started for one reading and ended after it, never inside the web
  server or the queue worker. The process has no `php.ini`, no shared PHP extensions, an empty
  environment, 64 MB of memory and a time limit.
- Only the PHP functions listed in `ExtensionProcess::FUNCTIONS` exist in it. The list is an allow-list:
  a function that a newer PHP adds is missing until someone adds it. The Linux launcher additionally
  restricts file reads to package sources and the PHP executable and system libraries, with no
  writes. Seccomp permits only the interpreter's necessary system calls and denies networking,
  process creation and other process access. Packages are also installed read-only and compared
  with their signature before each run (beta.13).
- **The panel sends the requests**, and only those the manifest lists, to the address the administrator
  entered. That address is looked up once per reading and may not be the panel itself, link-local or a
  metadata service. Redirects and proxies are off, an answer may have 4 MB, and there are at most 300
  requests per reading.
- **The extension never sees the credentials.** It writes `Device::secret('password')`, a placeholder
  that the panel replaces while sending. The device itself can still echo a password into an answer; an
  extension could then return it in its observation. Accounts for monitoring should therefore be
  read-only.
- Management controllers usually have certificates of their own. A device is trusted by its public key
  instead of by an authority when the administrator pinned one. Certificate checks are never just off.
- The panel does not offer DHE ciphers to devices (`DeviceHandler::CIPHERS`): an iDRAC8 with firmware
  2.60.60.60 chooses DHE with a 1024-bit group, which OpenSSL refuses, though it can do better. OpenSSL's
  security level stays as it is. Such a device then uses an RSA key exchange without forward secrecy, so
  newer firmware is still the better answer.

These limits are not a virtual machine: a flaw in PHP itself could break them, and the process runs as the
same system user as the panel. That is why an extension still has to come from a trusted publisher. A
container or a system user per extension would be stronger, but the native install and the containers give
the panel no right to create either, and giving it that right would cost more than it protects.

## 4. Results are input

`Observation::check()` accepts known units and kinds of parts, finite numbers and texts of limited length,
at most 500 of each, and 64 KB of state. Anything else fails the reading. A value the device does not
report is left out; zero means zero.

A failed reading is one of four: `unreachable` (no answer), `denied` (user name or password refused),
`failed` (the extension explains why), `crashed` (the extension is broken, too slow or answered nonsense).
Only the last one is the extension's fault, so the panel can tell a broken NAS from a broken extension.

## 5. Compatibility

`api` in the manifest is the version of this contract, now `1.0`. A panel runs extensions of the same
major version that need no newer minor version. A minor version only adds; a changed meaning is a new
major version.

An extension may name the seconds to wait for one answer (20 when it does not, at most 120, never past its own
`timeout_seconds`): an IMM2 takes a minute for the page of its temperatures.

HTTP is the only protocol of API 1.0. SNMP, which the QNAP plan prefers, needs a PHP extension that the
installs do not have; it is decided with that extension (beta.23).

## 6. Not chosen

- **Laravel packages inside the panel**, the usual way for PHP applications: one line of an extension
  could read `APP_KEY` and every Proxmox token, and a fatal error would take the panel down.
- **A container per extension:** the panel would need the Docker socket, which is root on the host.
- **WebAssembly or another language runtime:** a new dependency for both install paths, and authors would
  lose PHP.

## 7. Packages

An extension travels as one `.proxext` file, a zip with the extension, `package.json` and `package.sig`.
`package.json` holds the publisher's public key and the SHA-256 of every file; `package.sig` is the Ed25519
signature of it. A package for the catalog may leave both the key and the signature out (§13). A purpose text is signed in front, so the signature of a theme or a release made with the
same key does not fit an extension.

- The package carries its own key. A right signature therefore only says that the files are the ones this key
  signed. Whether the key belongs to a trusted publisher is decided on installation (beta.16).
- Only known paths are accepted: the manifest, `src/` classes, `lang/`, `icon.png`, the readme, the changelog
  and the licence. An entry with any other name refuses the whole package, and nothing is written before
  every check has passed. A package has at most 300 files, 1 MiB each and 8 MiB together.
- The same source and key give the same bytes, so a build can be repeated and compared.
- An installed version lies in `storage/app/private/extensions/<id>@<version>` with read-only files and
  directories. Its files are compared with the signature before every run. A changed file stops the
  extension; it does not run with a warning.
- A version is never replaced. A change needs a higher version.

The manifest also names a category, a home page, release notes, the panel versions it was made for and other
extensions it needs. The last two are ranges like `>=1.1.0 <2.0.0`; a beta or release candidate counts as the
version it leads to. There is no separate list of permissions: what an extension may do is exactly its
`requests` and `connection`.

## 8. The Extension Center

*Extensions* lists what is installed, with its publisher, category, state and everything the manifest says,
and installs packages from the administrator's computer.

- Choosing a file only shows it: what it is, who signed it, the exact requests it may send and what stops it
  (another panel version, a missing extension, an extension already installed). The installation sends the
  same file again with the digest that was shown; another file is refused.
- `extensions.view` opens the page and `extensions.manage` changes it. Both are global, so administrators
  with a limited scope never get them. Every change needs a password confirmed lately and is audited.
- The first package of a publisher's key is accepted by an Owner only, who is told to compare the fingerprint
  with the publisher's website. Later packages of the same key can be installed by everyone with the
  permission. An installed extension belongs to its key for good.
- The database keeps the signed package itself (`extension_versions.package`). Panel backups therefore carry
  extensions, and missing files, on a second host or after a restore, are written again from the package.
  Changed files are never overwritten on their own: the extension shows *Damaged* until an administrator
  presses *Write the files again*.
- An extension others need cannot be uninstalled.

Extensions can also be downloaded from the signed catalog (§10).

## 9. Devices and the lifecycle

An extension has devices. An administrator with `extensions.manage` adds them on the page of the extension:
an address, a port, a sign-in, the settings the manifest declares and optionally the node or location the
device belongs to.

- **Reading.** `extensions:collect` runs every minute and reads the devices that are due, each at the interval
  of its manifest. At most four runs work next to each other, so a slow device holds up only its own run. A
  device is claimed before it is read. When it was changed, paused or deleted meanwhile, or its extension was
  updated, disabled or uninstalled, the result is dropped.
- **Failures.** A failed reading leaves the last good one in place and says why. After a refused sign-in the
  device is asked again after an hour, or its interval if that is longer: asking every minute could lock the account.
- **Credentials.** User name and password are encrypted and go only to the device they were entered for. The
  password is never sent to the browser, the user name only to administrators who may change devices. When the address, port or key changes, the password has to be entered again. The
  activity log names changed fields, never their values.
- **Certificates.** *Get it from the device* shows the certificate a device presents. It is used only after an
  administrator accepts it, and another key at the device then stops the reading.
- **History.** Every figure is kept for 30 days as it was read, and as hourly and daily averages with the lowest
  and highest value for 760 days. A gap stays a gap.
- **Update.** A newer package signed with the same key replaces the installed version. Before that the page
  shows which requests are new and whether it connects in another way. Devices, settings and history stay. A
  setting that no longer fits falls back to its default, and a missing required one is named on the device.
- **Disable.** Nothing is read while an extension is disabled. Everything is kept.
- **Uninstall.** The files, packages and saved sign-ins go; the devices are paused and their history stays. An
  installation of the same extension with the same key takes them over, and each one is enabled again with its
  password. *Delete history* removes them for good, after the key of the extension was typed.
- **Scope.** A device belongs to its node, else to its location. Administrators with a limited scope see only the
  devices in it. `extensions.view` and `extensions.manage` are global, so this matters for later parts of the panel.

Nothing here sends a device anything but the requests of the manifest. Removing a device or an extension never
changes a device.

## 10. Trust and the catalog

A signature says which key made a package. These rules say whether that key may bring code into the panel:

| Trust | What it means | Who may install |
|---|---|---|
| Approved | The catalog lists exactly this package | `extensions.manage` |
| Trusted | An Owner trusts the publisher's key | `extensions.manage` |
| Verified | The catalog names the owner of the key, but not this package | An Owner, who then trusts the publisher |
| Unknown | Nothing is known of the key | An Owner, who then trusts the publisher |
| Withdrawn | An Owner no longer trusts the key | Nobody |
| Revoked | The catalog revoked the key or this package | Nobody |

- **Catalog.** `extensions/catalog.json` in this repository lists verified publishers, approved versions with the
  digest and address of their packages, and what was revoked. The workflow `extension-catalog.yml` signs it with the
  release key and publishes it under the tag `extension-catalog`. The signature has a namespace of its own, so it
  never fits a release. `extensions:catalog` downloads it once a day at 04:30. Nothing about the panel is sent.
- **Old lists.** The panel keeps the last good list. A failed download, a wrong signature or a list older than the
  stored one changes nothing: an old list could hide a revocation.
- **Packages.** The panel downloads an approved package from a GitHub release and installs it only when its digest is
  the listed one. It passes the same checks and the same page as an uploaded one.
- **Names.** A package that uses the name of a verified publisher without its key is refused.
- **Updates.** Trust in a publisher does not cover new powers. When a newer version may send new requests or connects
  in another way, the administrator has to agree again; the activity log keeps the new requests.
  The agreement counts only for the installed version it was compared with. A version that gives up encryption gets
  no saved sign-in: they are deleted, and the devices wait until someone enters them again.
- **Stopping.** What is withdrawn or revoked reads nothing from then on, and the result of a reading that runs
  is dropped. Trust that is given back is what it was before the withdrawal. Files, devices, settings and history stay. `PROXMOTION_EXTENSION_CATALOG=false` switches
  the catalog off, and with it approvals and revocations.

## 11. Integration

The inventory, the dashboard, the bell, the node page and the reports read the same scoped device records.
Opening a page never starts a reading. The collector saves the package translations of the labels and problems
it found so that these pages need neither the extension files nor a connection to the device.

- *Devices*, the dashboard card and the bell require `extensions.view`. The inventory and the health counts
  include paused devices with their last known health. The bell and the five devices shown for attention
  cover only monitored devices. A failed attempt counts straight away, even if the last reading was healthy.
  The bell uses the same per-administrator dismissal as the other items.
- Anyone who can open a node can see its *Hardware*. Only administrators with `extensions.view` get the
  links. The summary lists the parts outside *Healthy*, their problems and the first six figures. Connection
  fields, settings, part details and reading errors stay out of it.
- The *Devices* report follows the report and CSV permissions. It lists the inventory and the figures from
  the latest successful reading separately. The status describes the latest attempt.
- *System health* counts monitored devices more than three manifest intervals past their next scheduled
  attempt. A sign-in backoff therefore moves the deadline too. A live claim is already being handled.
  Without monitored devices the check is unknown.

### Notifications

`device_unhealthy` has two independent lasting states per device. A worsening to warning or critical opens
or escalates the health notice. Only a healthy reading ends it. Unknown leaves the last known state alone.
Three consecutive failed attempts open the reading notice. The next answer ends it even if a part still
needs attention. There are no reminders. Pausing or removing the device, disabling the extension or
uninstalling it closes both silently and cancels pending messages.

The reader records each transition under the same row lock and in the same transaction as the accepted
reading and its history. The pending list holds the cause, severity and affected part labels. After commit
a second transaction locks the device, raises or resolves its notices and clears the list together.
A failure here leaves the reading intact. Each run of `extensions:collect` retries pending transitions
before looking for due devices, so a crash between transactions cannot skip or repeat a transition.

For this event the panel queues messages before the second commit. A worker checks the delivery row with
a locking read, waiting for the transaction to finish. A job left behind by a rollback has no delivery
and sends nothing. Once a mail server or chat has accepted a message, retries after a lost acknowledgement
have the same limitations as other notifications (ADR 0096).

## 12. Recovery (1.1.0-beta.18)

- **Going back.** The panel keeps the package of the version an update replaced. *Go back to version …* returns
  to it. The files are written from that package and checked against its signature first, so a damaged package
  leaves the current version running. The newer version is then deleted, which lets it be installed again.
  Nothing of the newer version is read, so this also gets rid of one that is damaged or that the panel cannot
  read. It is refused when the older version does not fit the panel, was revoked, or breaks another extension.
- **Devices.** They stay with their settings and history. What `remember()` kept is deleted, since only the newer
  version is known to understand it. If the older version connects without encryption, the sign-ins are
  deleted and the devices paused, as for an update that does this.
- **A database is never migrated by an extension**, so there is no schema to take back. Values in the settings are
  read through the manifest that runs: unknown ones are left out, those that do not fit become the default.
- **Before a panel upgrade** *Updates* names the installed extensions that were not made for the chosen version,
  and the versions of the catalog that were. This is only a warning, also for upgrades from the page: an
  extension that does not fit stops reading and the panel runs without it, and it must never keep a security
  fix from being installed. `proxmotion:upgrade` names them again once it is done, and never fails because of them.
- **After restoring a panel backup** or moving to another host the files are missing. They are written again from
  the packages in the database at the next reading (§8), without a download.

## 13. Packages without a signature (1.1.0-beta.20)

The maintainers decided on 2026-12-29 that extensions of the catalog need no key of their own. The catalog is signed
already and names the SHA-256 of the list in `package.json`, which names every file. A second signature on the
package would prove nothing more, and its key would be one more secret to keep and to lose.

- **Who vouches.** A package without `package.sig` and `public_key` installs only while the signed catalog lists exactly
  its digest. Nobody else can accept it, an Owner included: without the catalog nothing says where it comes from.
  That the code is public does not say that a downloaded file was made from it.
- **What stays.** The files are compared with the list before every run, and the digest with the one that was installed.
  Packages of publishers outside the catalog keep their signature (§7, §10), and a package that names a key must be
  signed with it.
- **The catalog.** A publisher may be listed without a key. A package that carries a key and uses that name is refused.
- **Updates.** An extension installed without a key is updated only by a package without one, so again only by the catalog.
  Moving to a signed package later means uninstalling it and deleting its history.
- **Stopping.** The catalog revokes the digest of a version. There is no publisher to distrust under *Publishers*; an
  administrator disables or uninstalls the extension.
- **The cost.** The catalog's key, which also signs releases, is now the only thing that protects these packages. It is held
  as a secret of the repository's workflows. Releases of the panel depend on the same key.
- **Older betas** refuse a catalog that lists a publisher without a key and keep the list they have.

## 14. Devices without a documented interface (1.1.0-beta.21)

IBM IMM2 has no Redfish and an extension speaks only HTTP(S), so IPMI and SNMP are out of reach. The hardware
monitor reads it through its web interface, which IBM does not document.

- **Only what is known.** The reader uses the two answers that published clients of real devices read: the health of
  each group of parts, and the disks. Temperatures, power, energy and serial numbers are not claimed.
  Since 0.4.0 also the power, temperatures, fans and power supplies, in the form an x3650 M4 showed in its web interface
  on 2026-12-29. Whatever answers in another form is left out, and *Reading* says that parts are missing.
- **Asked before signing in.** The public sign-in page has to be an IMM2's. Other controllers have a sign-in at the same
  path with few sessions, and a password must not be spent there.
- **Two more headers.** Such pages may refuse a request without a `Referer` of their own or without the token `ST2` of the
  session. An extension may now set both. It does not know the device's address and must not name another, so a
  `Referer` is only a path, without placeholders, and the panel puts the device's address in front.
- **The table of models** in the extension's README names the source of every row and says that none was tested on a
  real device.

## 15. Limits and event logs (1.1.0-beta.22)

- **Limits belong to the panel.** Administrators with `extensions.manage` set up to four limits for a figure: critical and
  warning, low and high. The extension does not know them. They are stored with the device and survive updates, a
  rollback and a new address.
- **They only worsen health.** The health of a device is the worst of its parts and of the figures beyond a limit, so alerts,
  recovery, the bell and *Devices* need nothing of their own. A limit cannot hide what the device reports.
- **Recovery has a margin.** A problem ends once the figure is 3 % of the limit back inside. A figure that is gone, or changed
  its unit, keeps its problem: silence is not recovery.
- **Judged with the reading.** The check runs under the lock that stores the reading. The panel does not judge old figures
  again when limits change; it reads the device soon instead.
- **The event log is text of the device.** An extension sends at most 50 entries with a time, a severity and a message. They
  replace those of the reading before, the panel keeps no history of its own, and the host, user name and secrets are
  removed from them like from other texts. They never change the health: a log keeps old faults long after their repair.
- **What the hardware monitor reads.** One log per controller, the one about the hardware (SEL, IML), every 15 minutes at
  most. Logs of sign-ins and configuration changes are left out, as they are long and name people.

## 16. Storages, availability and who looks after a device (1.1.0-beta.23)

- **The panel relates devices to storages, the extension does not.** A NAS cannot know what Proxmox calls it. An NFS or SMB
  storage belongs to a device when both use the same address; host names are compared without case, IP addresses by value.
  The panel never resolves a name for this, so the answer does not change with DNS.
- **Other addresses are ticked by hand.** A NAS with a second card or a name in one place and an address in the other is
  chosen on the page of the device. The choice is stored, the relation by address is worked out each time.
- **The relation is shown, not judged.** An unreachable NAS does not change the health of a storage, nor the other way
  round. Both are measured separately; naming what an outage affects is a later step.
- **Availability is the share of answered readings.** A device that does not answer counts as missed. A refused sign-in and
  a faulty extension are not counted, as they say nothing about whether the device is up. Nothing is recorded while a device is
  paused or the panel is off, so this is what the panel saw, not a service level.
- It is stored with the figures as `panel.answered`; keys that start with `panel.` are refused from extensions.
- **One administrator is responsible.** The name appears on the page and in notifications. It grants nothing and changes
  no recipient. Whoever is deleted leaves the field empty, whoever is disabled stays until it is changed.

## 17. Missing, not read and not supported (1.1.0-beta.24)

The panel shows what the last good reading held, so a disk that fell out of a NAS simply vanished from the page.

- **The extension decides what is missing, not the panel.** Only it can tell a complete answer without the disk from an
  answer that did not come. It keeps the parts it knows with `remember()`; the contract did not change.
- **Missing** is a part a complete answer no longer lists. It stays as a warning with the time it went missing, for 7 days:
  long enough to be seen, short enough that a disk taken out on purpose does not warn for ever. A disk with the same serial
  number in another bay, or another disk in the same bay, is not missing.
- **Not read** keeps the part as *Unknown* with the time of its last reading. A known warning or fault counts for one more
  day, so a failing disk does not look better because the NAS was busy.
- **Not supported** is named once, under *Reading*, and changes no health.
- **Numbers QNAP does not document are not guessed.** Volume states another open-source client was tried with are used, the
  rest is a warning with its code. A storage pool with an unknown number is *Unknown*, not a warning.


## Kernel isolation (PHP 8.3–8.5 and later)

PHP's removed disable_classes directive cannot constrain internal class
methods. The trusted Python launcher applies Linux Landlock filesystem
rules (ABI 3 or newer) and a libseccomp syscall allowlist before execing
PHP with an empty environment and just the three protocol descriptors.
No privileges, Docker socket, new user or container are needed. Package
sources and the PHP executable and system libraries are readable.
Package writes, reads of panel data and configuration, direct networking,
process creation and access to other processes are denied at the kernel
boundary. The existing PHP function allowlist and open_basedir remain
additional controls. The panel broker still enforces device and
administrator resource permissions.

The supported Linux x86-64 and arm64 hosts need an enabled Landlock LSM,
seccomp and Python 3 with libseccomp2. The Docker images and native install
dependencies include them. An unsupported kernel, unavailable launcher
or failed setup refuses the extension run before executing its PHP.
There is no unrestricted fallback. Core panel operation is independent
of extensions. Kernel isolation is not a substitute for publisher trust
or timely operating-system and PHP updates.

Tests invoke the actual launcher with normal PHP functions available and
temporary fixtures to verify the kernel independently blocks external
file reads, package writes, socket creation and child processes.
