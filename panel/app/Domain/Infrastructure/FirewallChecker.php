<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Enums\DriftType;
use App\Enums\GuestType;
use App\Enums\NodeStatus;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\Cluster;
use App\Models\IpAddress;
use App\Models\NetworkBridge;
use App\Models\Server;
use App\Models\ServerDrift;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Network\GuestIsolation;
use App\Provisioning\Network\NetworkCards;
use App\Provisioning\Network\NetworkConfig;
use App\Provisioning\Network\ServerFirewall;
use App\Provisioning\VmOwnership;
use App\Proxmox\Data\VmResource;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\Resources\LxcResource;
use App\Proxmox\Resources\QemuResource;
use App\Support\Network\Cidr;
use Illuminate\Support\Facades\Log;

/**
 * Compares the VM firewalls of a few servers per sync with what anti-spoofing
 * needs (docs/adr/0033): firewall, IP and MAC filter on, no router
 * advertisements, net0's firewall flag, the DHCP server rules, and an IP set
 * of exactly the server's addresses; the isolation rules and IP sets
 * (docs/adr/0034); and the server's firewall rules and policy (docs/adr/0035). Each server takes a few API calls, so
 * every sync looks at the servers checked longest ago. Nothing is repaired:
 * a difference becomes a drift (ADR 0005) an administrator restores.
 */
