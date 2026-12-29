<?php

declare(strict_types=1);

namespace App\Domain\PanelBackups;

use App\Domain\Infrastructure\OsIcons;
use App\Domain\Installation\UpgradeHistory;
use App\Domain\Settings\Branding;
use App\Domain\Settings\ThemePackages;
use FilesystemIterator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use ZipArchive;

/**
 * Builds and opens panel backup archives (docs/adr/0068 §1–2): a zip of
 * manifest.json, database/<table>.jsonl and files/<root>/…, encrypted by
 * BackupCipher. Opening decrypts to a work directory and checks every entry
 * against the manifest before anything reads it.
 */
final class PanelArchive
{
    public const int FORMAT = 1;

    private const int MAX_ENTRIES = 100000;

    public function __construct(private readonly ThemePackages $themes) {}

    /**
     * The directories whose files a backup holds, by name.
     *
     * @return array<string, string>
     */
    public function fileRoots(): array
    {
        return [
            'branding' => Storage::disk('local')->path(Branding::DIRECTORY),
            'os-icons' => Storage::disk('local')->path(OsIcons::DIRECTORY),
            'themes' => $this->themes->root(),
        ];
    }

    /**
     * The directories the release of this database knows. A pre-update backup
     * is restored by the previous release, which refuses files of a directory
     * it does not know; icons left by a rollback would be such files.
     *
     * @return array<string, string>
     */
    private function rootsOfSchema(): array
    {
        $roots = $this->fileRoots();

        if (! Schema::hasColumn('os_templates', 'icon_source')) {
            unset($roots['os-icons']);
        }

        return $roots;
    }

    /**
     * The version whose schema the database has: a pre-update backup is
     * taken by the new code before it migrates, so its database is still
     * the previous version's (docs/adr/0070 §1).
     */
    public static function schemaVersion(string $kind): string
    {
        $current = (string) config('proxmotion.version');

        return $kind === 'pre_update' ? (UpgradeHistory::previousVersion() ?? $current) : $current;
    }

