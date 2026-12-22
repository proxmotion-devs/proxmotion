# IP pools and network cards

[Türkçe](tr/ip-pools.md)

Create pools under **IP pools** for the location and network model of the servers. Set the bridge, optional VLAN tag, network prefix, gateway (only when the network has one) and DNS resolvers. Generate IPv4 addresses, reserve infrastructure addresses, and set provider virtual MACs where required. A node must have every bridge the server needs; VLAN delivery must already be configured by the infrastructure administrator.

In the server creation wizard, choose a primary pool, tick the primary address first, then tick additional addresses from any active pool of the same location and network model. Unticked addresses still needed by the plan come from the primary pool. On an existing server, **Edit IP addresses** adds the next free or a specific address, removes addresses and chooses the primary. Pool options show the destination card, bridge and VLAN. All addresses sharing a bridge and VLAN share one card. A server can use at most four cards; a fifth network is refused without allocating addresses.

For example, create an untagged pool on `vmbr0` with `203.0.113.0/29`, gateway `203.0.113.1`, and an additional pool on `vmbr0`, VLAN **429**, with `198.51.100.0/29` and no gateway. A server with primary `203.0.113.2` and additional `198.51.100.2` gets:

| Card | Bridge | VLAN | Address |
|---|---|---|---|
| net0 | vmbr0 | untagged | 203.0.113.2/29 |
| net1 | vmbr0 | 429 | 198.51.100.2/29 |

The default IPv4 route uses the primary pool's gateway. Each card has its own MAC, firewall flag, exact IP filter (including that MAC's IPv6 link-local address), and port speed limit. Isolation, DHCP-server blocking and router-advertisement blocking apply to every card. A new card uses its first address's provider MAC if specified; other provider MACs on that card must agree. Otherwise Proxmox generates the MAC and the panel retains it.

The guest agent configures extra cards by MAC on Linux, Windows and FreeBSD and persists them across boots. Cloud-init configures only net0; later edits leave ipconfig0 unchanged. Template script overrides must support the `cards` input before multi-card servers use them: each scalar record is `netN|MAC|primary4|gateway4|primary6|gateway6|cloud4|cloud6|additional-addresses-comma-separated`.

Hotplug normally adds or removes QEMU cards while running. If Proxmox reports pending network changes, restart the server through the panel to finish applying its addresses. Removing a card's last address removes the card. Existing indices and MACs survive reinstall, rebuild and recovery; promoting another network swaps its card with net0. LXC uses the same indices as `ethN`; the administrator pilot accepts one bridged IPv4 address per card, up to four, and retains its other resource restrictions.

Moves within a location retain cards and require every bridge at the destination. Moves to another location allocate target addresses and regroup their networks, removing obsolete cards. Adoption records existing cards without changing the VM: selected pools must match those cards, with the primary network on net0. Cards of an adopted VM the panel never recorded, also every card of a server adopted without addresses, are left as they are. A card the panel removed is removed again when a rollback or restore brings it back.

This feature has automated fake-Proxmox coverage. Multi-card hotplug and guest configuration still require an explicitly authorized real-system verification. See [ADR 0076](../adr/0076-network-cards-per-vlan.md).

## Keep servers inside their VLAN

A server without a VLAN tag must not reach other VLANs by adding tags of its own.

- **VLAN-aware bridges:** the panel closes this on every card it writes. For servers created before 1.0.8-beta.4, open **Drift report**: a card that *can reach other VLANs* is corrected with **Edit IP addresses → Apply again**, without a restart. Containers have no *Apply again*: add the option on the node to each card the report names (here `net0`), then restart the container. A restart alone changes nothing.

  ```bash
  pct set <vmid> -net0 "$(pct config <vmid> | sed -n 's/^net0: //p'),trunks=1"
  ```

- **Other Linux bridges:** the Proxmox firewall ignores tagged frames there by default. On every node, let it check them:

  ```bash
  echo 'net.bridge.bridge-nf-filter-vlan-tagged = 1' > /etc/sysctl.d/90-vlan-firewall.conf
  sysctl --system
  ```

  In a test on Proxmox VE 9.3.1 (iptables firewall), this stopped an address of another VLAN. It has not been tested with the nftables firewall. Making the bridge VLAN aware is the more thorough choice. Also allow only the VLANs you use on the switch port.
