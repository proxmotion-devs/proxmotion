<?php

declare(strict_types=1);

namespace App\Proxmox\Resources;

use App\Support\Network\Cidr;

trait GuestFirewall
{
    /**
     * The VM firewall options anti-spoofing needs (docs/adr/0033): IP filter
     * (also the ARP sender addresses through ebtables) and MAC filter, no
     * router advertisements, DHCP and NDP for the VM's own addresses only.
     */
    public const ANTI_SPOOFING_OPTIONS = ['enable' => 1, 'ipfilter' => 1, 'macfilter' => 1, 'radv' => 0, 'ndp' => 1, 'dhcp' => 1];

    /**
     * Rules that keep the VM from answering other guests as a DHCP server
     * (DHCPv4 server → client, DHCPv6 server → client). Proxmox's `dhcp`
     * option only lets the client side through and the IP filter allows the
     * VM's own address as source, so without them such replies pass.
     */
    public const DHCP_SERVER_RULES = [
        ['type' => 'out', 'action' => 'DROP', 'proto' => 'udp', 'sport' => '547', 'dport' => '546', 'enable' => 1, 'comment' => 'Proxmotion: no DHCPv6 server'],
        ['type' => 'out', 'action' => 'DROP', 'proto' => 'udp', 'sport' => '67', 'dport' => '68', 'enable' => 1, 'comment' => 'Proxmotion: no DHCP server'],
    ];

    /** Every rule the panel writes has a comment starting with this (docs/adr/0035 §2). */
    public const PANEL_RULE_PREFIX = 'Proxmotion';

    /** The rule fields the panel sets and compares. */
    private const RULE_FIELDS = ['type', 'action', 'proto', 'dport', 'sport', 'source', 'dest', 'enable', 'comment'];

    /**
     * Enable the VM firewall with IP and MAC filtering (anti-spoofing) and
     * an IP set holding at least $addresses. The policies and the rules are
     * the business of applyRules() and setInputPolicy().
     *
     * @param  list<string>  $addresses  IPs the VM may use on net0
     */
    public function enableAntiSpoofing(int $vmid, array $addresses, int $card = 0): void
    {
        $base = $this->path($vmid, 'firewall');

        $this->client->put("{$base}/options", self::ANTI_SPOOFING_OPTIONS);

        // Proxmox uses the IP set "ipfilter-net0" to decide which addresses net0 may use.
        if (! $this->hasAntiSpoofingSet($vmid, $card)) {
            $this->client->post("{$base}/ipset", ['name' => 'ipfilter-net'.$card, 'comment' => 'Managed by Proxmotion']);
        }

        $current = array_map(
            fn (string $cidr) => self::canonicalAntiSpoofing($cidr),
            $this->antiSpoofingEntries($vmid, $card),
        );

        foreach ($addresses as $address) {
            if (! in_array(self::canonicalAntiSpoofing($address), $current, true)) {
                $this->client->post("{$base}/ipset/ipfilter-net{$card}", ['cidr' => $address]);
            }
        }
    }

    /** Networks of the server's pools that isolate guests (docs/adr/0034). */
    public const ISOLATED_SET = 'pm-isolated';

    /** Gateways of those pools, still reachable. */
    public const GATEWAYS_SET = 'pm-gateways';

    /** Networks the server may not open connections to (Proxmox nodes, management networks). */
    public const PROTECTED_SET = 'pm-protected';

    /**
     * Rules that keep a server away from its neighbours and the protected
     * networks (docs/adr/0034), top to bottom: protected networks before the
     * gateway (on routed setups the gateway is often a node), the gateway
     * before the neighbours. Proxmox's firewall is stateful (ESTABLISHED/RELATED
     * traffic already passes), so no unrestricted inbound gateway ACCEPT rule
     * is added above customer rules. Recognised by their comments.
     */
    public const ISOLATION_RULES = [
        ['type' => 'out', 'action' => 'DROP', 'dest' => '+'.self::PROTECTED_SET, 'enable' => 1, 'comment' => 'Proxmotion: no connections to protected networks'],
        ['type' => 'out', 'action' => 'ACCEPT', 'dest' => '+'.self::GATEWAYS_SET, 'enable' => 1, 'comment' => 'Proxmotion: gateway reachable (out)'],
        ['type' => 'out', 'action' => 'DROP', 'dest' => '+'.self::ISOLATED_SET, 'enable' => 1, 'comment' => 'Proxmotion: isolated from neighbours (out)'],
        ['type' => 'in', 'action' => 'DROP', 'source' => '+'.self::ISOLATED_SET, 'enable' => 1, 'comment' => 'Proxmotion: isolated from neighbours (in)'],
    ];

