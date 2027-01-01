<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Extensions\ExtensionPackages;
use App\Domain\Extensions\ExtensionProcess;
use App\Domain\Extensions\ModuleBroker;
use App\Domain\Extensions\Modules;
use App\Models\Extension;
use App\Models\Server;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ModuleReportController extends ApiController
{
    public function __invoke(Request $request, Extension $extension, string $report, Server $server, Modules $modules, ExtensionProcess $process, ExtensionPackages $packages): JsonResponse
    {
        abort_unless($extension->module_billing && $server->billing_system_id === $this->token($request)->billing_system_id && in_array($server->node_id, $extension->module_nodes ?? [], true), 404);
        $manifest = $modules->open($extension)->manifest;
        $route = array_find($manifest->module->routes ?? [], fn (array $item): bool => $item['billing'] && $item['name'] === $report) ?? abort(404);
        // No administrator identity, store, inventory list, feeds or actions.
        $broker = new class($server) implements ModuleBroker
        {
            public function __construct(private readonly Server $server) {}

            public function answer(array $call): mixed
            {
                abort_unless(($call['method'] ?? null) === 'server' && ($call['uuid'] ?? null) === $this->server->uuid, 403);

                return $this->server->only(['uuid', 'hostname', 'status', 'cpu_cores', 'memory_mib', 'disk_mib']);
            }
        };
        try {
            $answer = $process->call($packages->path($extension->key, $manifest->version), $manifest, $broker, [
                'name' => $route['name'], 'manage' => false, 'params' => ['id' => $server->uuid],
            ], 'GET', null);

            return response()->json($answer, 200, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable) {
            return response()->json(['message' => 'Module report unavailable.'], 502);
        }
    }
}
