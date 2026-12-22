<?php

declare(strict_types=1);

namespace App\Domain\Servers;

use App\Domain\Errors\OperationErrors;
use App\Domain\Settings\PanelSettings;
use App\Enums\GuestScriptEvent;
use App\Enums\IpVersion;
use App\Enums\KernelFamily;
use App\Enums\OsPlatform;
use App\Models\IpAddress;
use App\Models\Server;
use App\Models\Task;
use App\Provisioning\Network\NetworkCards;
use App\Proxmox\Data\GuestNetworkInterface;
use App\Proxmox\Exceptions\GuestAgentException;
use App\Proxmox\Exceptions\GuestCommandDisabled;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\Resources\GuestAgentResource;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Checks from inside a server that it came up as the panel set it up
 * (docs/adr/0032 §6): its addresses are on its network interface, its
 * gateways answer, DNS resolves, its hostname is the server's and its root
 * file system has the disk's size. The result is kept on the server
 * (servers.verification) and shown on its page; a failed check only warns.
 *
 * Everything runs through the guest agent with fixed commands: the gateways
 * (addresses of the server's pools) and the DNS name (configuration) are
 * validated before they are handed over as arguments, never through a shell
 * string.
 */
final readonly class ServerVerifier
{
    /**
     * Prints hostname=, disk= (bytes of /), one gateway=<address> ok|fail per
     * gateway and dns=ok|fail. Arguments: IPv4 gateway, IPv6 gateway and DNS
     * name, "-" for none. POSIX df (the size is the fifth field from the
     * end: the device may contain spaces). A link-local IPv6 gateway gets the
     * interface of the default route as its zone, or ping cannot reach it. Arch's cloud
     * image has no hostname command, so the kernel's name is read instead.
     * getent runs under timeout(1) (coreutils, BusyBox and FreeBSD's base)
     * when the guest has it: a lost SYN of the resolver's TCP fallback kept
     * getent in connect() past the panel's minute (FreeBSD 14.4, 2026-12-17),
     * and the gateway, hostname and disk answers were lost with it.
     * swap= is the size of swap partitions (not swap files, which lie on the
     * root file system).
     * boot= is the size of separate /boot and EFI file systems: Ubuntu 24.04
     * and AlmaLinux 9 cloud images keep about 1.1 GiB in them, and on a 10 or
     * 12 GiB disk root then has less than 90 % (2026-12-21).
     */
    public const LINUX_SCRIPT = <<<'SH'
        echo "hostname=$(hostname 2> /dev/null || cat /proc/sys/kernel/hostname 2> /dev/null)"
        echo "disk=$(df -P -k / 2> /dev/null | awk 'NR == 2 { printf "%.0f", $(NF - 4) * 1024 }')"
        echo "swap=$(awk '$2 == "partition" { s += $3 } END { printf "%.0f", s * 1024 }' /proc/swaps 2> /dev/null)"
        echo "boot=$(df -P -k /boot /boot/efi /efi 2> /dev/null | awk 'NR > 1 && $1 ~ /^\/dev\// && $NF != "/" && !seen[$NF]++ { s += $(NF - 4) } END { printf "%.0f", s * 1024 }')"
        for gateway in "$1" "$2"; do
            [ "$gateway" = - ] && continue
            target=$gateway
            case "$gateway" in
                [Ff][Ee]80:*)
                    dev=$(ip -6 route show default 2> /dev/null | awk '{ for (i = 1; i < NF; i++) if ($i == "dev") { print $(i + 1); exit } }')
                    [ -n "$dev" ] && target="$gateway%$dev"
                    ;;
            esac
            if ping -c 3 -W 2 "$target" > /dev/null 2>&1; then echo "gateway=$gateway ok"; else echo "gateway=$gateway fail"; fi
        done
        if [ "$3" != - ]; then
            lookup=
            command -v timeout > /dev/null 2>&1 && lookup="timeout 15"
            # shellcheck disable=SC2086
            if $lookup getent hosts "$3" > /dev/null 2>&1; then echo "dns=ok"; else echo "dns=fail"; fi
        fi
        SH;

    /**
     * LINUX_SCRIPT for FreeBSD guests (docs/adr/0048), whose ping waits -W
     * milliseconds and takes no -W for IPv6. Their official cloud images keep
     * a 1 GiB swap partition in front of root, and on a 12 GiB disk root then
     * has less than the check's 90 % (FreeBSD 14.4, 2026-12-17).
     *
     * It is sent as one message to the guest agent, whose input queue holds
     * 1920 bytes on FreeBSD (GuestAgentResource::FREEBSD_WRITE_BYTES): a longer
     * one silences the agent until it is restarted. The script both systems
     * shared had outgrown that, so every FreeBSD server lost its agent right
     * after its installation (FreeBSD 14.4, 2026-12-22). Keep it short;
     * ServerVerifierTest checks its size with the longest arguments.
     */
    public const FREEBSD_SCRIPT = <<<'SH'
        echo "hostname=$(hostname)"
        echo "disk=$(df -P -k / | awk 'NR == 2 { printf "%.0f", $(NF - 4) * 1024 }')"
        echo "swap=$(swapinfo -k | awk '$1 ~ /^\/dev\// && $1 !~ /^\/dev\/md/ { s += $2 } END { printf "%.0f", s * 1024 }')"
        echo "boot=$(df -P -k /boot /boot/efi 2> /dev/null | awk '$1 ~ /^\/dev\// && $NF != "/" && !seen[$NF]++ { s += $(NF - 4) } END { printf "%.0f", s * 1024 }')"
        for g in "$1" "$2"; do
        t=$g w=
        case "$g" in
        -) continue ;;
        [Ff][Ee]80:*) t="$g%$(route -n get -inet6 default | awk '/interface:/ { print $2 }')" ;;
        *:*) ;;
        *) w="-W 2000" ;;
        esac
        # shellcheck disable=SC2086
        if ping -c 3 $w "$t" > /dev/null 2>&1; then r=ok; else r=fail; fi
        echo "gateway=$g $r"
        done
        [ "$3" = - ] && exit 0
        if timeout 15 getent hosts "$3" > /dev/null 2>&1; then echo dns=ok; else echo dns=fail; fi
        SH;

    /** The name the Linux and FreeBSD scripts run as ($0). */
    public const SCRIPT_NAME = 'proxmotion-verify';

    /** The same on Windows; {gateways} and {dns} are replaced by validated, quoted values. */
    public const WINDOWS_SCRIPT = <<<'PS'
        $ErrorActionPreference = 'SilentlyContinue'
        Write-Output ('hostname=' + [System.Net.Dns]::GetHostName())
        Write-Output ('disk=' + (Get-Volume -DriveLetter C).Size)
        foreach ($gateway in @({gateways})) {
            if (Test-Connection -ComputerName $gateway -Count 3 -Quiet) { Write-Output "gateway=$gateway ok" } else { Write-Output "gateway=$gateway fail" }
        }
        $name = {dns}
        if ($name -ne '') {
            if (Resolve-DnsName -Name $name -DnsOnly) { Write-Output 'dns=ok' } else { Write-Output 'dns=fail' }
        }
        PS;

    /** A root file system this much smaller than the disk still passes (partition table, file system overhead). */
    private const DISK_TOLERANCE = 0.9;

    public function __construct(
        private ProxmoxClientFactory $clients,
        private GuestScripts $guestScripts,
    ) {}

    /**
     * Run the checks and keep the result on the server.
     *
     * @return list<array{key: string, status: string, params: array<string, string>, detail: string|null}>
     *
     * @throws GuestAgentException when the guest agent does not answer
     */
    public function verify(Server $server): array
    {
        $agent = $this->clients->forCluster($server->cluster)->guestAgent($server->node->name);

        if (! $agent->ping($server->vmid)) {
            throw GuestAgentException::notReachable($server->vmid);
        }

        $addresses = $server->ipAddresses()->with('pool')->get();
        $gateways = [];

        foreach (IpVersion::cases() as $version) {
            $gateway = $addresses->first(fn (IpAddress $address) => $address->pool->version === $version)?->pool->gateway;

            if ($gateway !== null && filter_var($gateway, FILTER_VALIDATE_IP) !== false) {
                $gateways[$version->value] = $gateway;
            }
        }

        $checks = [
            $this->addressCheck($agent, $server, array_values($addresses->map(fn (IpAddress $address) => $address->address)->all())),
            ...$this->guestChecks($agent, $server, $gateways),
        ];

        $server->forceFill(['verification' => ['checked_at' => Carbon::now()->toIso8601String(), 'checks' => $checks]])->save();
        app(OperationErrors::class)->verified($server, $checks);

        return $checks;
    }

    /**
     * The verify step of a create, reinstall, move or restore: never fails
     * the operation. With $growDisk (a new or reinstalled system), a root
     * file system smaller than the disk is grown by the disk_resized script
     * and checked again: cloud-init grows a plain root partition at the first
     * boot, but not a root on LVM (Rocky Linux 9's LVM image kept 8.8 of
     * 20 GiB, 2026-12-10). Only the fixed script, not custom ones.
     */
    public function verifyStep(Task $task, Server $server, bool $growDisk = false): void
    {
        $task->startStep('verify');

        try {
            $checks = $this->verify($server);

            if ($growDisk && self::diskFailed($checks) && $this->guestScripts->runEvent($task, $server, GuestScriptEvent::DiskResized)) {
                $checks = $this->verify($server);
            }
        } catch (Throwable $e) {
            if (! $e instanceof ProxmoxException) {
                report($e);
            }

            $task->completeStep('verify', 'The checks could not run: '.$e->getMessage());

            return;
        }

        $task->completeStep('verify', self::summary($checks));
    }

    /**
     * @param  list<array{key: string, status: string, params: array<string, string>, detail: string|null}>  $checks
     */
    private static function diskFailed(array $checks): bool
    {
        foreach ($checks as $check) {
            if ($check['key'] === 'disk' && $check['status'] === 'failed') {
                return true;
            }
        }

        return false;
    }

    /**
     * A verify task (Check again on the server page): an agent that does not
     * answer fails it; failed checks do not.
     */
    public function runTask(Task $task): void
    {
        $task->startStep('verify');
        $task->completeStep('verify', self::summary($this->verify($task->server)));
    }

    /**
     * @param  list<array{key: string, status: string, params: array<string, string>, detail: string|null}>  $checks
     * @return string|null null when every check passed
     */
    public static function summary(array $checks): ?string
    {
        $failed = array_filter($checks, fn (array $check) => $check['status'] === 'failed');

        if ($failed === []) {
            return null;
        }

        // "gateway 203.0.113.1", "dns example.com", "hostname", "disk".
        $names = array_map(fn (array $check) => match ($check['key']) {
            'gateway' => 'gateway '.$check['params']['address'],
            'dns' => 'dns '.$check['params']['name'],
            default => $check['key'],
        }, $failed);

        return 'Failed checks: '.implode(', ', $names).'. See the checks on the server page.';
    }

    /**
     * Every address of the server on the interface with its MAC address.
     *
     * @param  list<string>  $expected
     * @return array{key: string, status: string, params: array<string, string>, detail: string|null}
     */
    private function addressCheck(GuestAgentResource $agent, Server $server, array $expected): array
    {
        $check = fn (string $status, ?string $detail = null, array $params = []) => ['key' => 'addresses', 'status' => $status, 'params' => $params, 'detail' => $detail];

        try {
            $interfaces = $agent->networkInterfaces($server->vmid);
        } catch (GuestCommandDisabled) {
            return $check('skipped', 'The guest agent does not report network interfaces.');
        } catch (ProxmoxException) {
            return $check('skipped', 'The guest agent did not report its network interfaces.');
        }

        foreach ((new NetworkCards)->cards($server) as $card) {
            $mac = $card['mac'] === null ? null : strtolower($card['mac']);
            $interface = array_values(array_filter($interfaces, fn (GuestNetworkInterface $interface) => $mac !== null && $interface->mac === $mac))[0] ?? null;
            if ($interface === null) {
                return $check('failed', 'No network interface has the MAC address :mac.', ['mac' => (string) $mac]);
            }
            $present = array_map(fn (string $ip) => (string) inet_pton($ip), $interface->addresses);
            $missing = array_values(array_filter(array_map(fn (IpAddress $ip) => $ip->address, $card['addresses']), fn (string $ip) => ! in_array((string) inet_pton($ip), $present, true)));
            if ($missing !== []) {
                return $check('failed', 'Missing on :interface: :addresses.', ['interface' => $interface->name, 'addresses' => implode(', ', $missing)]);
            }
        }

        return $check('passed');
    }

    private function isFreeBsd(Server $server): bool
    {
        return $server->osTemplate?->kernelFamily() === KernelFamily::FreeBsd;
    }

    /**
     * Gateways, DNS, hostname and disk, in one fixed command.
     *
     * @param  array<int, string>  $gateways  per IP version (4, 6)
     * @return list<array{key: string, status: string, params: array<string, string>, detail: string|null}>
     */
    private function guestChecks(GuestAgentResource $agent, Server $server, array $gateways): array
    {
        $dns = (string) PanelSettings::get('verify_dns_name');
        $dns = preg_match('/\A(?=.{1,253}\z)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/i', $dns) === 1 ? strtolower($dns) : '';
        $windows = $this->guestScripts->platform($server) === OsPlatform::Windows;

        $command = $windows
            ? ['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', strtr(self::WINDOWS_SCRIPT, [
                '{gateways}' => implode(', ', array_map(fn (string $gateway) => "'{$gateway}'", $gateways)),
                '{dns}' => "'{$dns}'",
            ])]
            : ['sh', '-c', $this->isFreeBsd($server) ? self::FREEBSD_SCRIPT : self::LINUX_SCRIPT, self::SCRIPT_NAME, $gateways[IpVersion::V4->value] ?? '-', $gateways[IpVersion::V6->value] ?? '-', $dns === '' ? '-' : $dns];

        $skipped = fn (string $detail) => array_map(
            fn (string $key) => ['key' => $key, 'status' => 'skipped', 'params' => [], 'detail' => $detail],
            ['gateway', 'dns', 'hostname', 'disk'],
        );

        try {
            // A Windows server right after its setup answered after more than a minute
            // (Server 2022, a linked clone, 2026-12-10).
            $result = $agent->run($server->vmid, $command, timeoutSeconds: $windows ? 180 : 60);
        } catch (GuestCommandDisabled) {
            return $skipped('The guest agent does not run commands.');
        } catch (ProxmoxException) {
            return $skipped('The checks did not finish inside the server.');
        }

        $lines = [];
        $answers = [];

        foreach (preg_split('/\R/', $result->stdout) ?: [] as $line) {
            if (str_starts_with($line, 'gateway=')) {
                [$address, $outcome] = array_pad(explode(' ', substr($line, 8), 2), 2, '');
                $answers[$address] = trim($outcome) === 'ok';
            } elseif (str_contains($line, '=')) {
                [$key, $value] = explode('=', $line, 2);
                $lines[$key] = trim($value);
            }
        }

        $checks = [];

        foreach ($gateways as $gateway) {
            $checks[] = ['key' => 'gateway', 'status' => ($answers[$gateway] ?? false) ? 'passed' : 'failed', 'params' => ['address' => $gateway], 'detail' => null];
        }

        if ($dns !== '') {
            $checks[] = ['key' => 'dns', 'status' => ($lines['dns'] ?? '') === 'ok' ? 'passed' : 'failed', 'params' => ['name' => $dns], 'detail' => null];
        }

        $checks[] = $this->hostnameCheck($server, $lines['hostname'] ?? '', $windows);
        $checks[] = $this->diskCheck($server, $lines['disk'] ?? '', $lines['swap'] ?? '', $lines['boot'] ?? '');

        return $checks;
    }

    /**
     * @return array{key: string, status: string, params: array<string, string>, detail: string|null}
     */
    private function hostnameCheck(Server $server, string $actual, bool $windows): array
    {
        $expected = strtolower($server->hostname);
        $short = explode('.', $expected)[0];
        $reported = strtolower($actual);
        // Windows keeps a computer name, the first label; its NetBIOS form has at most 15 characters.
        $passed = $reported !== '' && ($reported === $expected || $reported === $short || ($windows && $reported === rtrim(substr($short, 0, 15), '-')));

        $check = ['key' => 'hostname', 'status' => 'passed', 'params' => ['hostname' => $server->hostname], 'detail' => null];

        return match (true) {
            $actual === '' => [...$check, 'status' => 'skipped', 'detail' => 'The server did not report its hostname.'],
            $passed => $check,
            default => [...$check, 'status' => 'failed', 'params' => [...$check['params'], 'actual' => $actual], 'detail' => 'The server reports :actual.'],
        };
    }

    /**
     * @return array{key: string, status: string, params: array<string, string>, detail: string|null}
     */
    private function diskCheck(Server $server, string $bytes, string $swapBytes = '', string $bootBytes = ''): array
    {
        $expected = ['size' => self::size($server->disk_mib)];

        if (! ctype_digit($bytes) || (int) $bytes === 0) {
            return ['key' => 'disk', 'status' => 'skipped', 'params' => $expected, 'detail' => 'The server did not report the size of its root file system.'];
        }

        $mib = intdiv((int) $bytes, 1024 * 1024);
        // Swap partitions on the disk are not the root file system's to have.
        $swapMib = ctype_digit($swapBytes) ? intdiv((int) $swapBytes, 1024 * 1024) : 0;
        // Nor are separate /boot and EFI file systems.
        $bootMib = ctype_digit($bootBytes) ? intdiv((int) $bootBytes, 1024 * 1024) : 0;

        return $mib + $swapMib + $bootMib >= $server->disk_mib * self::DISK_TOLERANCE
            ? ['key' => 'disk', 'status' => 'passed', 'params' => $expected, 'detail' => null]
            : ['key' => 'disk', 'status' => 'failed', 'params' => [...$expected, 'actual' => self::size($mib)], 'detail' => 'The server reports :actual.'];
    }

    /**
     * "40 GiB", "1.5 GiB", "512 MiB".
     */
    private static function size(int $mib): string
    {
        return $mib < 1024 ? "{$mib} MiB" : rtrim(rtrim(number_format($mib / 1024, 1, '.', ''), '0'), '.').' GiB';
    }
}
