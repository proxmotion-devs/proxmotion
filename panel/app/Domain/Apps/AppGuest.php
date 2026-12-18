<?php

declare(strict_types=1);

namespace App\Domain\Apps;

use App\Enums\OsPlatform;
use App\Proxmox\Exceptions\GuestAgentException;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Resources\GuestAgentResource;

/**
 * What differs between Linux and Windows inside the server when apps run
 * (docs/adr/0029): where apps live, the shared files written next to a
 * recipe, and the commands that make directories, start and stop the runner
 * (docs/adr/0030), read a log chunk and remove an app's directory.
 * Everything else (status.json, outputs, run.log) is the same on both.
 */
final class AppGuest
{
    public const string LINUX_ROOT = '/var/lib/proxmotion/apps';

    /** Forward slashes: the Windows file API and PowerShell accept them; cmd.exe gets backslashes. */
    public const string WINDOWS_ROOT = 'C:/ProgramData/Proxmotion/apps';

    /** Shared files the panel writes next to every recipe (panel/recipes/_lib). */
    public const array LIBRARY_FILES = [
        'linux' => ['proxmotion.sh', 'run.sh'],
        'windows' => ['proxmotion.ps1', 'run.ps1', 'start.ps1', 'read-log.ps1'],
    ];

    /** The script that stops runners (panel/recipes/_lib, docs/adr/0030), written only when something is stopped. */
    public const array STOP_FILES = ['linux' => 'stop.sh', 'windows' => 'stop.ps1'];

    /**
     * Whether a recipe file at $path would take the place of a file the panel puts
     * into the app's directory itself: the library wins on upload, so a lifecycle
     * script of that name would run the runner again, without end.
     */
    public static function isReservedPath(string $path): bool
    {
        $reserved = [...self::LIBRARY_FILES['linux'], ...self::LIBRARY_FILES['windows'], ...array_values(self::STOP_FILES)];

        return in_array(strtolower(trim($path)), $reserved, true);
    }

    /**
     * Full control for SYSTEM and Administrators only, by SID (names are
     * localized). /L: a link raced in place of the directory gets the ACL
     * itself, never what it points to.
     */
    public const array WINDOWS_ACL = ['/inheritance:r', '/grant:r', '*S-1-5-18:(OI)(CI)F', '*S-1-5-32-544:(OI)(CI)F', '/L', '/Q'];

    private const array POWERSHELL = ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File'];

    public static function directory(OsPlatform $platform, string $uuid): string
    {
        return ($platform === OsPlatform::Windows ? self::WINDOWS_ROOT : self::LINUX_ROOT).'/'.$uuid;
    }

    /**
     * Make a directory of C:\ProgramData that only SYSTEM and Administrators
     * may change. Any user may create directories there, so one may exist
     * already: a link (junction or symbolic link) a user made is removed (only
     * the link, never what it points to) and made again as a directory, and the
     * owner of the directory and everything in it becomes SYSTEM and their
     * explicit entries are dropped before the ACL is set, since a user who owns
     * a file keeps the right to change its ACL. fsutil answers 0 and prints
     * the reparse data only for a link; mkdir fails harmlessly for a directory
     * that exists.
     *
     * @throws ProxmoxException
     */
    public static function lockWindowsDirectory(GuestAgentResource $agent, int $vmid, string $path): void
    {
        if (self::isLink($agent, $vmid, $path)) {
            $agent->runOrFail($vmid, ['cmd.exe', '/c', 'rmdir', $path]);
        }

        $agent->run($vmid, ['cmd.exe', '/c', 'mkdir', $path]);
        // /T with /L reaches files and folders a user left inside, never what a
        // link inside points to (verified 2026-12-11, Windows Server 2022);
        // /reset drops the explicit entries such a user added, which /grant:r
        // keeps, so they inherit the ACL set last.
        $agent->runOrFail($vmid, ['icacls', $path, '/setowner', '*S-1-5-18', '/T', '/C', '/L', '/Q']);
        $agent->runOrFail($vmid, ['icacls', $path, '/reset', '/T', '/C', '/L', '/Q']);
        $agent->runOrFail($vmid, ['icacls', $path, ...self::WINDOWS_ACL]);

        // A user could have swapped the directory for a link between the first
        // check and the lock; once it is locked, no user can any more.
        if (self::isLink($agent, $vmid, $path)) {
            throw new GuestAgentException("{$path} inside VM {$vmid} was replaced by a link while it was being locked: refusing to write through it.");
        }
    }

    /**
     * Whether a path is a junction or symbolic link: fsutil answers 0 and
     * prints the reparse data only for one.
     *
     * @throws ProxmoxException
     */
    private static function isLink(GuestAgentResource $agent, int $vmid, string $path): bool
    {
        $link = $agent->run($vmid, ['fsutil', 'reparsepoint', 'query', $path]);

        return $link->exitCode === 0 && trim($link->stdout) !== '';
    }

