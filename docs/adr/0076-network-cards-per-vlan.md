# 0076 — Network cards per bridge and VLAN

Date: 2026-12-21
Status: Accepted

## Context

Additional addresses currently inherit net0's bridge and VLAN. A provider may deliver the primary address untagged on vmbr0 and an additional block on VLAN 429. Those addresses need separate virtual cards.

## Decision

Each distinct `(bridge, vlan_tag)` used by a server has one card. There are at most four cards (net0–net3); reserving a fifth network fails before a task is queued. The primary IPv4 address, or primary IPv6 on an IPv6-only server, determines net0. Other networks keep their stored indices, including holes. Changing the primary network swaps its card with net0, preserving each network's MAC. Removing the last address removes that card. `servers.network_cards` stores bridge, nullable VLAN and MAC per index; legacy servers derive their first card from their addresses and `mac_address`. The map is saved under the allocation lock and is the source of truth during retries, reinstalls, rebuilds, backup restores and snapshot rollback (`VmState`). `mac_address` remains net0's MAC for compatibility and ownership checks.

A new card takes the first address's provider vMAC when present; otherwise Proxmox generates it and the panel records it before configuring the guest or firewall. Further vMACs on that network must agree. Existing cards retain their MAC, also when the bridge or VLAN tag of their pool is edited (every server of the pool then shows a drift until *Apply again*); only the vMAC of an address the server no longer has is not kept. An incompatible vMAC is refused. Reinstall and recovery use stored MACs even if the restored VM has older cards.

Every card has `firewall=1` and the package's port rate (MB/s, converted from Mbps). Each `ipfilter-netN` contains exactly that card's assigned addresses and its MAC's IPv6 link-local address. The VM-wide ipfilter, macfilter, NDP, DHCP and radv options remain enforced. Isolation and DHCP-server DROP rules have no interface restriction and therefore cover every card (ADRs 0033–0035). Drift compares each card and its IP set separately, also when a server has only net0, and names what differs (`network_card_missing`, `network_card_bridge_mismatch`, `network_card_vlan_mismatch`, `network_card_mac_mismatch`, `interface_firewall_off`) with the expected and the found value; *Edit IP addresses → Apply again* writes bridge, VLAN tag and MAC address back. Two cases need Proxmox first, and the drift says so: containers have no address tasks, so their card is corrected in Proxmox (until then the container does not start) or by a reinstall; and a VM whose notes do not name the server (adopted ones) is refused by the ownership check until net0 has its recorded MAC address again. *Enable anti-spoofing* writes none of these values and is offered only when the VM firewall itself is wrong. A server whose addresses fit no set of cards is reported as `network_cards_invalid` and never ends the check of the others. Proxmox's VM-level netin/netout and RRD counters already aggregate cards; no per-card accounting is added.

Cloud-init writes only ipconfig0, with at most one address of each version actually on net0. Extra cards and extra addresses use the address guest script after boot. No ipconfig1 is written: one authority configures additional interfaces and later edits never change cloud-init identity (ADR 0011). Scripts find every interface by MAC, retain separate applied state, and persist configuration across boots. Only primary addresses provide default routes, and only when their pools specify gateways. Extra networks receive addresses and connected routes without competing default routes.

QEMU network hotplug normally applies card additions/removals immediately. When Proxmox reports a pending network change the server is marked as requiring a restart and guest configuration waits until the next start; no implicit reboot is performed. LXC uses the same map with `name=ethN`, `hwaddr` and per-card address configuration. The administrator-only LXC pilot accepts one bridged IPv4 address per card, up to four; no additional addresses on the same card or billing support is introduced.

The administrator's address editor and create wizard offer active pools of the location and network model across bridges and VLANs. They show bridge, VLAN and card assignment. A selected node must have all required bridges. API v1 request and response shapes remain compatible; no billing module change is required.

Moves within a location retain all cards and require all bridges on the target. Moves to another location replace the addresses using target pools; target networks are regrouped, obsolete cards removed and net0 retains the server identity unless a provider vMAC requires another. Adoption remains read-only: selected networks must match existing cards with MACs, the primary network must match net0, and ambiguous or unsupported layouts are refused instead of silently rewiring a VM.

## Verification

Use FakeProxmoxCluster for allocation refusal, exact legacy parameters, net1 configuration, per-card IP sets, guest inputs, LXC, recovery, MAC retention and drift. Run the full CI gate and shellcheck. Real hypervisor hotplug and Linux, Windows and FreeBSD networking require a separate authorized lab verification; fixtures alone do not establish that behavior.

## API references

Proxmox's generated [QEMU configuration reference](https://github.com/proxmox/pve-docs/blob/master/generated/qm.conf.5-opts.adoc) documents netN and the default network hotplug setting. Its [qm reference](https://github.com/proxmox/pve-docs/blob/master/generated/qm.1-synopsis.adoc) documents `target-bridge=1` as identity mapping, used to retain all bridges during remote moves within a location. The [LXC configuration reference](https://github.com/proxmox/pve-docs/blob/master/generated/pct.conf.5-opts.adoc) defines netN, name, hwaddr and per-interface address fields. These references establish parameter syntax, not real-system verification of this implementation.