    /**
     * Build an archive of the database and files at $target and return its
     * manifest and SHA-256.
     *
     * @return array{manifest: array<string, mixed>, sha256: string, size: int}
     */
    public function build(string $target, string $kind, DatabaseDump $dump): array
    {
        $work = $this->workDirectory();

        try {
            File::ensureDirectoryExists($work.'/database', 0700);
            $ran = $dump->ranMigrations();
            $tables = $dump->export($work.'/database');

            $zipPath = $work.'/archive.zip';
            $zip = new ZipArchive;

            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new PanelBackupFailed('The archive could not be written.');
            }

            $entries = [];

            foreach (array_keys($tables) as $table) {
                $entries['database/'.$table.'.jsonl'] = $work.'/database/'.$table.'.jsonl';
            }

            foreach ($this->rootsOfSchema() as $name => $root) {
                foreach ($this->filesUnder($root) as $relative => $path) {
                    $entries['files/'.$name.'/'.$relative] = $path;
                }
            }

            $listed = [];

            foreach ($entries as $entry => $path) {
                $listed[$entry] = ['size' => (int) filesize($path), 'sha256' => (string) hash_file('sha256', $path)];
                $zip->addFile($path, $entry);
                $zip->setCompressionName($entry, ZipArchive::CM_DEFLATE);
            }

            $manifest = [
                'format' => self::FORMAT,
                'panel_version' => (string) config('proxmotion.version'),
                'schema_version' => self::schemaVersion($kind),
                'created_at' => now()->toIso8601String(),
                'kind' => $kind,
                'driver' => $dump->driver(),
                'migrations' => $ran,
                'app_key_fingerprint' => BackupKeys::appKeyFingerprint(),
                'tables' => $tables,
                'entries' => $listed,
            ];
            $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            if (! $zip->close()) {
                throw new PanelBackupFailed('The archive could not be written.');
            }

            $sha256 = BackupKeys::cipher()->encrypt($zipPath, $target);
            @chmod($target, 0600);

            return ['manifest' => $manifest, 'sha256' => $sha256, 'size' => (int) filesize($target)];
        } finally {
            File::deleteDirectory($work);
        }
    }

    /**
     * Decrypt and check $archive, then hand its manifest and extracted
     * directory to $use. The directory is removed afterwards.
     *
     * @template T
     *
     * @param  callable(array<string, mixed>, string): T  $use
     * @return T
     */
    public function open(string $archive, callable $use): mixed
    {
        if (! is_file($archive)) {
            throw new PanelBackupFailed('The archive file :file does not exist.', ['file' => basename($archive)]);
        }

        $work = $this->workDirectory();

        try {
            $zipPath = $work.'/archive.zip';
            BackupKeys::cipher()->decrypt($archive, $zipPath);
            $manifest = $this->extract($zipPath, $work.'/content');

            return $use($manifest, $work.'/content');
        } finally {
            File::deleteDirectory($work);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function extract(string $zipPath, string $directory): array
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new PanelBackupFailed('The archive is damaged.');
        }

        try {
            $raw = $zip->getFromName('manifest.json');
            $manifest = is_string($raw) ? json_decode($raw, true, 64) : null;

            if (! is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT
                || ! is_array($manifest['entries'] ?? null) || ! is_array($manifest['tables'] ?? null) || ! is_array($manifest['migrations'] ?? null)) {
                throw new PanelBackupFailed('The archive has no valid manifest.');
            }

            if ($zip->numFiles !== count($manifest['entries']) + 1 || $zip->numFiles > self::MAX_ENTRIES) {
                throw new PanelBackupFailed('The archive does not match its manifest.');
            }

            foreach (array_keys($manifest['tables']) as $table) {
                if (! is_string($table) || ! preg_match('/\A[a-z0-9_]+\z/', $table) || ! isset($manifest['entries']['database/'.$table.'.jsonl'])) {
                    throw new PanelBackupFailed('The archive does not match its manifest.');
                }
            }

            File::ensureDirectoryExists($directory, 0700);

            foreach ($manifest['entries'] as $entry => $expected) {
                if (! is_string($entry) || ! $this->safeEntry($entry) || ! is_array($expected)) {
                    throw new PanelBackupFailed('The archive does not match its manifest.');
                }

                $source = $zip->getStream($entry);

                if ($source === false) {
                    throw new PanelBackupFailed('The archive does not match its manifest.');
                }

                $path = $directory.'/'.$entry;
                File::ensureDirectoryExists(dirname($path), 0700);
                $target = fopen($path, 'xb');

                if ($target === false) {
                    fclose($source);

                    throw new PanelBackupFailed('The archive could not be written.');
                }

                $hash = hash_init('sha256');
                $size = 0;

                while (! feof($source)) {
                    $part = (string) fread($source, 1048576);
                    $size += strlen($part);

                    if ($size > (int) ($expected['size'] ?? 0)) {
                        break;
                    }

                    hash_update($hash, $part);
                    fwrite($target, $part);
                }

                fclose($source);
                fclose($target);

                if ($size !== ($expected['size'] ?? null) || ! hash_equals((string) ($expected['sha256'] ?? ''), hash_final($hash))) {
                    throw new PanelBackupFailed('The entry :entry of the archive does not match its checksum.', ['entry' => $entry]);
                }
            }

            return $manifest;
        } finally {
            $zip->close();
        }
    }

    private function safeEntry(string $entry): bool
    {
        if (! str_starts_with($entry, 'database/') && ! preg_match('#\Afiles/('.implode('|', array_keys($this->fileRoots())).')/#', $entry)) {
            return false;
        }

        foreach (explode('/', $entry) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || str_contains($part, "\0") || str_contains($part, '\\')) {
                return false;
            }
        }

        return true;
    }

    /**
     * The regular files under $root by their path relative to it; links are
     * never followed, so nothing outside the root can enter an archive.
     *
     * @return array<string, string>
     */
    private function filesUnder(string $root): array
    {
        if (! is_dir($root) || is_link($root)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && ! $file->isLink()) {
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                $files[$relative] = $file->getPathname();
            }
        }

        ksort($files);

        return $files;
    }

    private function workDirectory(): string
    {
        $work = PanelBackupStore::directory().'/.work-'.Str::random(16);
        File::ensureDirectoryExists($work, 0700);

        return $work;
    }
}
