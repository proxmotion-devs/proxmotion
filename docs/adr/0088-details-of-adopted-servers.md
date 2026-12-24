# 88. Details of adopted servers

- **Status:** Accepted (built 2026-12-24)
- **Date:** 2026-12-24
- **Extends:** ADR 0007 (billing only), ADR 0076 (network cards per network)

## Context

Adopting a VM recorded its resources, a package and some addresses. The panel did not know which system
the VM runs, so it took every adopted server for Linux: a password reset of a Windows VM asked for `root`,
and the default firewall rule opened SSH instead of RDP. No app was offered. The administrator could not
record the password either, and the primary address was whichever came first in the pool.

## Decision

1. The adoption form asks for the **operating system**: one of the OS templates, inactive ones included, or
   none. It becomes the server's `os_template_id`, as if it had been created from it. Nothing is installed.
   A template of the other platform than the VM's OS type on Proxmox (`ostype`) is refused.
2. Without a template, `servers.adopted_platform` keeps whether `ostype` means Windows or Linux.
   `Server::platform()` reads the template first, then this column.
3. The **current password** is optional. It is stored encrypted like any root password, with
   `root_password_unverified`, and never tried or set. The billing system's one-time fetch does not hand it
   out. Any password the panel sets later clears the mark.
4. The **addresses** are chosen from the free addresses of the pools, only those of the chosen network
   model. Their order counts: the first of each IP version is the primary one.
5. A password shown on a server page hides itself after a minute.

The administrator chooses everything from lists. The panel does not suggest addresses or a system.

## Consequences

- Adoption still changes nothing on Proxmox.
- A server adopted earlier keeps `adopted_platform` empty and counts as Linux, as before. Reinstalling it
  from a template settles its system.
- An IPv6 address can only be chosen when its pool already lists it.
