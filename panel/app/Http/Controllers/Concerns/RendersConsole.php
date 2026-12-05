<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Domain\Servers\ConsoleSessions;
use App\Domain\Servers\ConsoleUnavailable;
use App\Domain\Settings\PanelSettings;
use App\Enums\GuestType;
use App\Models\ApiToken;
use App\Models\Server;
use App\Models\User;
use App\Proxmox\Exceptions\ProxmoxException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use UnexpectedValueException;

/**
 * The noVNC console page. Every page load (and every reconnect) opens a new
 * console session (docs/adr/0002).
 */
trait RendersConsole
{
    protected function consolePage(Request $request, Server $server, User|ApiToken $actor, ?string $backUrl, bool $recovery = false, ?Carbon $maxExpiresAt = null): Response
    {
        $console = null;
        $error = null;

        try {
            $ticket = app(ConsoleSessions::class)->open($server, $actor, $request->ip(), $recovery, $maxExpiresAt);
            $console = [
                'url' => $this->websocketUrl($request).'?'.http_build_query(['ticket' => $ticket->ticket]),
                ...($ticket->password !== null ? ['password' => $ticket->password] : []),
                'expires_at' => $ticket->expiresAt->toIso8601String(),
            ];
        } catch (ConsoleUnavailable $e) {
            $error = __($e->getMessage());
        } catch (ProxmoxException|UnexpectedValueException $e) {
            report($e);
            $error = __('The console could not be opened. Make sure the server is running.');
        }

        return $this->renderConsole($server, $console, $error, $backUrl, $recovery);
    }

    /**
     * @param  array{url: string, password?: string, expires_at: string}|null  $console
     * @param  array<mixed>|string|null  $error  translated, as __() returns it
     */
    protected function renderConsole(Server $server, ?array $console, array|string|null $error, ?string $backUrl, bool $recovery = false): Response
    {
        return Inertia::render($server->guest_type === GuestType::Lxc && $backUrl !== null ? 'console/Terminal' : 'console/Show', [
            'server' => ['uuid' => $server->uuid, 'hostname' => $server->hostname],
            'console' => $console,
            'error' => $error,
            'idleMinutes' => (int) PanelSettings::get('console_idle_minutes'),
            'backUrl' => $backUrl,
            ...($recovery ? ['recovery' => true] : []),
        ]);
    }

    private function websocketUrl(Request $request): string
    {
        $configured = config('proxmotion.console.websocket_url');

        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, '/');
        }

        return ($request->isSecure() ? 'wss' : 'ws').'://'.$request->getHttpHost().'/console-ws';
    }
}
