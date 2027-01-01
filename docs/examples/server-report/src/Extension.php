<?php

declare(strict_types=1);

namespace Example\ServerReport;

use Proxmotion\Extension\ModuleExtension;
use Proxmotion\Extension\ModuleRequest;
use Proxmotion\Extension\ModuleResponse;
use Proxmotion\Extension\Panel;

final class Extension implements ModuleExtension
{
    public function handle(Panel $panel, ModuleRequest $request): ModuleResponse
    {
        if ($request->name === 'setup') {
            $panel->store->migrate(0, ['compact' => true]);

            return new ModuleResponse(null, 204);
        }

        if ($request->name !== 'status') {
            return new ModuleResponse(null, 404);
        }

        $server = $panel->server($request->params['id']);

        return $server === null
            ? new ModuleResponse(null, 404)
            : new ModuleResponse(['status' => $server['status']]);
    }
}
