<?php

declare(strict_types=1);

namespace App\Proxmox\Resources;

use App\Proxmox\Data\GuestExecStatus;
use App\Proxmox\Data\GuestFile;
use App\Proxmox\Data\GuestFileSystem;
use App\Proxmox\Data\GuestNetworkInterface;
use App\Proxmox\Data\GuestOsInfo;
use App\Proxmox\Exceptions\GuestAgentException;
use App\Proxmox\Exceptions\GuestCommandCancelled;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\ProxmoxClient;
use Closure;
use Illuminate\Support\Sleep;
use SensitiveParameter;

/**
 * The QEMU guest agent of VMs on one node, through the Proxmox API.
 *
 * Proxmox VE 9 checks VM.GuestAgent.* privileges (exec and set-user-password
 * need VM.GuestAgent.Unrestricted); older releases checked VM.Monitor.
 * Requests fail with a ProxmoxRequestFailed (HTTP 500) when the VM is not
 * running or its agent does not answer, and with a GuestAgentException when
 * the guest's qemu-ga settings block the command.
 */
final readonly class GuestAgentResource
{
    /** file-write accepts at most 61440 characters of (base64) content. */
    public const MAX_WRITE_BYTES = 46080;

    /** exec accepts at most 65536 characters of input-data. */
    public const MAX_INPUT_BYTES = 65536;

    /**
     * The most a FreeBSD guest takes in one write: its qemu-ga reads the
     * virtio console as a terminal at 9600 baud, whose input queue holds 1920
     * bytes, and a longer message is cut, after which the agent answers
     * nothing until it is restarted (FreeBSD 14.4, qemu-ga 11.1, 2026-12-10).
     * 1024 bytes are 1368 base64 characters, with room for the path.
     */
    public const FREEBSD_WRITE_BYTES = 1024;

    /** Appends $1.part to $1 and removes it: the later pieces of a write. */
    public const APPEND_SCRIPT = 'cat "$1.part" >> "$1" && rm -f "$1.part"';

    public function __construct(
        private ProxmoxClient $client,
        private string $node,
    ) {}

    /**
     * Whether the agent answers. Never throws for an agent that is down or a
     * stopped VM; a cluster that cannot be reached still throws.
     */
    public function ping(int $vmid): bool
    {
        try {
            $this->client->post($this->path($vmid, 'ping'));
        } catch (ProxmoxRequestFailed) {
            return false;
        }

        return true;
    }

    /**
     * Create or overwrite a file. The content is base64-encoded here so binary
     * data survives the trip. Content longer than $chunkBytes is written in
     * pieces (FREEBSD_WRITE_BYTES for FreeBSD guests).
     *
     * @throws GuestAgentException when the content is larger than one write allows
     */
    public function writeFile(int $vmid, string $file, #[SensitiveParameter] string $content, int $chunkBytes = self::MAX_WRITE_BYTES): void
    {
        if (strlen($content) > self::MAX_WRITE_BYTES) {
            throw GuestAgentException::fileTooLarge($file, strlen($content), self::MAX_WRITE_BYTES);
        }

        $chunkBytes = max(1, min($chunkBytes, self::MAX_WRITE_BYTES));
        $chunks = $content === '' ? [''] : str_split($content, $chunkBytes);

        // Later chunks go to a file of their own and are appended in the guest
        // with a POSIX shell (only guests with small writes get several).
        foreach ($chunks as $index => $chunk) {
            $this->post($vmid, 'file-write', [
                'file' => $index === 0 ? $file : $file.'.part',
                'content' => base64_encode($chunk),
                'encode' => 0,
            ]);

            if ($index > 0) {
                $this->runOrFail($vmid, ['sh', '-c', self::APPEND_SCRIPT, 'proxmotion-append', $file]);
            }
        }
    }

    /**
     * Read a file (up to 16 MiB; check GuestFile::$truncated).
     */
    public function readFile(int $vmid, string $file): GuestFile
    {
        $data = $this->get($vmid, 'file-read', ['file' => $file]);

        return GuestFile::fromApi(is_array($data) ? $data : []);
    }

    /**
     * Start a program in the guest and return its PID. The command is a list of
     * program and arguments; it is never run through a shell by the agent.
     *
     * @param  non-empty-list<string>  $command
     *
     * Arguments must be ASCII: on PVE 9.3.1 a guest-exec with any other
     * character times out and the agent answers nothing more until the guest
     * restarts, so such a command is refused before it is sent.
     *
     * @throws GuestAgentException when an argument is not ASCII or the input is too large
     */
    public function exec(int $vmid, array $command, #[SensitiveParameter] ?string $input = null): int
    {
        foreach ($command as $position => $argument) {
            if (preg_match('/[^\x00-\x7F]/', $argument) === 1) {
                throw GuestAgentException::nonAsciiArgument($position);
            }
        }

        $params = ['command' => $command];

        if ($input !== null) {
            if (strlen($input) > self::MAX_INPUT_BYTES) {
                throw GuestAgentException::inputTooLarge(strlen($input), self::MAX_INPUT_BYTES);
            }

            $params['input-data'] = $input;
        }

        $data = $this->post($vmid, 'exec', $params);

        return is_array($data) && is_numeric($data['pid'] ?? null) ? (int) $data['pid'] : 0;
    }

    public function execStatus(int $vmid, int $pid): GuestExecStatus
    {
        $data = $this->get($vmid, 'exec-status', ['pid' => $pid]);

        return GuestExecStatus::fromApi(is_array($data) ? $data : []);
    }

    /**
     * Run a short command and wait for it to exit. Long-running work (app
     * installs) is started detached instead and tracked through a status file.
     *
     * @param  non-empty-list<string>  $command
     * @param  (Closure(): bool)|null  $cancelled  asked while the command runs; true stops waiting (the command is left running)
     *
     * @throws GuestAgentException when the command is still running after the timeout
     * @throws GuestCommandCancelled when $cancelled said so
     */
    public function run(int $vmid, array $command, #[SensitiveParameter] ?string $input = null, int $timeoutSeconds = 60, int $pollSeconds = 1, ?Closure $cancelled = null): GuestExecStatus
    {
        $pid = $this->exec($vmid, $command, $input);
        $deadline = now()->addSeconds($timeoutSeconds);

        while (true) {
            $status = $this->execStatus($vmid, $pid);

            if ($status->exited) {
                return $status;
            }

            if ($cancelled !== null && $cancelled()) {
                throw new GuestCommandCancelled($pid);
            }

            if (now()->greaterThanOrEqualTo($deadline)) {
                throw GuestAgentException::commandTimedOut($pid, $timeoutSeconds);
            }

            Sleep::for($pollSeconds)->seconds();
        }
    }

    /**
     * run() for a command the next steps depend on (creating directories):
     * a non-zero exit throws with its error output instead of letting the
     * following file writes fail without the reason.
     *
     * @param  non-empty-list<string>  $command
     *
     * @throws GuestAgentException when the command fails or times out
     */
    public function runOrFail(int $vmid, array $command, int $timeoutSeconds = 60): GuestExecStatus
    {
        $status = $this->run($vmid, $command, timeoutSeconds: $timeoutSeconds);

        if (! $status->succeeded()) {
            throw GuestAgentException::commandFailed($vmid, $command, $status->exitCode, $status->stderr);
        }

        return $status;
    }

    /**
     * The guest's network interfaces with their MAC and IP addresses, as the
     * agent reports them (guest-network-get-interfaces).
     *
     * @return list<GuestNetworkInterface>
     */
    public function networkInterfaces(int $vmid): array
    {
        $data = $this->get($vmid, 'network-get-interfaces', []);
        $interfaces = is_array($data) && is_array($data['result'] ?? null) ? $data['result'] : [];

        return array_values(array_map(
            fn (array $interface) => GuestNetworkInterface::fromApi($interface),
            array_filter($interfaces, is_array(...)),
        ));
    }

    /**
     * The name the system calls itself (guest-get-host-name).
     */
    public function hostName(int $vmid): ?string
    {
        $data = $this->get($vmid, 'get-host-name', []);

        return GuestOsInfo::text(is_array($data) ? ($data['result']['host-name'] ?? null) : null);
    }

    /**
     * The operating system (guest-get-osinfo).
     */
    public function osInfo(int $vmid): GuestOsInfo
    {
        $data = $this->get($vmid, 'get-osinfo', []);

        return GuestOsInfo::fromApi(is_array($data) && is_array($data['result'] ?? null) ? $data['result'] : []);
    }

    /**
     * The guest's mounted file systems with their sizes, as the agent reports
     * them (guest-get-fsinfo).
     *
     * @return list<GuestFileSystem>
     */
    public function fileSystems(int $vmid, bool $freeBsd = false): array
    {
        $data = $this->get($vmid, 'get-fsinfo', []);
        $fileSystems = is_array($data) && is_array($data['result'] ?? null) ? $data['result'] : [];

        // FreeBSD's agent can return an embedded error even on HTTP success.
        if ($freeBsd && ($fileSystems['error']['class'] ?? null) === 'CommandNotFound') {
            $status = $this->run($vmid, ['/bin/df', '-kT', '/'], timeoutSeconds: 5);
            if ($status->exitCode !== 0 || $status->stdoutTruncated
                || ! preg_match('~^(\S+)\h+(\S+)\h+\d+\h+(\d{1,15})\h+(-?\d{1,15})\h+\d+%\h+/\h*$~m', $status->stdout, $row)) {
                return [];
            }

            $used = (int) $row[3] * 1024;
            $available = max(0, (int) $row[4]) * 1024;

            return [new GuestFileSystem($row[1], '/', $row[2], $used, $used + $available)];
        }

        return array_values(array_map(
            fn (array $fileSystem) => GuestFileSystem::fromApi($fileSystem),
            array_filter($fileSystems, is_array(...)),
        ));
    }

    /**
     * Set a user's password inside the guest. The password is sent to Proxmox
     * only; callers must not log it.
     */
    public function setUserPassword(int $vmid, string $username, #[SensitiveParameter] string $password): void
    {
        $this->post($vmid, 'set-user-password', [
            'username' => $username,
            'password' => $password,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function post(int $vmid, string $command, #[SensitiveParameter] array $data): mixed
    {
        try {
            return $this->client->post($this->path($vmid, $command), $data);
        } catch (ProxmoxRequestFailed $e) {
            throw self::disabled($vmid, $e) ?? $e;
        }
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function get(int $vmid, string $command, array $query): mixed
    {
        try {
            return $this->client->get($this->path($vmid, $command), $query);
        } catch (ProxmoxRequestFailed $e) {
            throw self::disabled($vmid, $e) ?? $e;
        }
    }

    /**
     * The agent answers "Command guest-exec has been disabled" for commands its
     * settings in the guest block.
     */
    private static function disabled(int $vmid, ProxmoxRequestFailed $e): ?GuestAgentException
    {
        return preg_match('/Command (guest-[a-z-]+) has been disabled/', $e->getMessage(), $match) === 1
            ? GuestAgentException::commandDisabled($vmid, $match[1])
            : null;
    }

    private function path(int $vmid, string $command): string
    {
        return '/nodes/'.rawurlencode($this->node).'/qemu/'.$vmid.'/agent/'.$command;
    }
}
