<?php

declare(strict_types=1);

namespace App\Domain\Servers;

use App\Domain\Access\AccessScope;
use App\Domain\Settings\PanelSettings;
use App\Enums\ApiScope;
use App\Enums\GuestType;
use App\Enums\Permission;
use App\Enums\ServerStatus;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\User;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\VmOwnership;
use App\Proxmox\Data\TerminalProxyTicket;
use App\Proxmox\Exceptions\ProxmoxAuthenticationFailed;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\ReachableHosts;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache as CacheFacade;
use Illuminate\Support\Str;

/**
 * Browser console sessions (docs/adr/0002). Opening a console asks Proxmox for a
 * console listener and hides its details behind a short-lived, single-use ticket that
 * only the console proxy can redeem. One session per server: opening a new one
 * ends the previous one at its next heartbeat.
 */
final readonly class ConsoleSessions
{
    public function __construct(
        private ProxmoxClientFactory $clients,
        private Cache $cache,
        private StringEncrypter $encrypter,
    ) {}

    /**
     * @throws ProxmoxException when Proxmox refuses (e.g. the VM is not running)
     */
    public function open(Server $server, User|ApiToken $actor, ?string $ipAddress = null, bool $recovery = false, ?Carbon $maxExpiresAt = null): ConsoleTicket
    {
        $server->loadMissing(['cluster', 'node']);

        $terminal = $server->guest_type === GuestType::Lxc;
        if ($recovery && ! $terminal) {
            throw new ConsoleUnavailable('The recovery console is available for LXC containers.');
        }

        // Never the console of another customer's VM under the same VMID (a container's
        // ownership is checked by openTerminal() on its live configuration).
        if (! $terminal) {
            try {
                app(VmOwnership::class)->assertServer($this->clients->forCluster($server->cluster), $server);
            } catch (ForeignVm $e) {
                throw new ConsoleUnavailable($e->getMessage());
            }
        }

        $proxy = $terminal
            ? $this->openTerminal($server, $actor, $recovery)
            : $this->clients->forCluster($server->cluster)->qemu($server->node->name)->vncProxy($server->vmid);

        $ticket = Str::random(64);
        $session = Str::random(40);
        $expiresAt = Carbon::now()->addMinutes($this->maxMinutes());

        if ($maxExpiresAt !== null && $maxExpiresAt->lt($expiresAt)) {
            $expiresAt = $maxExpiresAt;
        }
        $connection = $server->cluster->connection();
        $path = '/nodes/'.rawurlencode($server->node->name)."/{$server->guest_type->value}/{$server->vmid}/vncwebsocket?".http_build_query([
            'port' => $proxy->port,
            'vncticket' => $proxy->ticket,
        ]);

        $this->cache->put($this->ticketKey($ticket), $this->encrypter->encryptString((string) json_encode([
            'session' => $session,
            'server' => $server->uuid,
            'expires_at' => $expiresAt->toIso8601String(),
            'upstream' => [
                // Each cluster host in failover order; pveproxy forwards to the VM's node.
                'urls' => array_map(
                    fn (string $host) => (string) preg_replace('#^https://#', 'wss://', $connection->baseUrl($host)).$path,
                    ReachableHosts::order($connection->hosts, $connection->port),
                ),
                'authorization' => $connection->authorizationHeader(),
                'verify_tls' => $connection->verifyTls,
                ...($proxy instanceof TerminalProxyTicket ? ['terminal' => ['user' => $proxy->user, 'ticket' => $proxy->ticket]] : []),
            ],
        ])), (int) config('proxmotion.console.ticket_seconds'));

        $this->cache->put($this->sessionKey($session), [
            'server_id' => $server->id,
            // Admins open consoles in the panel; customers through a link from the billing API (docs/adr/0008).
            ...($actor instanceof User
                ? ['user_id' => $actor->id, 'session_epoch' => (int) ($actor->session_epoch ?? 0)]
                : ['api_token_id' => $actor->id]),
        ], $expiresAt);
        $this->cache->put($this->currentSessionKey($server), $session, $expiresAt);

        AuditLog::record($recovery ? 'console.recovery_opened' : 'console.opened', $actor, $server, ['hostname' => $server->hostname], $ipAddress);

        return new ConsoleTicket($ticket, $proxy instanceof TerminalProxyTicket ? null : $proxy->password, $expiresAt);
    }

    private function openTerminal(Server $server, User|ApiToken $actor, bool $recovery): TerminalProxyTicket
    {
        if (! $actor instanceof User) {
            throw new ConsoleUnavailable('The LXC console is available in the admin panel.');
        }

        $resource = $this->clients->forCluster($server->cluster)->lxc($server->node->name);
        try {
            if (($resource->status($server->vmid)['status'] ?? null) !== 'running') {
                throw new ConsoleUnavailable('Start the container before opening its console.');
            }

            $config = $resource->config($server->vmid, current: true);
            if ($config === null || $config === []) {
                throw new ConsoleUnavailable('The console mode could not be verified in Proxmox.');
            }

            if (! is_string($config['description'] ?? null) || ! $server->matchesLxcDescription($config['description'])) {
                throw new ConsoleUnavailable('The LXC container ownership could not be verified.');
            }

            $mode = $config['cmode'] ?? 'tty';
            if ($recovery) {
                if ($mode !== 'shell') {
                    throw new ConsoleUnavailable('Ask your Proxmox administrator to enable Shell console mode for this container.');
                }

                return $resource->terminalProxy($server->vmid);
            }

            if (! in_array($mode, ['tty', 'console'], true)) {
                throw new ConsoleUnavailable('The panel only opens a standard LXC console. Choose tty or console mode in Proxmox.');
            }
            $disabled = $mode === 'tty'
                ? in_array($config['tty'] ?? null, [0, '0'], true)
                : in_array($config['console'] ?? null, [false, 0, '0'], true);
            if ($disabled) {
                throw new ConsoleUnavailable('Enable the container console in Proxmox before opening it.');
            }

            return $resource->terminalProxy($server->vmid);
        } catch (ProxmoxAuthenticationFailed $e) {
            throw new ConsoleUnavailable('Proxmox rejected the API token. Check the token ID, secret and its permissions.', previous: $e);
        } catch (ProxmoxRequestFailed $e) {
            if ($e->status === 403) {
                throw new ConsoleUnavailable('Proxmox denied console access. Check the API token permissions, including VM.Console.', previous: $e);
            }

            throw $e;
        }
    }

    /**
     * Exchange a ticket for the upstream connection details. Works only once.
     *
     * @return array<string, mixed>|null
     */
    public function redeem(string $ticket): ?array
    {
        $key = $this->ticketKey($ticket);

        $payload = CacheFacade::lock("{$key}:lock", 5)->get(fn () => $this->cache->pull($key));

        if (! is_string($payload)) {
            return null;
        }

        $data = json_decode($this->encrypter->decryptString($payload), true);

        if (! is_array($data) || ! is_string($data['session'] ?? null) || ! $this->isActive($data['session'])) {
            return null;
        }

        // The proxy counts the seconds left itself: its host's clock may be wrong (docs/adr/0077).
        return [...$data, 'expires_in' => max(0, Carbon::parse((string) ($data['expires_at'] ?? 'now'))->getTimestamp() - Carbon::now()->getTimestamp())];
    }

    /**
     * Whether a session may continue: it has not expired, it is still the
     * newest session of its server, the server is active, and the user may
     * still open its console (or the API token that issued the link is still
     * usable for consoles).
     */
    public function isActive(string $session): bool
    {
        $state = $this->cache->get($this->sessionKey($session));

        if (! is_array($state) || ! is_int($state['server_id'] ?? null)) {
            return false;
        }

        $server = Server::query()->find($state['server_id']);

        if ($server === null || $server->status !== ServerStatus::Active || $this->cache->get($this->currentSessionKey($server)) !== $session) {
            return false;
        }

        if (is_int($state['user_id'] ?? null)) {
            $user = User::query()->find($state['user_id']);

            if ($user === null || $user->isDisabled()) {
                return false;
            }

            if (is_int($state['session_epoch'] ?? null) && (int) $user->session_epoch !== $state['session_epoch']) {
                return false;
            }

            return $user->hasPermission(Permission::ServersConsole)
                && AccessScope::for($user)->allows($server)
                && $user->can('console', $server);
        }

        return ApiToken::usableFor($state['api_token_id'] ?? null, ApiScope::ServersSecrets) !== null;
    }

    private function maxMinutes(): int
    {
        return max(1, (int) PanelSettings::get('console_max_minutes'));
    }

    private function ticketKey(string $ticket): string
    {
        return 'console:ticket:'.hash('sha256', $ticket);
    }

    private function sessionKey(string $session): string
    {
        return 'console:session:'.hash('sha256', $session);
    }

    private function currentSessionKey(Server $server): string
    {
        return "console:server:{$server->id}";
    }
}