    /**
     * Create the isolation IP sets the rules of $sets need (isolationRulesFor())
     * and make their entries exactly $sets (docs/adr/0034). Run before
     * applyRules(): rules refer to them.
     *
     * @param  array<string, list<string>>  $sets  IP set name => entries (addresses or CIDRs)
     */
    public function applyIsolationSets(int $vmid, array $sets): void
    {
        $base = $this->path($vmid, 'firewall');
        $existing = $this->ipsetNames($vmid);

        foreach (self::setsOf(self::isolationRulesFor($sets)) as $name) {
            if (! in_array($name, $existing, true)) {
                $this->client->post("{$base}/ipset", ['name' => $name, 'comment' => 'Managed by Proxmotion']);
            }

            $this->syncIpset($vmid, $name, $sets[$name] ?? []);
        }
    }

    /**
     * Delete the isolation IP sets no rule of $sets needs any more (a pool
     * that stopped isolating, no protected networks left). Run after
     * applyRules(), once nothing refers to them.
     *
     * @param  array<string, list<string>>  $sets
     */
    public function removeUnusedIsolationSets(int $vmid, array $sets): void
    {
        $wanted = self::setsOf(self::isolationRulesFor($sets));

        foreach (array_intersect([self::PROTECTED_SET, self::GATEWAYS_SET, self::ISOLATED_SET], $this->ipsetNames($vmid)) as $name) {
            if (! in_array($name, $wanted, true)) {
                $this->syncIpset($vmid, $name, []);
                $this->client->delete($this->path($vmid, 'firewall/ipset/'.rawurlencode($name)));
            }
        }
    }

    /**
     * Make the panel's rules exactly $rules, on top and in this order (docs/adr/0035 §2).
     * The panel's rules are those whose comment starts with PANEL_RULE_PREFIX;
     * when they differ in any way, $rules are added on top and the old ones
     * deleted afterwards. Other rules stay as they are, below them.
     *
     * @param  list<array<string, string|int>>  $rules  top to bottom, each with a comment starting with PANEL_RULE_PREFIX
     */
    public function applyRules(int $vmid, array $rules): void
    {
        $base = $this->path($vmid, 'firewall');
        $current = $this->firewallRules($vmid);

        if (self::panelRulesInPlace($current, $rules)) {
            return;
        }

        $positions = array_map(fn (array $rule) => (int) ($rule['pos'] ?? 0), self::panelRules($current));
        rsort($positions);

        // Add the new rules first, so the VM is never left without the isolation
        // and DHCP rules, not even when a request fails half-way. Proxmox puts a
        // rule added without `pos` at the top: add the last one first.
        foreach (array_reverse($rules) as $rule) {
            $this->client->post("{$base}/rules", $rule);
        }

        // Then delete the old ones, now $added places lower, from the bottom up
        // so the positions of the others stay right.
        $added = count($rules);

        foreach ($positions as $pos) {
            $this->client->delete("{$base}/rules/".($pos + $added));
        }
    }

