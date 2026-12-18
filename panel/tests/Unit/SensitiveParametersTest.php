<?php

namespace Tests\Unit;

use App\Domain\Servers\GuestScripts;
use App\Proxmox\Data\VncProxyTicket;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\Resources\GuestAgentResource;
use App\Proxmox\Resources\QemuResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;

/**
 * Passwords, script input and the parameters sent to Proxmox (cipassword,
 * token secrets) never appear in stack traces.
 */
class SensitiveParametersTest extends TestCase
{
    /**
     * @return array<string, array{class-string, string, string}>
     */
    public static function parameters(): array
    {
        return [
            'GuestAgentResource::setUserPassword' => [GuestAgentResource::class, 'setUserPassword', 'password'],
            'GuestAgentResource::exec' => [GuestAgentResource::class, 'exec', 'input'],
            'GuestAgentResource::run' => [GuestAgentResource::class, 'run', 'input'],
            'GuestAgentResource::writeFile' => [GuestAgentResource::class, 'writeFile', 'content'],
            'GuestAgentResource::post' => [GuestAgentResource::class, 'post', 'data'],
            'GuestScripts::run' => [GuestScripts::class, 'run', 'input'],
            'GuestScripts::runScript' => [GuestScripts::class, 'runScript', 'input'],
            'GuestScripts::execute' => [GuestScripts::class, 'execute', 'input'],
            'GuestScripts::runOnLinux' => [GuestScripts::class, 'runOnLinux', 'input'],
            'GuestScripts::runOnWindows' => [GuestScripts::class, 'runOnWindows', 'input'],
            'QemuResource::updateConfig' => [QemuResource::class, 'updateConfig', 'params'],
            'ProxmoxClient::post' => [ProxmoxClient::class, 'post', 'data'],
            'ProxmoxClient::put' => [ProxmoxClient::class, 'put', 'data'],
            'ProxmoxClient::request' => [ProxmoxClient::class, 'request', 'params'],
            'ProxmoxClient::send' => [ProxmoxClient::class, 'send', 'params'],
            'ProxmoxClient::formEncode' => [ProxmoxClient::class, 'formEncode', 'params'],
            'VncProxyTicket::fromApi' => [VncProxyTicket::class, 'fromApi', 'data'],
        ];
    }

    /**
     * @param  class-string  $class
     */
    #[DataProvider('parameters')]
    public function test_the_parameter_is_hidden_from_stack_traces(string $class, string $method, string $parameter)
    {
        foreach ((new ReflectionMethod($class, $method))->getParameters() as $candidate) {
            if ($candidate->getName() === $parameter) {
                $this->assertNotEmpty($candidate->getAttributes(SensitiveParameter::class), "{$class}::{$method}(\${$parameter})");

                return;
            }
        }

        $this->fail("{$class}::{$method} has no parameter \${$parameter}.");
    }
}
