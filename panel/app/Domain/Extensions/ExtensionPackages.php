<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use FilesystemIterator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use ParseError;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

/**
 * .proxext packages: a zip of an extension with a list of its files (docs/adr/0109 §7),
 * signed by the publisher or, without a signature, vouched for only by the signed catalog
 * that names its digest (§13). Nothing of a package is written to disk before the list and
 * every file have been checked.
 */
final class ExtensionPackages
{
    public const string LIST = 'package.json';

    public const string SIGNATURE = 'package.sig';

    public const array TYPES = [
        'js' => 'text/javascript', 'css' => 'text/css', 'svg' => 'image/svg+xml', 'png' => 'image/png',
        'webp' => 'image/webp', 'woff2' => 'font/woff2', 'json' => 'application/json',
    ];

    /** Signed in front of the list, so that no other signature of the same key fits here. */
    private const string PURPOSE = "proxmotion-extension-v1\n";

    private const string FILES = '~\A(?:extension\.json|icon\.png|README\.md|CHANGELOG\.md|LICENSE|lang/[a-z]{2}\.json|src/(?:[A-Z][A-Za-z0-9]{0,63}/){0,8}[A-Z][A-Za-z0-9]{0,63}\.php)\z~';

    private const int MAX_FILES = 300;

    private const int MAX_FILE = 1048576;

    private const int MAX_TOTAL = 8388608;

    public static function ui(mixed $name, ?string $type = null): bool
    {
        return is_string($name) && strlen($name) <= 512
            && preg_match('~\Aui/(?:[A-Za-z0-9_-]{1,80}/){0,8}[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*\.([a-z0-9]+)\z~', $name, $match) === 1
            && isset(self::TYPES[$match[1]]) && ($type === null || $type === $match[1]);
    }

    private static function allowed(string $name): bool
    {
        return preg_match(self::FILES, $name) === 1 || self::ui($name);
    }

    public function root(): string
    {
        return storage_path('app/private/extensions');
    }

    public function path(string $id, string $version): string
    {
        return $this->root().'/'.$id.'@'.$version;
    }

    /**
     * Packs a directory. Files that have no place in a package are left out.
     *
     * @param  string|null  $secretKey  the publisher's Ed25519 key, 64 bytes; null: only the catalog can vouch for it
     * @return array{package: ExtensionPackage, skipped: list<string>}
     *
     * @throws InvalidExtension
     */
    public function pack(string $directory, ?string $secretKey, string $target): array
    {
        if ($secretKey !== null && strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidExtension(['The key is not an Ed25519 signing key.']);
        }
        $files = $skipped = [];
        $total = 0;
        foreach ($this->list($directory) as $name => $path) {
            if (! self::allowed($name)) {
                $skipped[] = $name;
            } elseif (filesize($path) > self::MAX_FILE) {
                throw new InvalidExtension(["{$name} is larger than 1 MiB."]);
            } else {
                $total += (int) filesize($path);
                if ($total > self::MAX_TOTAL || count($files) >= self::MAX_FILES) {
                    throw new InvalidExtension(['The package is damaged or too large.']);
                }
                $files[$name] = File::get($path);
            }
        }
        ksort($files);
        $list = json_encode([
            'format' => 1,
            ...($secretKey === null ? [] : ['public_key' => base64_encode(sodium_crypto_sign_publickey_from_secretkey($secretKey))]),
            'files' => array_map(fn (string $content): string => hash('sha256', $content), $files),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $package = $this->check($list, $secretKey === null ? null : base64_encode(sodium_crypto_sign_detached(self::PURPOSE.$list, $secretKey)), $files);

        $zip = new ZipArchive;
        $partial = $target.'.'.Str::random(8);
        if ($zip->open($partial, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException("Could not write {$target}.");
        }
        foreach ([...$package->head(), ...$files] as $name => $content) {
            $zip->addFromString($name, $content);
            $zip->setMtimeName($name, 315532800); // The same source gives the same package.
        }
        if (! $zip->close() || ! rename($partial, $target)) {
            @unlink($partial);
            throw new RuntimeException("Could not write {$target}.");
        }

        return ['package' => $package, 'skipped' => $skipped];
    }

    /** @throws InvalidExtension */
    public function read(string $path): ExtensionPackage
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidExtension(['This is not an extension package.']);
        }
        try {
            if ($zip->numFiles > self::MAX_FILES + 2) {
                throw new InvalidExtension(['The package has too many files.']);
            }
            $files = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'] ?? '';
                $signed = in_array($name, [self::LIST, self::SIGNATURE], true);
                if ($stat === false || isset($files[$name]) || (! $signed && ! self::allowed($name))) {
                    throw new InvalidExtension(['The package contains a file that does not belong there: '.mb_substr(mb_scrub($name), 0, 200)]);
                }
                // The size in the archive is a claim: read one byte more than allowed.
                $content = $zip->getFromIndex($i, self::MAX_FILE + 1);
                $total += strlen((string) $content);
                if (! is_string($content) || strlen($content) > self::MAX_FILE || $total > self::MAX_TOTAL) {
                    throw new InvalidExtension(['The package is damaged or too large.']);
                }
                $files[$name] = $content;
            }
        } finally {
            $zip->close();
        }
        if (! isset($files[self::LIST])) {
            throw new InvalidExtension(['The package has no list of its files.']);
        }
        [$list, $signature] = [$files[self::LIST], $files[self::SIGNATURE] ?? null];
        unset($files[self::LIST], $files[self::SIGNATURE]);

        return $this->check($list, $signature, $files);
    }

