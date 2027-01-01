# What Proxmotion runs with

What each part supports, and how it was tried. *Lab* means a real Proxmox VE test cluster or a real install, *tests* means
the automated tests only. Dates and details are in [the test backlog](test-backlog.md) and in
[Features §17](../wiki/Features.md#17-verification-status).

## Proxmox VE

| Version | State |
| --- | --- |
| 9.3 | Supported. Lab: 9.3.1 |
| 9.2 | Supported. Lab: 9.2.2 for provisioning, power and network. *SAN storage* needs 9.3 |
| 9.0, 9.1 | Expected to work, not tried |
| 8.x and older | Not supported |

| Storage of servers | State |
| --- | --- |
| LVM-thin, ZFS, Ceph RBD, directory, NFS | Lab |
| LVM on shared LUNs, SMB/CIFS | Lab for parts, see the backlog |
| Proxmox Backup Server 4.2 | Lab, for backups |

## The panel's own host

| Part | Supported | Tried |
| --- | --- | --- |
| Native install | Debian 12 and 13, Ubuntu 22.04 and 24.04 | Lab: Debian 12 and 13. Ubuntu: in containers |
| Processor | amd64, arm64 | arm64: images are built, never run |
| PHP | 8.3 or newer | Tests: 8.3, 8.4, 8.5. The installer uses 8.4 |
| MariaDB | 10.11 or newer | 11.8 in both kinds of install; migrations on 10.11 |
| MySQL | 8 | Migrations on 8.4 |
| Redis | 6 or newer | 8 with Compose, the distribution's own natively |
| Node.js (console proxy) | 22 or newer | 22 |
| Docker Compose | v2 | Lab, with images built from the source. The published images were not tried |

## Upgrades to 1.1.0

| From | Tried |
| --- | --- |
| 1.0.9 | Natively and with Compose, also cut off half way, and back with `proxmotion rollback` |
| 1.0.8 | Natively, and back |
| 1.0.7 and older | Not tried in one step. Go to 1.0.9 first |
| A beta or release candidate of 1.1.0 | Natively, 1.1.0-beta.28 to 1.1.0-rc.1 with an extension and a device |

## Guest systems

| System | State |
| --- | --- |
| Debian 12 and 13, Ubuntu 22.04 and 24.04, AlmaLinux 8 and 9, Rocky Linux 9 | Lab |
| FreeBSD 14.4 and 15.1, openSUSE Leap 16, Arch Linux, Ubuntu 26.04 | Lab |
| Windows Server 2022, Windows 10 | Lab |
| Windows Server 2016, 2019 and 2025, Windows 11 | Same scripts, not tried one by one |
| LXC (pilot): Debian, Ubuntu, AlmaLinux, Alpine | Lab |

## What connects to the panel

| Part | Needs | Tried |
| --- | --- | --- |
| WHMCS module | WHMCS 8 or 9, PHP 7.2 or newer | Tests only, never in a real WHMCS |
| WISECP module | WISECP 5, PHP 8.2 | The server form and settings in a real WISECP 5 beta, the rest in tests |
| Extensions | Interface 1.0 for devices since panel 1.1.0. Panel modules require interface 1.1 (after panel 1.1.0). | *Hardware monitor* and *QNAP NAS*: with recorded answers, never with a real device |
| Code themes | A build for the exact release | The bundled Default, Harbor and Compass |
| Billing API | v1 | Tests of its documented contract |