final readonly class FirewallChecker
{
    /** Servers looked at per sync of a cluster. */
    public const BATCH = 20;

    public function __construct(
        private ProxmoxClientFactory $clients,
        private GuestIsolation $isolation,
        private ServerFirewall $serverFirewall,
        private VmOwnership $ownership,
    ) {}

    /**
     * @param  list<VmResource>  $guests  the guests of the resource pool and the templates, from /cluster/resources (docs/adr/0071)
     */
    public function check(Cluster $cluster, array $guests): FirewallCheck
    {
        $vms = [];

        foreach ($guests as $guest) {
            if (($guest->type === 'qemu' || $guest->type === 'lxc') && ! $guest->template) {
                $vms[$guest->vmid] = $guest;
            }
        }

        $servers = Server::query()
            ->where('cluster_id', $cluster->id)
            ->whereIn('status', [ServerStatus::Active, ServerStatus::Suspended])
            ->whereIn('vmid', array_keys($vms))
            ->whereHas('node', fn ($query) => $query->where('status', NodeStatus::Online))
            // A running task changes the firewall on purpose; look again next time.
            ->whereDoesntHave('tasks', fn ($query) => $query->whereIn('status', [TaskStatus::Queued, TaskStatus::Running]))
            ->with('node')
            ->orderByRaw('firewall_checked_at is not null')
            ->orderBy('firewall_checked_at')
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get();

        if ($servers->isEmpty()) {
            return new FirewallCheck;
        }

        $client = $this->clients->forCluster($cluster);
        $checked = [];
        $findings = [];

        foreach ($servers as $server) {
            // Moved to another node: NodeMismatch says so; check it once that is settled.
            if ($vms[$server->vmid]->node !== $server->node->name) {
                continue;
            }

            try {
                $guest = $server->guest_type === GuestType::Lxc ? $client->lxc($server->node->name) : $client->qemu($server->node->name);
                $problems = $this->problems($guest, $server);
            } catch (ProxmoxException $e) {
                Log::warning('Could not read the VM firewall of a server.', ['server' => $server->uuid, 'error' => $e->getMessage()]);

                continue;
            } catch (ProvisioningException $e) {
                // Its addresses need cards it cannot have: a finding about this server, never the end of the sync.
                Log::warning('The addresses of a server do not fit its network cards.', ['server' => $server->uuid, 'error' => $e->getMessage()]);
                $problems = ['problems' => ['network_cards_invalid'], 'expected' => [], 'missing' => [], 'extra' => [], 'cards' => [], 'differences' => [], 'repair' => null];
            }

            $server->forceFill(['firewall_checked_at' => now()])->save();
            $checked[] = $server->id;

            if ($problems['problems'] !== []) {
                $findings[] = [DriftType::FirewallMismatch, $server->vmid, $server->id, ['addresses' => $problems['expected']], [
                    'problems' => $problems['problems'],
                    'cards' => $problems['cards'],
                    'differences' => $problems['differences'],
                    'repair' => $problems['repair'],
                    'missing' => $problems['missing'],
                    'extra' => $problems['extra'],
                ]];
            }
        }

        return new FirewallCheck($checked, $findings);
    }

    /**
     * Look at one server's VM firewall at once, after the panel restored it
     * (Enable anti-spoofing, Apply again): its firewall drift closes, or is
     * updated with what is still wrong, without waiting for the next sync.
     *
     * @throws ProxmoxException
     */
    public function recheck(Server $server, QemuResource|LxcResource $qemu): void
    {
        $problems = $this->problems($qemu, $server);
        $server->forceFill(['firewall_checked_at' => now()])->save();

        $drift = ServerDrift::query()
            ->where('server_id', $server->id)
            ->where('type', DriftType::FirewallMismatch)
            ->whereNull('resolved_at')
            ->first();

        if ($problems['problems'] === []) {
            $drift?->resolve('restored');

            return;
        }

        $drift ??= new ServerDrift;
        $drift->forceFill([
            'cluster_id' => $server->cluster_id,
            'server_id' => $server->id,
            'vmid' => $server->vmid,
            'type' => DriftType::FirewallMismatch,
            'expected' => ['addresses' => $problems['expected']],
            'actual' => ['cards' => $problems['cards'], 'differences' => $problems['differences'], 'repair' => $problems['repair'], 'problems' => $problems['problems'], 'missing' => $problems['missing'], 'extra' => $problems['extra']],
            'first_seen_at' => $drift->exists ? $drift->first_seen_at : now(),
            'last_seen_at' => now(),
        ])->save();
    }

    /**
     * @return array{problems: list<string>, expected: list<string>, missing: list<string>, extra: list<string>, cards: array<string, list<string>>, differences: list<array{card: string, problem: string, expected: string|null, actual: string|null}>, repair: string|null}
     *
     * @throws ProxmoxException
     * @throws ProvisioningException when the addresses do not fit the server's cards
     */
    public function problems(QemuResource|LxcResource $guest, Server $server): array
    {
        $options = $guest->firewallOptions($server->vmid);
        $problems = [];

        // Missing options keep Proxmox's defaults: firewall and IP filter off, MAC filter on, no router advertisements.
        if ((int) ($options['enable'] ?? 0) !== 1) {
            $problems[] = 'firewall_off';
        }

        if ((int) ($options['ipfilter'] ?? 0) !== 1) {
            $problems[] = 'ipfilter_off';
        }

        if ((int) ($options['macfilter'] ?? 1) !== 1) {
            $problems[] = 'macfilter_off';
        }

        if ((int) ($options['radv'] ?? 0) === 1) {
            $problems[] = 'radv_on';
        }

        $config = $guest->config($server->vmid) ?? [];
        // A server without addresses still has net0, whose firewall flag and IP set count.
        $cards = (new NetworkCards)->cards($server) ?: [0 => ['bridge' => null, 'vlan_tag' => null, 'mac' => $server->mac_address, 'addresses' => []]];
        $cardProblems = [];
        $differences = [];
        foreach ($cards as $index => $card) {
            $name = 'net'.$index;
            $value = (string) ($config[$name] ?? '');

            if ($value === '') {
                $problems[] = 'network_card_missing';
                $cardProblems[$name][] = 'network_card_missing';
                $differences[] = ['card' => $name, 'problem' => 'network_card_missing', 'expected' => $card['mac'], 'actual' => null];

                continue;
            }

            if (! QemuResource::interfaceFirewalled($value)) {
                $problems[] = 'interface_firewall_off';
                $cardProblems[$name][] = 'interface_firewall_off';
            }

            foreach (self::differences($value, $card, $server->node_id) as $problem => [$wanted, $found]) {
                $problems[] = $problem;
                $cardProblems[$name][] = $problem;
                $differences[] = ['card' => $name, 'problem' => $problem, 'expected' => $wanted, 'actual' => $found];
            }
        }

        $allRules = $guest->firewallRules($server->vmid);
        $rules = array_filter($allRules, fn (array $rule) => (int) ($rule['enable'] ?? 0) === 1);
        $comments = array_map(fn (array $rule) => $rule['comment'] ?? null, $rules);

        $dhcpMissing = array_diff(array_column(QemuResource::DHCP_SERVER_RULES, 'comment'), $comments) !== [];

        if ($dhcpMissing) {
            $problems[] = 'dhcp_server_allowed';
        }

        // Only the rules and sets the server needs: none for a pool that does not isolate (docs/adr/0034).
        $isolation = $this->isolation->sets($server);
        $isolationRules = QemuResource::isolationRulesFor($isolation);
        $isolationMissing = ! QemuResource::isolationRulesInPlace($allRules, $isolationRules);

        if ($isolationMissing) {
            $problems[] = 'isolation_rules_missing';
        }

        $sets = $guest->ipsetNames($server->vmid);

        // The app ports and the server's own rules, and the block's order (docs/adr/0035 §6).
        if (! $dhcpMissing && ! $isolationMissing
            && ! QemuResource::panelRulesInPlace($allRules, $this->serverFirewall->rules($server, $isolation))) {
            $problems[] = 'firewall_rules_differ';
        }

        $expectedPolicy = $this->serverFirewall->inputPolicy($server);

        if ($expectedPolicy === 'DROP' && ($options['policy_in'] ?? null) !== 'DROP') {
            $problems[] = 'firewall_policy_open';
        } elseif ($expectedPolicy !== null && (
            ($expectedPolicy === 'ACCEPT' && ($options['policy_in'] ?? null) !== 'ACCEPT')
            || (($options['policy_out'] ?? 'ACCEPT') !== 'ACCEPT')
        )) {
            $problems[] = 'firewall_policy_differs';
        }

        foreach (QemuResource::setsOf($isolationRules) as $name) {
            $entries = $isolation[$name];
            $actualEntries = in_array($name, $sets, true) ? array_map(Cidr::canonical(...), $guest->ipsetEntries($server->vmid, $name)) : null;

            if ($actualEntries === null || array_diff($entries, $actualEntries) !== [] || array_diff($actualEntries, $entries) !== []) {
                $problems[] = 'isolation_sets_differ';

                break;
            }
        }

        $expected = [];
        $missing = [];
        $extra = [];
        foreach ($cards as $index => $card) {
            $wanted = array_map(fn (IpAddress $ip) => self::normalize($ip->address), $card['addresses']);
            $link = NetworkConfig::linkLocalAddress($card['mac']);
            if ($index > 0 && $link !== null) {
                $wanted[] = $link;
            }
            $actual = array_values(array_filter(
                array_map(self::normalize(...), in_array('ipfilter-net'.$index, $sets, true) ? $guest->antiSpoofingAddresses($server->vmid, $index) : []),
                fn (string $ip) => $index > 0 || $ip !== $link,
            ));
            if (array_diff($wanted, $actual) !== [] || array_diff($actual, $wanted) !== []) {
                $cardProblems['net'.$index][] = 'addresses_differ';
            }
            $expected = [...$expected, ...$wanted];
            $missing = [...$missing, ...array_diff($wanted, $actual)];
            $extra = [...$extra, ...array_diff($actual, $wanted)];
        }
        if ($missing !== [] || $extra !== []) {
            $problems[] = 'addresses_differ';
        }

        return ['problems' => array_values(array_unique($problems)), 'expected' => $expected, 'missing' => $missing, 'extra' => $extra, 'cards' => $cardProblems, 'differences' => $differences, 'repair' => $differences === [] ? null : $this->repair($guest, $server, $config)];
    }

    /**
     * How a differing card is put right: `apply_again` by the panel;
     * `container` only in Proxmox, as containers have no address tasks; `mac`
     * once net0 has its recorded MAC address again in Proxmox, since until
     * then nothing ties the VM to the server and every task is refused.
     *
     * @param  array<string, mixed>  $config
     */
    private function repair(QemuResource|LxcResource $guest, Server $server, array $config): string
    {
        if ($guest instanceof LxcResource) {
            return 'container';
        }

        try {
            $this->ownership->assertConfig($config, $server);
        } catch (ForeignVm) {
            return 'mac';
        }

        return 'apply_again';
    }

    /**
     * What a card has against what the panel recorded (docs/adr/0076). A card
     * whose MAC address the panel does not know yet, or without an address
     * (no bridge known), is not compared in that point.
     *
     * @param  array{bridge: string|null, vlan_tag: int|null, mac: string|null, addresses: list<IpAddress>}  $card
     * @return array<string, array{string|null, string|null}> expected and found per problem
     */
    private static function differences(string $value, array $card, ?int $nodeId): array
    {
        $options = [];

        foreach (explode(',', $value) as $part) {
            [$key, $text] = array_pad(explode('=', trim($part), 2), 2, '');
            $options[$key] = $text;
        }

        $differences = [];

        if ($card['bridge'] !== null) {
            $bridge = $options['bridge'] ?? null;
            $vlan = isset($options['tag']) ? (int) $options['tag'] : null;

            if ($bridge !== $card['bridge']) {
                $differences['network_card_bridge_mismatch'] = [$card['bridge'], $bridge];
            }

            if ($vlan !== $card['vlan_tag']) {
                $differences['network_card_vlan_mismatch'] = [
                    $card['vlan_tag'] === null ? null : (string) $card['vlan_tag'],
                    $vlan === null ? null : (string) $vlan,
                ];
            } elseif ($vlan === null && ($options['trunks'] ?? null) !== '1' && NetworkBridge::needsClosedTrunk($nodeId, $bridge)) {
                $differences['network_card_trunk_open'] = ['1', $options['trunks'] ?? null];
            }
        }

        $mac = (new NetworkConfig)->macAddress(['net0' => $value]);

        if ($card['mac'] !== null && strcasecmp((string) $mac, $card['mac']) !== 0) {
            $differences['network_card_mac_mismatch'] = [strtolower($card['mac']), $mac];
        }

        return $differences;
    }

    /**
     * One spelling per address, so "2001:db8:0::5" and "2001:db8::5" compare equal.
     */
    private static function normalize(string $address): string
    {
        $packed = @inet_pton($address);

        return $packed === false ? $address : (string) inet_ntop($packed);
    }
}