    /**
     * Whether the panel's rules occupy the contiguous top positions of $current
     * in exact order, with no foreign rules above or between them and no extra
     * panel rules below.
     *
     * @param  list<array<string, mixed>>  $current  as firewallRules() lists them
     * @param  list<array<string, string|int>>  $expected
     */
    public static function panelRulesInPlace(array $current, array $expected): bool
    {
        $ordered = self::orderedRules($current);
        $ours = self::panelRules($ordered);

        if (count($ours) !== count($expected)) {
            return false;
        }

        foreach ($expected as $i => $rule) {
            if (! isset($ordered[$i])) {
                return false;
            }

            foreach (self::RULE_FIELDS as $field) {
                if ((string) ($ordered[$i][$field] ?? '') !== (string) ($rule[$field] ?? '')) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The rules the panel wrote, in order.
     *
     * @param  list<array<string, mixed>>  $rules
     * @return list<array<string, mixed>>
     */
    public static function panelRules(array $rules): array
    {
        return array_values(array_filter($rules, fn (array $rule) => str_starts_with((string) ($rule['comment'] ?? ''), self::PANEL_RULE_PREFIX)));
    }

    /**
     * Set the input policy (the output policy stays ACCEPT), unless it already is.
     *
     * @param  'ACCEPT'|'DROP'  $policy
     */
    public function setInputPolicy(int $vmid, string $policy): void
    {
        $options = $this->firewallOptions($vmid);

        if (($options['policy_in'] ?? null) !== $policy || ($options['policy_out'] ?? null) !== 'ACCEPT') {
            $this->client->put($this->path($vmid, 'firewall/options'), ['policy_in' => $policy, 'policy_out' => 'ACCEPT']);
        }
    }

    /**
     * The isolation rules a server needs, in order: the protected networks'
     * rule when there are any, and the gateway and neighbour rules when one
     * of its pools isolates guests (the gateway rule only with a gateway).
     * A rule never refers to an empty IP set.
     *
     * @param  array<string, list<string>>  $sets  IP set name => entries
     * @return list<array<string, string|int>>
     */
    public static function isolationRulesFor(array $sets): array
    {
        $has = fn (string $name) => ($sets[$name] ?? []) !== [];

        return array_values(array_filter(self::ISOLATION_RULES, function (array $rule) use ($has): bool {
            $set = ltrim((string) ($rule['dest'] ?? $rule['source']), '+');

            return match ($set) {
                self::GATEWAYS_SET => $has(self::GATEWAYS_SET) && $has(self::ISOLATED_SET),
                default => $has($set),
            };
        }));
    }

    /**
     * Whether the VM firewall has exactly the expected isolation rules,
     * enabled, unchanged and contiguously at the top in pos order (no foreign
     * rule may sit above or between them), and none of the others.
     *
     * @param  list<array<string, mixed>>  $rules  as firewallRules() lists them
     * @param  list<array<string, string|int>>|null  $expected  isolationRulesFor(); null: all of them
     */
    public static function isolationRulesInPlace(array $rules, ?array $expected = null): bool
    {
        $expected ??= self::ISOLATION_RULES;
        $ordered = self::orderedRules($rules);
        $comments = array_column(self::ISOLATION_RULES, 'comment');
        $ours = array_values(array_filter($ordered, fn (array $rule) => in_array($rule['comment'] ?? null, $comments, true)));

        if (count($ours) !== count($expected)) {
            return false;
        }

        foreach ($expected as $i => $rule) {
            if (! isset($ordered[$i])) {
                return false;
            }

            foreach ($rule as $key => $value) {
                if ((string) ($ordered[$i][$key] ?? '') !== (string) $value) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Rules in Proxmox evaluation order (sorted by numeric `pos` when present).
     *
     * @param  list<array<string, mixed>>  $rules
     * @return list<array<string, mixed>>
     */
    private static function orderedRules(array $rules): array
    {
        $ordered = $rules;
        $hasPositions = $ordered !== [];

        foreach ($ordered as $rule) {
            if (! is_numeric($rule['pos'] ?? null)) {
                $hasPositions = false;

                break;
            }
        }

        if ($hasPositions) {
            usort($ordered, fn (array $a, array $b) => (int) $a['pos'] <=> (int) $b['pos']);
        }

        return $ordered;
    }

    /**
     * The IP sets some of $rules refer to.
     *
     * @param  list<array<string, string|int>>  $rules
     * @return list<string>
     */
    public static function setsOf(array $rules): array
    {
        return array_values(array_unique(array_map(fn (array $rule) => ltrim((string) ($rule['dest'] ?? $rule['source']), '+'), $rules)));
    }

    /**
     * Firewall options Proxmox stores per guest; deleting them gives its defaults.
     */
    private const GUEST_FIREWALL_OPTIONS = ['dhcp', 'enable', 'ipfilter', 'log_level_in', 'log_level_out', 'macfilter', 'ndp', 'policy_in', 'policy_out', 'radv'];

    /**
     * Empty what a deleted guest with the same VMID left in the firewall file
     * of a new guest: Proxmox keeps /etc/pve/firewall/<vmid>.fw after a remote
     * migration with delete=1, and creating a container does not replace it
     * (a clone does). Run on a new guest before the panel writes its own
     * firewall: rules it did not write, IP sets other than its own and every
     * alias are deleted, and stored options go back to Proxmox's defaults.
     * The panel's own rules, IP sets and options are made exact right after.
     */
    public function removeLeftoverFirewall(int $vmid): void
    {
        $base = $this->path($vmid, 'firewall');

        $foreign = array_filter($this->firewallRules($vmid), fn (array $rule) => ! str_starts_with((string) ($rule['comment'] ?? ''), self::PANEL_RULE_PREFIX));
        $positions = array_map(fn (array $rule) => (int) ($rule['pos'] ?? 0), $foreign);
        rsort($positions);

        // From the bottom up, so the positions of the others stay right.
        foreach ($positions as $pos) {
            $this->client->delete("{$base}/rules/{$pos}");
        }

        foreach (array_diff($this->ipsetNames($vmid), ['ipfilter-net0', self::PROTECTED_SET, self::GATEWAYS_SET, self::ISOLATED_SET]) as $name) {
            $this->syncIpset($vmid, $name, []);
            $this->client->delete("{$base}/ipset/".rawurlencode($name));
        }

        foreach ((array) $this->client->get("{$base}/aliases") as $alias) {
            if (is_array($alias) && isset($alias['name'])) {
                $this->client->delete("{$base}/aliases/".rawurlencode((string) $alias['name']));
            }
        }

        $stored = array_values(array_intersect(self::GUEST_FIREWALL_OPTIONS, array_keys($this->firewallOptions($vmid))));

        if ($stored !== []) {
            $this->client->put("{$base}/options", ['delete' => implode(',', $stored)]);
        }
    }

    /**
     * Make one IP set's entries exactly $entries.
     *
     * @param  list<string>  $entries
     */
    private function syncIpset(int $vmid, string $name, array $entries): void
    {
        $base = $this->path($vmid, 'firewall');
        $current = $this->ipsetEntries($vmid, $name);
        $path = "{$base}/ipset/".rawurlencode($name);
        $wanted = array_map(Cidr::canonical(...), $entries);

        foreach ($current as $entry) {
            if (! in_array(Cidr::canonical($entry), $wanted, true)) {
                $this->client->delete($path.'/'.rawurlencode($entry));
            }
        }

        $have = array_map(Cidr::canonical(...), $current);

        foreach ($wanted as $entry) {
            if (! in_array($entry, $have, true)) {
                $this->client->post($path, ['cidr' => $entry]);
            }
        }
    }

    /**
     * Names of the VM firewall's IP sets.
     *
     * @return list<string>
     */
    public function ipsetNames(int $vmid): array
    {
        return array_values(array_filter(array_map(
            fn (array $set) => is_string($set['name'] ?? null) ? $set['name'] : null,
            ClusterResource::listOfArrays($this->client->get($this->path($vmid, 'firewall/ipset'))),
        )));
    }

    /**
     * The entries of one IP set as Proxmox lists them.
     *
     * @return list<string>
     */
    public function ipsetEntries(int $vmid, string $name): array
    {
        return array_values(array_filter(array_map(
            fn (array $entry) => is_string($entry['cidr'] ?? null) ? $entry['cidr'] : null,
            ClusterResource::listOfArrays($this->client->get($this->path($vmid, 'firewall/ipset/'.rawurlencode($name)))),
        )));
    }

    /** Turn the VM firewall on, leaving its other options as they are. */
    public function enableFirewall(int $vmid): void
    {
        $this->client->put($this->path($vmid, 'firewall/options'), ['enable' => 1]);
    }

    /**
     * The VM firewall's options as Proxmox stores them (options left at their default are missing).
     *
     * @return array<string, mixed>
     */
    public function firewallOptions(int $vmid): array
    {
        $data = $this->client->get($this->path($vmid, 'firewall/options'));

        /** @var array<string, mixed> */
        return is_array($data) ? $data : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function firewallRules(int $vmid): array
    {
        return ClusterResource::listOfArrays($this->client->get($this->path($vmid, 'firewall/rules')));
    }

    /**
     * Whether the VM firewall has an IP set for net0 (Proxmox lists no
     * entries for a missing set, as for an empty one).
     */
    public function hasAntiSpoofingSet(int $vmid, int $card = 0): bool
    {
        $names = array_map(fn (array $set) => $set['name'] ?? null, ClusterResource::listOfArrays($this->client->get($this->path($vmid, 'firewall/ipset'))));

        return in_array('ipfilter-net'.$card, $names, true);
    }

    /**
     * The entries of the anti-spoofing IP set in one spelling: a host entry
     * ("/32", "/128" or none) as the bare address, IPv6 compressed, and any
     * wider network with its prefix, so it never passes for a host address.
     *
     * @return list<string>
     */
    public function antiSpoofingAddresses(int $vmid, int $card = 0): array
    {
        return array_values(array_filter(array_map(
            fn (string $cidr) => self::canonicalAntiSpoofing($cidr),
            $this->antiSpoofingEntries($vmid, $card),
        ), fn (string $address) => $address !== ''));
    }

    /**
     * Remove every entry of the anti-spoofing IP set that is not one of the
     * given addresses (compared in one spelling, networks included).
     *
     * @param  list<string>  $keep
     */
    public function pruneAntiSpoofing(int $vmid, array $keep, int $card = 0): void
    {
        $base = $this->path($vmid, 'firewall/ipset/ipfilter-net'.$card);
        $canonical = array_map(fn (string $address) => self::canonicalAntiSpoofing($address), $keep);

        foreach ($this->antiSpoofingEntries($vmid, $card) as $cidr) {
            if ($cidr !== '' && ! in_array(self::canonicalAntiSpoofing($cidr), $canonical, true)) {
                $this->client->delete("{$base}/".rawurlencode($cidr));
            }
        }
    }

    /**
     * Remove addresses from the anti-spoofing IP set (e.g. released ones).
     *
     * @param  list<string>  $addresses
     */
    public function removeFromAntiSpoofing(int $vmid, array $addresses, int $card = 0): void
    {
        $base = $this->path($vmid, 'firewall/ipset/ipfilter-net'.$card);
        $canonical = array_map(fn (string $address) => self::canonicalAntiSpoofing($address), $addresses);

        foreach ($this->antiSpoofingEntries($vmid, $card) as $cidr) {
            if (in_array(self::canonicalAntiSpoofing($cidr), $canonical, true)) {
                $this->client->delete("{$base}/".rawurlencode($cidr));
            }
        }
    }

    /**
     * The entries of the anti-spoofing IP set as Proxmox lists them ("203.0.113.10" or "203.0.113.10/32").
     *
     * @return list<string>
     */
    private function antiSpoofingEntries(int $vmid, int $card = 0): array
    {
        return array_map(
            fn (array $entry) => is_string($entry['cidr'] ?? null) ? $entry['cidr'] : '',
            ClusterResource::listOfArrays($this->client->get($this->path($vmid, 'firewall/ipset/ipfilter-net'.$card))),
        );
    }

    private static function canonicalAntiSpoofing(string $entry): string
    {
        $parts = explode('/', $entry, 2);
        $ip = $parts[0];
        $prefix = $parts[1] ?? null;
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return $entry;
        }

        $normalized = (string) inet_ntop($packed);
        $hostPrefix = strlen($packed) === 4 ? '32' : '128';

        if ($prefix === null || $prefix === '' || $prefix === $hostPrefix) {
            return $normalized;
        }

        return "{$normalized}/{$prefix}";
    }
}
