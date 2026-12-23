# 84. Copies of backups on Windows and NAS shares (SMB)

- **Status:** Accepted (built 2026-12-23)
- **Date:** 2026-12-23
- **Extends:** ADR 0068 (panel backups), ADR 0074 (copies of server backups), ADR 0081 (connections)

## Context

Many providers keep backups on a QNAP or Synology NAS or on a Windows file server.
Those speak SMB. SFTP is off by default on a NAS and missing on most Windows servers.
Proxmox can write its backups to such a share itself (storage type *SMB/CIFS*), but the
panel could then read them only through a share mounted on its own host.

## Decision

1. **The PHP extension `smbclient`** (libsmbclient, BSD-2-Clause; Samba's library is
   GPL-3.0, both compatible with AGPL-3.0). It reads and writes at an offset, which
   copies in parts need. The command `smbclient` can only send whole files and would need
   a shell. Mounting from the panel would need root.
2. **Shares serve in three places:** as reader of a storage (`reader` `smb`, the share
   Proxmox writes to), as target of copies of server backups, and as target of panel backups.
3. **The extension is optional.** The images and the installer bring it, also to existing
   installs at their next upgrade. Without it, only saving a share is refused, with the reason.
4. **The address is resolved and checked once, then used as a number,** as for SFTP and S3, so
   no name leads to the panel's own host. A file server can still pass the panel on: libsmbclient
   follows DFS referrals and signs in to the other server with the same account, and offers no way
   to switch that off (tried on 2026-12-23). So the account must reach nothing but the share, and
   only a file server the administrator trusts is entered. This is accepted, as only staff who may
   manage storages or targets enter one. IPv4 only: the addresses of libsmbclient have no
   place for IPv6. Port 445.
5. **A user name and password are required.** No anonymous access and no Kerberos.
6. **Encrypted when the server can.** The panel asks for SMB encryption, and libsmbclient signs the
   traffic otherwise. It opens a share that cannot encrypt all the same (tried on 2026-12-23),
   so only the file server can insist on encryption. The guide says to switch it on there.
7. **Paths are checked on saving and again before every use:** no `..`, no
   backslash, each part percent-encoded.
8. **Copies are read back and compared** like on the other targets.

## Consequences

- The panel image grows by Samba's client libraries.
- The panel needs a way to port 445 of the file server. It belongs on a private network.
- Server backups are not encrypted by the panel, here as on the other targets. Panel
  backups always are.
