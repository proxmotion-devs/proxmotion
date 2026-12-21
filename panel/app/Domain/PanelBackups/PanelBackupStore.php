<?php

declare(strict_types=1);

namespace App\Domain\PanelBackups;

use App\Domain\Settings\PanelSettings;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Where panel backups are kept (docs/adr/0068 §3): always the local
 * directory, plus the remote targets configured in .env and chosen on Panel
 * settings. Remote targets are Laravel disks named panel-backup-<target>,
 * built from config/proxmotion.php when first used.
 */
final class PanelBackupStore
{
    public const array TARGETS = ['s3', 'sftp'];

    private const string NAME = '/\Aproxmotion-[0-9TZ-]+-[0-9a-f-]{36}\.pmxbackup\z/';

    public static function directory(): string
    {
        $directory = config('proxmotion.panel_backups.directory');

        return is_string($directory) && $directory !== '' ? $directory : storage_path('app/private/panel-backups');
    }

    public static function validName(string $name): bool
    {
        return preg_match(self::NAME, $name) === 1;
    }

    public static function path(string $name): string
    {
        if (! self::validName($name)) {
            throw new PanelBackupFailed('The archive file :file does not exist.', ['file' => $name]);
        }

        return self::directory().'/'.$name;
    }

    public static function prepare(): void
    {
        File::ensureDirectoryExists(self::directory(), 0700);
        @chmod(self::directory(), 0700);
    }

    /**
     * The targets that have what they need in .env.
     *
     * @return list<string>
     */
    public function configured(): array
    {
        return array_values(array_filter(self::TARGETS, fn (string $target): bool => $this->isConfigured($target)));
    }

    /**
     * The configured targets chosen to receive copies.
     *
     * @return list<string>
     */
    public function chosen(): array
    {
        $chosen = PanelSettings::get('panel_backup_targets');
        $chosen = is_array($chosen) ? $chosen : [];

        return array_values(array_filter($this->configured(), fn (string $target): bool => in_array($target, $chosen, true)));
    }

    public function isConfigured(string $target): bool
    {
        $settings = config("proxmotion.panel_backups.{$target}");

        if (! is_array($settings)) {
            return false;
        }

        return match ($target) {
            's3' => filled($settings['bucket'] ?? null) && filled($settings['key'] ?? null) && filled($settings['secret'] ?? null),
            'sftp' => filled($settings['host'] ?? null) && filled($settings['username'] ?? null) && filled($settings['host_fingerprint'] ?? null)
                && (filled($settings['password'] ?? null) || filled($settings['private_key'] ?? null)),
            default => false,
        };
    }

    public function upload(string $target, string $name): void
    {
        $handle = fopen(self::path($name), 'rb');

        if ($handle === false) {
            throw new PanelBackupFailed('The file :file could not be opened.', ['file' => $name]);
        }

        try {
            if (! $this->disk($target)->writeStream($name, $handle)) {
                throw new PanelBackupFailed('The copy could not be written to :target.', ['target' => $target]);
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    /**
     * Copy a remote archive into the local directory (for a restore).
     */
    public function fetch(string $target, string $name): string
    {
        $path = self::path($name);

        if (is_file($path)) {
            return $path;
        }

        self::prepare();
        $source = $this->disk($target)->readStream($name);

        if (! is_resource($source)) {
            throw new PanelBackupFailed('The archive file :file does not exist.', ['file' => $name]);
        }

        $partial = $path.'.partial';
        $out = fopen($partial, 'xb');

        if ($out === false) {
            fclose($source);

            throw new PanelBackupFailed('The archive could not be written.');
        }

        try {
            stream_copy_to_stream($source, $out);
        } finally {
            fclose($source);
            fclose($out);
        }

        @chmod($partial, 0600);
        rename($partial, $path);

        return $path;
    }

    public function delete(string $target, string $name): void
    {
        $this->disk($target)->delete($name);
    }

    /**
     * Write, read back and delete a small file: null when it worked, else
     * what failed (an English key and its placeholders).
     *
     * @return array{key: string, replace: array<string, string|int>}|null
     */
    public function test(string $target): ?array
    {
        if (! $this->isConfigured($target)) {
            return ['key' => 'This target is not configured in .env.', 'replace' => []];
        }

        $name = 'proxmotion-test-'.Str::random(12).'.txt';
        $content = Str::random(32);

        try {
            $disk = $this->disk($target);

            if (! $disk->put($name, $content) || $disk->get($name) !== $content) {
                return ['key' => 'The test file could not be written and read back.', 'replace' => []];
            }

            $disk->delete($name);

            return null;
        } catch (Throwable $error) {
            report($error);

            return ['key' => 'The target could not be reached: :error', 'replace' => ['error' => Str::limit($error->getMessage(), 300)]];
        }
    }

    public function disk(string $target): Filesystem
    {
        if (! $this->isConfigured($target)) {
            throw new PanelBackupFailed('The target :target is not configured.', ['target' => $target]);
        }

        $disk = 'panel-backup-'.$target;

        if (config("filesystems.disks.{$disk}") === null) {
            config(["filesystems.disks.{$disk}" => $this->diskConfig($target)]);
        }

        return Storage::disk($disk);
    }

    /**
     * @return array<string, mixed>
     */
    private function diskConfig(string $target): array
    {
        /** @var array<string, mixed> $settings */
        $settings = config("proxmotion.panel_backups.{$target}");

        return match ($target) {
            's3' => array_filter([
                'driver' => 's3',
                'key' => $settings['key'],
                'secret' => $settings['secret'],
                'region' => $settings['region'] ?: 'us-east-1',
                'bucket' => $settings['bucket'],
                'endpoint' => $settings['endpoint'] ?: null,
                'use_path_style_endpoint' => (bool) $settings['path_style'],
                'root' => trim((string) $settings['prefix'], '/'),
                'visibility' => 'private',
                'throw' => true,
                'report' => false,
            ], fn (mixed $value): bool => $value !== null && $value !== ''),
            'sftp' => array_filter([
                'driver' => 'sftp',
                'host' => $settings['host'],
                'port' => (int) $settings['port'],
                'username' => $settings['username'],
                'password' => $settings['password'] ?: null,
                'privateKey' => $settings['private_key'] ?: null,
                'hostFingerprint' => $settings['host_fingerprint'],
                'root' => (string) $settings['root'],
                'timeout' => 30,
                'visibility' => 'private',
                'directory_visibility' => 'private',
                'throw' => true,
                'report' => false,
            ], fn (mixed $value): bool => $value !== null && $value !== ''),
            default => throw new PanelBackupFailed('The target :target is not configured.', ['target' => $target]),
        };
    }
}