    /**
     * Create directories only SYSTEM/root can read: inputs may hold passwords.
     *
     * @param  list<string>  $directories
     *
     * @throws ProxmoxException
     */
    public static function makeDirectories(GuestAgentResource $agent, int $vmid, OsPlatform $platform, array $directories): void
    {
        if ($platform === OsPlatform::Linux) {
            $agent->runOrFail($vmid, ['mkdir', '-p', '-m', '700', ...$directories]);

            return;
        }

        // C:\ProgramData is readable by every user: lock C:\ProgramData\Proxmotion,
        // then the apps directory, before anything is written. The parent may not
        // exist yet when an app comes before any guest script (an adopted server),
        // and whoever owns it could rename apps away. mkdir fails harmlessly for a
        // directory that exists; a write into one that could not be made fails
        // afterwards.
        // dirname() before windowsPath(): PHP on Linux splits only at slashes.
        self::lockWindowsDirectory($agent, $vmid, self::windowsPath(dirname(self::WINDOWS_ROOT)));
        self::lockWindowsDirectory($agent, $vmid, self::windowsPath(self::WINDOWS_ROOT));
        $agent->run($vmid, ['cmd.exe', '/c', 'mkdir', ...array_map(self::windowsPath(...), $directories)]);
    }

    /**
     * The command that starts the runner detached: the install script without
     * $runDirectory, otherwise an uninstall, upgrade or action.
     *
     * @return non-empty-list<string>
     */
    public static function startCommand(OsPlatform $platform, string $appDirectory, string $name, string $script, ?string $runDirectory = null): array
    {
        if ($platform === OsPlatform::Linux) {
            return [
                // KillMode=process: daemons an installer starts itself (aaPanel's
                // /etc/init.d/bt) outlive the runner, where systemd would kill every
                // process of the unit once run.sh exits (verified 2026-12-09). A stop
                // while the runner runs still reaches them all (stop.sh, systemctl kill).
                'systemd-run', '--unit='.$name, '--collect', '--quiet', '--property=KillMode=process',
                // One argument: the install script (a recipe may name its own), still an install.
                '/bin/bash', $appDirectory.'/run.sh', $script, ...($runDirectory === null ? [] : [$runDirectory]),
            ];
        }

        return [
            ...self::POWERSHELL, $appDirectory.'/start.ps1',
            '-Task', $name, '-Script', $script, '-RunDir', $runDirectory ?? $appDirectory,
            ...($runDirectory === null ? ['-Install'] : []),
        ];
    }

    /**
     * The systemd unit or scheduled task an install attempt runs as.
     */
    public static function installName(string $installation, int $attempt): string
    {
        return 'proxmotion-app-'.$installation.'-'.$attempt;
    }

    /**
     * The systemd unit or scheduled task an uninstall, upgrade or action runs as.
     */
    public static function runName(string $run): string
    {
        return 'proxmotion-app-run-'.$run;
    }

    /**
     * The command that stops the runners started as $names (docs/adr/0030).
     * On Linux the script is part of the command; on Windows it must have
     * been written into $appDirectory first.
     *
     * @param  non-empty-list<string>  $names
     * @return non-empty-list<string>
     */
    public static function stopCommand(OsPlatform $platform, string $appDirectory, string $script, array $names): array
    {
        return $platform === OsPlatform::Linux
            ? ['/bin/bash', '-c', $script, 'proxmotion-stop', ...$names]
            : [...self::POWERSHELL, $appDirectory.'/'.self::STOP_FILES['windows'], ...$names];
    }

    /**
     * The command printing $bytes of $file from $offset as base64. The file,
     * offset and length are arguments, never part of a script.
     *
     * @return non-empty-list<string>
     */
    public static function readCommand(OsPlatform $platform, string $appDirectory, string $file, int $offset, int $bytes): array
    {
        return $platform === OsPlatform::Linux
            ? ['/bin/bash', '-c', AppLogs::READ_SCRIPT, 'proxmotion-log', $file, (string) $offset, (string) $bytes]
            : [...self::POWERSHELL, $appDirectory.'/read-log.ps1', $file, (string) $offset, (string) $bytes];
    }

    /**
     * @return non-empty-list<string>
     */
    public static function removeCommand(OsPlatform $platform, string $directory): array
    {
        return $platform === OsPlatform::Linux
            ? ['rm', '-rf', '--one-file-system', $directory]
            : ['cmd.exe', '/c', 'rmdir', '/s', '/q', self::windowsPath($directory)];
    }

    /**
     * A file the runner writes: PowerShell 5.1 reads a .ps1 file without a
     * byte order mark in the ANSI code page, so one is added.
     */
    public static function content(string $path, string $content): string
    {
        return str_ends_with($path, '.ps1') && ! str_starts_with($content, "\u{FEFF}") ? "\u{FEFF}".$content : $content;
    }

    public static function windowsPath(string $path): string
    {
        return str_replace('/', '\\', $path);
    }
}
