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
use Symfony\Component\HttpFoundation\Response;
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

        return $this->renderConsole($server, $console, $error, $backUrl, $recovery, showHostname: true);
    }

    /**
     * @param  array{url: string, password?: string, expires_at: string}|null  $console
     * @param  array<mixed>|string|null  $error  translated, as __() returns it
     * @param  bool  $showHostname  false for visitors without a console grant, who learn nothing of the server
     */
    protected function renderConsole(Server $server, ?array $console, array|string|null $error, ?string $backUrl, bool $recovery = false, bool $showHostname = true): Response
    {
        // The page holds a console ticket and password: kept out of the browser's
        // history in plain text (encrypted, the key dropped on sign-out) and out of
        // every cache, so Back or a shared machine never shows them again.
        // Inertia encrypts with the Web Crypto API, which browsers offer only on
        // secure origins: over plain HTTP it would leave the page blank, so the
        // page then relies on no-store alone.
        if (request()->secure()) {
            Inertia::encryptHistory();
        }

        $response = Inertia::render($server->guest_type === GuestType::Lxc && $backUrl !== null ? 'console/Terminal' : 'console/Show', [
            'server' => ['uuid' => $server->uuid, 'hostname' => $showHostname ? $server->hostname : null],
            'console' => $console,
            'error' => $error,
            'idleMinutes' => (int) PanelSettings::get('console_idle_minutes'),
            'keyboard' => (string) PanelSettings::get('console_keyboard'),
            'backUrl' => $backUrl,
            ...($recovery ? ['recovery' => true] : []),
        ])->toResponse(request());

        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function websocketUrl(Request $request): string
    {
        $configured = config('proxmotion.console.websocket_url');

        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, '/');
        }

        $parts = parse_url((string) config('app.url'));

        if (is_array($parts) && is_string($parts['host'] ?? null) && $parts['host'] !== '') {
            $scheme = ($parts['scheme'] ?? null) === 'https' || $request->isSecure() ? 'wss' : 'ws';
            $port = isset($parts['port']) ? ':'.$parts['port'] : '';

            return "{$scheme}://{$parts['host']}{$port}/console-ws";
        }

        return ($request->isSecure() ? 'wss' : 'ws').'://'.$request->getHttpHost().'/console-ws';
    }
}
