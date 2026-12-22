<?php

declare(strict_types=1);

namespace Tests\Feature\Proxmox;

use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\ProxmoxConnection;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A token with VM rights on its resource pool only (docs/adr/0071) gets 403
 * both for a VMID nobody uses and for a guest outside the pool: Proxmox checks
 * the permission before it looks for the guest (PVE 9.3.1, 2026-12-22).
 */
class PoolOnlyTokenTest extends TestCase
{
    private function client(): ProxmoxClient
    {
        return app(ProxmoxClientFactory::class)->make(new ProxmoxConnection(
            hosts: ['pve1.example.com'],
            port: 8006,
            tokenId: 'proxmotion@pve!panel',
            tokenSecret: 'secret-token-value',
            resourcePool: 'customers',
        ));
    }

    private function fakeProxmox(int $configStatus, string $message, int $nextIdStatus): void
    {
        // Proxmox puts the message in the HTTP status line.
        Http::preventStrayRequests()->fake(fn (Request $request) => str_contains($request->url(), '/cluster/nextid')
            ? Http::response(['data' => $nextIdStatus === 200 ? '150' : null], $nextIdStatus)
            : Create::promiseFor(new Psr7Response($configStatus, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', $message)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function guests(): array
    {
        return ['vm' => ['qemu'], 'container' => ['lxc']];
    }

    #[DataProvider('guests')]
    public function test_a_free_vmid_answering_403_is_a_missing_guest(string $type): void
    {
        $this->fakeProxmox(403, 'Permission check failed (/vms/150, VM.Audit)', 200);

        $this->assertNull($this->client()->{$type}('pve1')->config(150));
    }

    #[DataProvider('guests')]
    public function test_a_guest_outside_the_pool_is_never_taken_for_missing(string $type): void
    {
        $this->fakeProxmox(403, 'Permission check failed (/vms/150, VM.Audit)', 400);

        $this->expectException(ProxmoxRequestFailed::class);
        $this->expectExceptionMessage('VM 150 is not in the resource pool customers');
        $this->client()->{$type}('pve1')->config(150);
    }

    #[DataProvider('guests')]
    public function test_another_missing_privilege_stays_an_error(string $type): void
    {
        $this->fakeProxmox(403, 'Permission check failed (/, Sys.Audit)', 200);

        $this->expectException(ProxmoxRequestFailed::class);
        $this->client()->{$type}('pve1')->config(150);
    }

    #[DataProvider('guests')]
    public function test_a_token_with_wider_rights_still_reads_does_not_exist(string $type): void
    {
        $this->fakeProxmox(500, "Configuration file 'nodes/pve1/{$type}/150.conf' does not exist", 500);

        $this->assertNull($this->client()->{$type}('pve1')->config(150));
    }
}
