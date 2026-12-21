# LXC administrator pilot

LXC provisioning is available on explicitly enabled Linux container nodes. The panel supports creating, viewing, starting, stopping, rebooting, reinstalling and terminating containers. Administrators can open a standard terminal, or a recovery terminal after confirming their panel password when the Proxmox administrator has enabled Shell console mode. The billing API and modules continue to provision QEMU VPSes.

## Node and network requirements

Enable LXC provisioning for a pilot node, sync the cluster, then map a Linux container template to an available Proxmox archive. Select a target storage that supports container root disks and a bridged IPv4 pool. The panel provisions up to four unprivileged container interfaces with nesting on (`features: nesting=1`, as Proxmox sets it for new unprivileged containers; without it systemd 257 and newer, e.g. Debian 13, boots degraded because `/tmp`, `/run/lock` and `/dev/mqueue` cannot be mounted) and applies its firewall before first boot. Starting or rebooting through the panel requires Proxmox datacenter firewall and ebtables, the expected guest firewall rules and IP sets, and only the expected filtered interfaces. Disabling LXC provisioning on the node also blocks panel-initiated starts and reboots.

Use an isolated test node and approved container archives for the pilot. Verify first boot, assigned IP connectivity, filtering against protected networks and neighboring guests, console access, reinstall and termination on that node before relying on LXC in production. LXC containers share the Proxmox host kernel. Keep the host security updates current and use QEMU for workloads that require a separate guest kernel.

## Network cards (ADR 0076)

The administrator pilot supports one bridged IPv4 address per bridge/VLAN pair, up to four cards. Choose the primary address first and addresses from other networks in the create wizard. Proxmox names these interfaces `eth0`, `eth1`, etc.; every card has its own retained MAC, firewall flag, anti-spoofing set and port rate. Multiple IPv4 addresses on one card remain outside this pilot. See [IP pools and network cards](ip-pools.md) for an untagged vmbr0 plus VLAN 429 example. Multi-card LXC behavior has fixture coverage and still needs real-system verification.