    /** Writes a checked package next to the other installed ones, all of it or nothing. */
    public function unpack(ExtensionPackage $package): string
    {
        $target = $this->path($package->manifest->id, $package->manifest->version);
        if (is_dir($target)) {
            throw new InvalidExtension(['This version is already on the panel.']);
        }
        $stage = $this->root().'/.stage-'.Str::random(16);
        try {
            foreach ([...$package->head(), ...$package->files] as $name => $content) {
                File::ensureDirectoryExists(dirname("{$stage}/{$name}"), 0700);
                if (file_put_contents("{$stage}/{$name}", $content) !== strlen($content)) {
                    throw new RuntimeException('Could not write the extension.');
                }
            }
            $this->protect($stage, true);
            if (! @rename($stage, $target)) {
                throw new RuntimeException('Could not write the extension.');
            }
        } finally {
            $this->delete($stage);
        }

        return $target;
    }

    /**
     * The installed files, compared with their list again. Called before
     * each run: nothing may have been changed, added or removed.
     *
     * @throws InvalidExtension
     */
    public function installed(string $directory): ExtensionPackage
    {
        $files = [];
        $total = 0;
        foreach ($this->list($directory) as $name => $path) {
            $size = @filesize($path);
            if ($size === false || count($files) >= self::MAX_FILES + 2 || $size > self::MAX_FILE || $total + $size > self::MAX_TOTAL
                || (! in_array($name, [self::LIST, self::SIGNATURE], true) && ! self::allowed($name))) {
                throw new InvalidExtension(['The files of the extension were changed.']);
            }
            $total += $size;
            $content = rescue(fn () => File::get($path), report: false);
            if (! is_string($content)) {
                throw new InvalidExtension(['The files of the extension are missing.']);
            }
            $files[$name] = $content;
        }
        if (! isset($files[self::LIST])) {
            throw new InvalidExtension(['The files of the extension are missing.']);
        }
        [$list, $signature] = [$files[self::LIST], $files[self::SIGNATURE] ?? null];
        unset($files[self::LIST], $files[self::SIGNATURE]);

        return $this->check($list, $signature, $files, installed: true);
    }

    public function remove(string $id, string $version): void
    {
        $this->delete($this->path($id, $version));
    }

