<?php

declare(strict_types=1);

namespace Example\ServerSummary;

use Proxmotion\Extension\ModuleExtension;
use Proxmotion\Extension\ModuleRequest;
use Proxmotion\Extension\ModuleResponse;
use Proxmotion\Extension\Panel;

final class Extension implements ModuleExtension
{
    /** Pages of 50 servers. A call may ask the panel 100 times and take 15 seconds. */
    private const int PAGES = 40;

    public function handle(Panel $panel, ModuleRequest $request): ModuleResponse
    {
        return match ($request->name) {
            'summary' => $this->summary($panel),
            'note.save' => $this->save($panel, $request->body),
            default => new ModuleResponse(null, 404),
        };
    }

    private function summary(Panel $panel): ModuleResponse
    {
        $states = [];
        $page = 1;
        do {
            // Only the servers in the scope of the administrator who opened the page.
            $servers = $panel->servers([], $page);
            foreach ($servers as $server) {
                $states[$server['status']] = ($states[$server['status']] ?? 0) + 1;
            }
        } while (count($servers) === 50 && ++$page <= self::PAGES);

        return new ModuleResponse([
            'states' => (object) $states,
            'complete' => $page <= self::PAGES,
            'note' => $panel->store->get('note') ?? '',
        ]);
    }

    private function save(Panel $panel, mixed $body): ModuleResponse
    {
        $note = is_array($body) ? ($body['note'] ?? null) : null;
        if (! is_string($note) || strlen($note) > 2000) {
            return new ModuleResponse(['error' => 'note'], 422);
        }
        $panel->store->put('note', $note);

        return new ModuleResponse(['note' => $note]);
    }
}
