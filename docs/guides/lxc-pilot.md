# LXC administrator pilot

LXC provisioning is available on explicitly enabled Linux container nodes. The panel supports creating, viewing, starting, stopping, rebooting, reinstalling and terminating containers. Administrators can open a standard terminal, or a recovery terminal after confirming their panel password when the Proxmox administrator has enabled Shell console mode. The billing API and modules continue to provision QEMU VPSes.

## Node and network requirements

Enable LXC provisioning for a pilot node, sync the cluster, then map a Linux container template to an available Proxmox archive. Select a target storage that supports container root disks and a bridged IPv4 pool. The panel provisions a single unprivileged container interface with nesting on (`features: nesting=1`, as Proxmox sets it for new unprivileged containers; without it systemd 257 and newer, e.g. Debian 13, boots degraded because `/tmp`, `/run/lock` and `/dev/mqueue` cannot be mounted) and applies its firewall before first boot. Starting or rebooting through the panel requires Proxmox datacenter firewall and ebtables, the expected guest firewall rules and IP sets, and a single filtered interface. Disabling LXC provisioning on the node also blocks panel-initiated starts and reboots.

Use an isolated test node and approved container archives for the pilot. Verify first boot, assigned IP connectivity, filtering against protected networks and neighboring guests, console access, reinstall and termination on that node before relying on LXC in production. LXC containers share the Proxmox host kernel. Keep the host security updates current and use QEMU for workloads that require a separate guest kernel.
