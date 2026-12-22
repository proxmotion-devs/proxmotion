<?php

namespace Tests\Feature\Api\V1;

use App\Enums\ApiScope;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every endpoint refuses a token without its scope (AGENTS.md 7.1).
 */
class ScopeTest extends ApiTestCase
{
    /**
     * @return array<string, array{string, string, ApiScope}>
     */
    public static function endpoints(): array
    {
        return [
            'status' => ['GET', '/api/v1/status', ApiScope::ServersRead],
            'list packages' => ['GET', '/api/v1/packages', ApiScope::CatalogRead],
            'list locations' => ['GET', '/api/v1/locations', ApiScope::CatalogRead],
            'list OS templates' => ['GET', '/api/v1/os-templates', ApiScope::CatalogRead],
            'list apps' => ['GET', '/api/v1/apps', ApiScope::CatalogRead],
            'list firewall rule sets' => ['GET', '/api/v1/firewall-rulesets', ApiScope::CatalogRead],
            'show the firewall' => ['GET', '/api/v1/servers/{server}/firewall', ApiScope::ServersRead],
            'change the firewall' => ['PUT', '/api/v1/servers/{server}/firewall', ApiScope::ServersWrite],
            'apply a rule set' => ['POST', '/api/v1/servers/{server}/firewall/ruleset', ApiScope::ServersWrite],
            'show the SSH keys' => ['GET', '/api/v1/servers/{server}/ssh-keys', ApiScope::ServersRead],
            'change the SSH keys' => ['PUT', '/api/v1/servers/{server}/ssh-keys', ApiScope::ServersWrite],
            'usage history' => ['GET', '/api/v1/servers/{server}/usage', ApiScope::ServersRead],
            'list snapshots' => ['GET', '/api/v1/servers/{server}/snapshots', ApiScope::ServersRead],
            'take a snapshot' => ['POST', '/api/v1/servers/{server}/snapshots', ApiScope::ServersWrite],
            'roll back to a snapshot' => ['POST', '/api/v1/servers/{server}/snapshots/00000000-0000-0000-0000-000000000000/rollback', ApiScope::ServersWrite],
            'delete a snapshot' => ['DELETE', '/api/v1/servers/{server}/snapshots/00000000-0000-0000-0000-000000000000', ApiScope::ServersWrite],
            'list backups' => ['GET', '/api/v1/servers/{server}/backups', ApiScope::ServersRead],
            'take a backup' => ['POST', '/api/v1/servers/{server}/backups', ApiScope::ServersWrite],
            'restore a backup' => ['POST', '/api/v1/servers/{server}/backups/00000000-0000-0000-0000-000000000000/restore', ApiScope::ServersWrite],
            'delete a backup' => ['DELETE', '/api/v1/servers/{server}/backups/00000000-0000-0000-0000-000000000000', ApiScope::ServersWrite],
            'list installed apps' => ['GET', '/api/v1/servers/{server}/apps', ApiScope::ServersRead],
            'install an app' => ['POST', '/api/v1/servers/{server}/apps', ApiScope::ServersWrite],
            'list app entitlements' => ['GET', '/api/v1/servers/{server}/app-entitlements', ApiScope::ServersRead],
            'grant an app' => ['POST', '/api/v1/servers/{server}/app-entitlements', ApiScope::ServersWrite],
            'revoke an app' => ['DELETE', '/api/v1/servers/{server}/app-entitlements/openvpn', ApiScope::ServersWrite],
            'list servers' => ['GET', '/api/v1/servers', ApiScope::ServersRead],
            'show a server' => ['GET', '/api/v1/servers/{server}', ApiScope::ServersRead],
            'show a task' => ['GET', '/api/v1/tasks/{task}', ApiScope::ServersRead],
            'create a server' => ['POST', '/api/v1/servers', ApiScope::ServersWrite],
            'terminate' => ['DELETE', '/api/v1/servers/{server}', ApiScope::ServersWrite],
            'suspend' => ['POST', '/api/v1/servers/{server}/suspend', ApiScope::ServersWrite],
            'unsuspend' => ['POST', '/api/v1/servers/{server}/unsuspend', ApiScope::ServersWrite],
            'power' => ['POST', '/api/v1/servers/{server}/power', ApiScope::ServersWrite],
            'reinstall' => ['POST', '/api/v1/servers/{server}/reinstall', ApiScope::ServersWrite],
            'change resources' => ['POST', '/api/v1/servers/{server}/package', ApiScope::ServersWrite],
            'primary address' => ['POST', '/api/v1/servers/{server}/primary-address', ApiScope::ServersWrite],
            'hostname' => ['POST', '/api/v1/servers/{server}/hostname', ApiScope::ServersWrite],
            'reset the password' => ['POST', '/api/v1/servers/{server}/password', ApiScope::ServersWrite],
            'set rDNS' => ['POST', '/api/v1/servers/{server}/rdns', ApiScope::ServersWrite],
            'fetch the password' => ['GET', '/api/v1/servers/{server}/password', ApiScope::ServersSecrets],
            'console link' => ['POST', '/api/v1/servers/{server}/console', ApiScope::ServersSecrets],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_the_endpoint_requires_its_scope(string $method, string $uri, ApiScope $scope)
    {
        $server = $this->provisionedServer();
        $uri = str_replace(['{server}', '{task}'], [$server->uuid, $server->tasks()->firstOrFail()->uuid], $uri);
        $tasks = $server->tasks()->count();

        [, $withoutScope] = $this->issueToken(array_values(array_filter(ApiScope::cases(), fn (ApiScope $other) => $other !== $scope)));

        $this->api($method, $uri, secret: $withoutScope)
            ->assertForbidden()
            ->assertExactJson(['message' => "This token does not have the {$scope->value} scope."]);

        $this->assertSame($tasks, $server->tasks()->count(), 'A refused request started a task.');

        [, $onlyScope] = $this->issueToken([$scope]);
        $this->assertNotSame(403, $this->api($method, $uri, secret: $onlyScope)->status(), 'The scope alone is not enough.');
    }

    public function test_catalog_endpoints_require_servers_read_when_server_is_sent_in_json_body(): void
    {
        $server = $this->provisionedServer();
        [, $catalogOnly] = $this->issueToken([ApiScope::CatalogRead]);

        foreach (['/api/v1/apps', '/api/v1/os-templates'] as $endpoint) {
            $this->api('GET', $endpoint, ['server' => $server->uuid], secret: $catalogOnly)
                ->assertForbidden()
                ->assertExactJson(['message' => 'This token does not have the '.ApiScope::ServersRead->value.' scope.']);
        }
    }
}