    /**
     * @param  array<string, string>  $files
     *
     * @throws InvalidExtension
     */
    private function check(string $list, ?string $signature, array $files, bool $installed = false): ExtensionPackage
    {
        if (count($files) > self::MAX_FILES || strlen($list) + strlen((string) $signature) + array_sum(array_map(strlen(...), $files)) > self::MAX_TOTAL) {
            throw new InvalidExtension(['The package is damaged or too large.']);
        }
        $data = json_decode($list, true, 8);
        if (! is_array($data)) {
            throw new InvalidExtension(['The list of files in the package is damaged.']);
        }
        $named = array_key_exists('public_key', $data);
        if ($named && $signature === null) {
            throw new InvalidExtension(['The package names a key but is not signed.']);
        }
        $key = is_string($data['public_key'] ?? null) ? base64_decode($data['public_key'], true) : false;
        $bytes = base64_decode(trim((string) $signature), true);
        if (($named || $signature !== null) && (! is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || ! is_string($bytes) || strlen($bytes) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($bytes, self::PURPOSE.$list, $key))) {
            throw new InvalidExtension(['The signature of the package is wrong.']);
        }
        if (($data['format'] ?? null) !== 1 || ! is_array($data['files'] ?? null)) {
            throw new InvalidExtension(['This package needs a newer panel.']);
        }
        $expected = $data['files'];
        $actual = array_map(fn (string $content): string => hash('sha256', $content), $files);
        ksort($expected);
        ksort($actual);
        if ($expected !== $actual || count(array_unique(array_map(strtolower(...), array_keys($files)))) !== count($files)) {
            throw new InvalidExtension(['The files of the package are not the listed ones.']);
        }

        $manifest = ExtensionManifest::parse($files[ExtensionManifest::FILE] ?? '');
        $problems = [];
        foreach ($manifest->module->pages ?? [] as $page) {
            if (! isset($files[$page['entry']]) || ($page['style'] !== null && ! isset($files[$page['style']]))) {
                throw new InvalidExtension(['A module page refers to a missing file.']);
            }
        }
        if (! isset($files['src/Extension.php'])) {
            $problems[] = 'src/Extension.php is missing.';
        }
        if (isset($files['icon.png']) && (strlen($files['icon.png']) > 65536 || ! str_starts_with($files['icon.png'], "\x89PNG\r\n\x1a\n"))) {
            $problems[] = 'icon.png must be a PNG of at most 64 KiB.';
        }
        foreach ($files as $name => $content) {
            if (str_starts_with($name, 'ui/') && $manifest->module === null) {
                throw new InvalidExtension(['Only modules may include files under ui/.']);
            }
            // Signed bytes already passed syntax checks when the package was read.
            if ($installed && $manifest->module !== null) {
                continue;
            }
            if (str_ends_with($name, '.php')) {
                try {
                    if (PhpToken::tokenize($content, TOKEN_PARSE) === []) {
                        $problems[] = "{$name} is empty.";
                    }
                } catch (ParseError $e) {
                    $problems[] = "{$name}, line {$e->getLine()}: {$e->getMessage()}";
                }
            } elseif (str_starts_with($name, 'lang/') && ! self::translates($content)) {
                $problems[] = "{$name} must map English texts to translated ones.";
            }
        }
        if ($problems !== []) {
            throw new InvalidExtension($problems);
        }

        return new ExtensionPackage($manifest, base64_encode((string) $key), hash('sha256', $list), $list, $signature === null ? null : trim($signature), $files);
    }

    private static function translates(string $json): bool
    {
        $texts = json_decode($json, true, 2);

        return is_array($texts) && count($texts) <= 2000
            && array_all($texts, fn (mixed $text, int|string $key): bool => is_string($key) && is_string($text) && trim($text) !== '' && mb_strlen($text) <= 1000);
    }

    /** @return array<string, string> paths by name; a link counts as damage */
    private function list(string $directory): array
    {
        if (is_link($directory)) {
            throw new InvalidExtension(['The files of the extension were changed.']);
        }
        if (! is_dir($directory)) {
            return [];
        }
        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen(rtrim($directory, '/\\')) + 1));
            if ($file->isLink() || ! $file->isFile()) {
                throw new InvalidExtension(["{$name} is not a plain file."]);
            }
            $files[$name] = $file->getPathname();
        }

        return $files;
    }

    /** Read-only files in read-only directories: a class that opens files can write neither (ADR 0109 §3). */
    private function protect(string $directory, bool $locked): void
    {
        chmod($directory, 0700);
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
            if (! $file->isLink()) {
                chmod($file->getPathname(), $file->isDir() ? 0700 : ($locked ? 0400 : 0600));
            }
        }
        if ($locked) {
            foreach ([...File::allDirectories($directory), $directory] as $path) {
                chmod($path, 0500);
            }
        }
    }

    private function delete(string $directory): void
    {
        if (is_dir($directory)) {
            $this->protect($directory, false);
            File::deleteDirectory($directory);
        }
    }
}
