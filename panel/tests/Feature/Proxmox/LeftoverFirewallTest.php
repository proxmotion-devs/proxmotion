<?php

declare(strict_types=1);

namespace Tests\Feature\Proxmox;

use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\ProxmoxConnection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Proxmox keeps /etc/pve/firewall/<vmid>.fw after `remote_migrate` with
 * delete=1 (PVE 9.3.1, 2026-12-16), and a container created later with that
 * VMID gets the old guest's rules, IP sets, aliases and options.
 */
class LeftoverFirewallTest extends TestCase
{
    private const BASE = 'https://pve1.example.com:8006/api2/json/nodes/pve1/lxc/150/firewall';

    private function client(): ProxmoxClient
    {
        return app(ProxmoxClientFactory::class)->make(new ProxmoxConnection(
            hosts: ['pve1.example.com'],
            port: 8006,
            tokenId: 'proxmotion@pve!panel',
            tokenSecret: 'secret-token-value',
        ));
    }

    /**
     * @param  array<string, mixed>  $file
     * @return list<string> the writes sent, as "METHOD path [body]"
     */
    private function clean(array $file): array
    {
        $writes = [];

        Http::preventStrayRequests()->fake(function (Request $request) use ($file, &$writes) {
            $path = substr($request->url(), strlen(self::BASE));

            if ($request->method() !== 'GET') {
                $writes[] = trim($request->method().' '.$path.' '.($request->method() === 'PUT' ? http_build_query($request->data()) : ''));

                return Http::response(['data' => null]);
            }

            return Http::response(['data' => match (true) {
                $path === '/rules' => $file['rules'],
                $path === '/ipset' => array_map(fn (string $name) => ['name' => $name], array_keys($file['ipsets'])),
                str_starts_with($path, '/ipset/') => array_map(fn (string $cidr) => ['cidr' => $cidr], $file['ipsets'][rawurldecode(substr($path, 7))] ?? []),
                $path === '/aliases' => array_map(fn (string $name) => ['name' => $name, 'cidr' => '192.0.2.0/24'], $file['aliases']),
                $path === '/options' => $file['options'],
                default => throw new \RuntimeException('Unexpected request: '.$path),
            }]);
        });

        $this->client()->lxc('pve1')->removeLeftoverFirewall(150);

        return $writes;
    }

    public function test_what_another_guest_left_is_deleted_and_the_panels_own_is_kept()
    {
        $writes = $this->clean([
            'rules' => [
                ['pos' => 0, 'type' => 'in', 'action' => 'ACCEPT', 'dport' => '3306', 'comment' => 'opened by hand'],
                ['pos' => 1, 'type' => 'in', 'action' => 'ACCEPT', 'dport' => '22', 'comment' => 'Proxmotion: SSH'],
                ['pos' => 2, 'type' => 'in', 'action' => 'ACCEPT', 'source' => '+trusted'],
            ],
            'ipsets' => ['ipfilter-net0' => ['203.0.113.9'], 'trusted' => ['198.51.100.7'], 'pm-isolated' => ['203.0.113.10']],
            'aliases' => ['office'],
            'options' => ['enable' => 1, 'policy_in' => 'DROP', 'log_level_in' => 'info'],
        ]);

        $this->assertSame([
            'DELETE /rules/2',
            'DELETE /rules/0',
            'DELETE /ipset/trusted/198.51.100.7',
            'DELETE /ipset/trusted',
            'DELETE /aliases/office',
            'PUT /options delete='.rawurlencode('enable,log_level_in,policy_in'),
        ], $writes);
    }

    public function test_a_new_guest_without_a_leftover_file_gets_no_writes()
    {
        $this->assertSame([], $this->clean(['rules' => [], 'ipsets' => [], 'aliases' => [], 'options' => []]));
    }
}
