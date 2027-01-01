<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Support\ThemeBuild;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use ZipArchive;

final class ThemePackages
{
    public const TYPES = ['js' => 'text/javascript', 'css' => 'text/css', 'ttf' => 'font/ttf', 'woff2' => 'font/woff2', 'woff' => 'font/woff', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'avif' => 'image/avif', 'ico' => 'image/x-icon'];

    public function root(): string
    {
        return storage_path('app/private/themes');
    }

    /** @phpstan-assert true $ok */
    private function check(bool $ok, string $message = 'The theme archive is malformed or contains unsupported files.'): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['theme' => __($message)]);
        }
    }

    /** @return array<string,mixed> */
    private function signedManifest(string $raw, string $signature, bool $allowNew = false, ?string $submittedKey = null): array
    {
        $data = json_decode($raw, true, 16);
        $this->check(is_array($data) && is_string($data['publisher'] ?? null));
        $publisher = $data['publisher'];
        $id = $data['id'] ?? null;
        $this->check(is_string($id));
        $official = config('proxmotion.theme_official_keys', []);
        $keys = config('proxmotion.theme_keys');
        $this->check(is_array($official), 'Invalid theme publisher configuration.');
        unset($data['_new_key']);

        // Reserve both names. A custom key cannot impersonate an official
        // publisher, and an official key cannot sign an unrelated theme.
        if (isset($official[$publisher]) || isset($official[$id])) {
            $this->check($publisher === $id && config('proxmotion.theme_official') === true, 'This official theme is disabled or its publisher does not match.');
            $key = $official[$publisher];
        } else {
            $this->check(is_array($keys), 'Invalid theme publisher configuration.');
            $saved = PanelSettings::themePublishers()[$publisher] ?? null;
            $key = $keys[$publisher] ?? $saved['key'] ?? null;
            if (! isset($keys[$publisher]) && $saved !== null) {
                $this->check($saved['enabled'], 'Trust for this theme publisher is disabled.');
            }
            if ($key === null && $allowNew) {
                $this->check($this->validPublisher($publisher), 'The theme publisher ID is invalid.');
                $candidate = $data['public_key'] ?? $submittedKey;
                $this->check($candidate !== null, 'This package does not include a publisher key. Enter the public key provided by the publisher.');
                $key = $candidate;
                $data['_new_key'] = $key;
            }
        }

        $public = is_string($key) ? base64_decode($key, true) : false;
        $sig = base64_decode($signature, true);
        $this->check(is_string($public) && strlen($public) === 32, 'This theme publisher is not trusted. Check the configured publisher keys.');
        foreach ([$data['public_key'] ?? null, $submittedKey] as $claimed) {
            $this->check($claimed === null || $claimed === base64_encode($public), 'This package uses a different key for the theme publisher.');
        }
        $this->check(function_exists('sodium_crypto_sign_verify_detached') && is_string($sig) && strlen($sig) === 64 && sodium_crypto_sign_verify_detached($sig, $raw, $public), 'The theme signature is missing or invalid. Obtain a signed package from the publisher.');

        return $data;
    }

    /** @return array<string,mixed> */
    private function verify(string $raw, ?string $signature, bool $allowNew = false, ?string $submittedKey = null): array
    {
        if ($signature === null) {
            $data = json_decode($raw, true, 16);
            $this->check(is_array($data) && ($data['format'] ?? null) === AppearanceTheme::FORMAT, 'The theme signature is missing or invalid. Obtain a signed package from the publisher.');
            AppearanceTheme::validate($data);
            $this->checkIdentity($data);
            $this->check(! isset(config('proxmotion.theme_official_keys', [])[$data['id']]), 'This theme ID is reserved or invalid. Choose a different ID.');

            return [...$data, 'publisher' => null, 'files' => []];
        }

        $data = $this->signedManifest($raw, $signature, $allowNew, $submittedKey);
        $this->check(($data['format'] ?? null) === 1 && ThemeBuild::supports($data['api'] ?? null), 'This package requires a different theme API. Request an updated build.');
        $this->check(($data['panel'] ?? null) === config('proxmotion.version'), 'This theme targets another panel release. Request a build for the installed release.');
        $this->checkIdentity($data);
        foreach (['script', 'publisher'] as $field) {
            $this->check(is_string($data[$field] ?? null) && strlen($data[$field]) <= 128 && trim($data[$field]) !== '');
        }
        $this->check(is_array($data['files'] ?? null) && count($data['files']) <= 1500 && is_array($data['styles'] ?? null) && array_is_list($data['styles']));
        foreach ($data['files'] as $file => $hash) {
            $this->check(is_string($file) && strlen($file) < 220 && (bool) preg_match('~\A(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*\z~', $file) && isset(self::TYPES[pathinfo($file, PATHINFO_EXTENSION)]) && is_string($hash) && (bool) preg_match('/\A[a-f0-9]{64}\z/', $hash));
        }
        $this->check(! isset($data['settings']) || ThemeSettings::valid($data['settings']), 'The theme declares invalid settings. Request an updated build.');
        $this->check(isset($data['files'][$data['script']]) && str_ends_with($data['script'], '.js'));
        foreach ($data['styles'] as $style) {
            $this->check(is_string($style) && isset($data['files'][$style]) && str_ends_with($style, '.css'));
        }

        return $data;
    }

    /** @param array<string,mixed> $data */
    private function checkIdentity(array $data): void
    {
        foreach (['id', 'name', 'version'] as $field) {
            $this->check(is_string($data[$field] ?? null) && strlen($data[$field]) <= 128 && trim($data[$field]) !== '');
        }
        $this->check($this->validKey($data['id'].'@'.$data['version']) && ! in_array($data['id'], ThemeBuild::BUILTIN, true) && ! is_dir(public_path('build/themes/'.$data['id'])), 'This theme ID is reserved or invalid. Choose a different ID.');
    }

    public function validKey(string $key): bool
    {
        return (bool) preg_match('/\A[a-z][a-z0-9-]{0,62}@[0-9]{1,9}\.[0-9]{1,9}\.[0-9]{1,9}\z/', $key);
    }

    private function validPublisher(string $publisher): bool
    {
        return (bool) preg_match('/\A[a-z][a-z0-9-]{0,62}\z/', $publisher);
    }

    private function fingerprint(string $key): string
    {
        return hash('sha256', base64_decode($key));
    }

    /** @return list<array{id:string,fingerprint:string,enabled:bool}> */
    public function publishers(): array
    {
        $items = [];
        $official = config('proxmotion.theme_official_keys', []);
        $configured = config('proxmotion.theme_keys', []);
        foreach (PanelSettings::themePublishers() as $id => $item) {
            if (! isset($official[$id]) && ! isset($configured[$id])) {
                $items[] = ['id' => $id, 'fingerprint' => $this->fingerprint($item['key']), 'enabled' => $item['enabled']];
            }
        }

        return $items;
    }

    public function setPublisherTrust(string $publisher, string $fingerprint, bool $enabled): void
    {
        $saved = PanelSettings::themePublishers()[$publisher] ?? null;
        $this->check($this->validPublisher($publisher) && $saved !== null
            && ! isset(config('proxmotion.theme_official_keys', [])[$publisher])
            && ! isset(config('proxmotion.theme_keys', [])[$publisher])
            && hash_equals($this->fingerprint($saved['key']), $fingerprint), 'The publisher changed. Review the publisher again.');
        PanelSettings::saveThemePublisher($publisher, $saved['key'], $enabled);
    }

    /** @return array<string,mixed>|null */
    public function installed(string $key, bool $refresh = false): ?array
    {
        if (! $this->validKey($key)) {
            return null;
        }

        $dir = $this->root().'/'.$key;
        clearstatcache();
        if (! is_file("$dir/package.json")) {
            return null;
        }

        $raw = @file_get_contents("$dir/package.json");
        $signature = is_file("$dir/package.sig") ? @file_get_contents("$dir/package.sig") : null;
        if ($raw === false || $signature === false) {
            return null;
        }
        $digest = hash('sha256', $raw);
        $context = hash('sha256', serialize([
            $digest, $signature, ThemeBuild::API, config('proxmotion.version'),
            config('proxmotion.theme_official'), config('proxmotion.theme_official_keys'),
            config('proxmotion.theme_keys'), PanelSettings::themePublishers(),
        ]));
        $cacheKey = 'themes:verified:'.hash('sha256', $dir);
        $cached = $refresh ? null : Cache::get($cacheKey);

        try {
            if (is_array($cached) && $cached['context'] === $context
                && $cached['files'] === $this->fileState($dir, $cached['data']['files'])) {
                $this->checkIdentity($cached['data']);

                return $cached['data'];
            }

            $data = $this->verify($raw, $signature);
            $this->check($key === $data['id'].'@'.$data['version']);
            $files = $this->fileState($dir, $data['files']);
            foreach ($data['files'] as $name => $hash) {
                $this->check(hash_file('sha256', "$dir/$name") === $hash);
            }

            $data['digest'] = $digest;
            Cache::put($cacheKey, ['context' => $context, 'files' => $files, 'data' => $data], now()->addHour());

            return $data;
        } catch (ValidationException) {
            Cache::forget($cacheKey);

            return null;
        }
    }

    /**
     * @param  array<string,string>  $files
     * @return list<array{int,int,int,int,int}>
     */
    private function fileState(string $dir, array $files): array
    {
        $state = [];
        foreach (array_keys($files) as $name) {
            $stat = @lstat("$dir/$name");
            $this->check($stat !== false && ($stat['mode'] & 0170000) === 0100000);
            $state[] = [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']];
        }

        return $state;
    }

    public function refreshInstalled(): void
    {
        foreach (glob($this->root().'/*@*', GLOB_ONLYDIR) ?: [] as $path) {
            $this->installed(basename($path), refresh: true);
        }
    }

    /** @param array<string,mixed> $incoming */
    private function replacementDigest(string $target, array $incoming): ?string
    {
        if (! file_exists($target)) {
            return null;
        }

        $this->check($incoming['publisher'] !== null, 'This theme version is already installed. Choose a newer version.');
        $this->check(is_file("$target/package.json") && is_file("$target/package.sig"), 'Another publisher already owns this theme ID.');
        $raw = File::get("$target/package.json");
        $old = $this->signedManifest($raw, File::get("$target/package.sig"), isset($incoming['_new_key']), $incoming['_new_key'] ?? null);
        $this->check(($old['publisher'] ?? null) === $incoming['publisher'], 'Another publisher already owns this theme ID.');
        $this->check(($old['id'] ?? null) === $incoming['id'] && ($old['version'] ?? null) === $incoming['version']);
        $this->check(($old['panel'] ?? null) !== config('proxmotion.version') || ! ThemeBuild::supports($old['api'] ?? null), 'This theme version is already installed. Choose a newer version.');

        return hash('sha256', $raw);
    }

    private function moveDirectory(string $source, string $destination): void
    {
        // Windows can briefly keep new files open after the staging write.
        retry(PHP_OS_FAMILY === 'Windows' ? 5 : 1, function () use ($source, $destination): void {
            $this->check(@rename($source, $destination), 'Could not publish the theme. Check storage permissions and retry.');
        }, 100);
    }

    // The controller holds the theme management lock throughout inspection or installation.
    private function publish(string $stage, string $target, string $key, bool $replace): void
    {
        $backup = $stage.'-previous';
        // A missing bundle can still be selected after a restore. Never activate by installing.
        $reset = PanelSettings::theme() === $key;
        if ($replace) {
            $this->moveDirectory($target, $backup);
        }
        try {
            if ($reset) {
                PanelSettings::selectTheme('default');
            }
            $this->moveDirectory($stage, $target);
        } finally {
            if (is_dir($stage)) {
                if ($replace) {
                    $this->moveDirectory($backup, $target);
                }
                if ($reset) {
                    PanelSettings::selectTheme($key);
                }
            }
        }
        if ($replace) {
            File::deleteDirectory($backup);
        }
    }

    private function checkEntrySize(mixed $size): void
    {
        $this->check(is_int($size) && $size >= 0 && $size <= 16777216, 'A file exceeds the 16 MiB theme file limit or has an invalid size.');
    }

    /** @return array{array<string,int>,int} */
    private function inventory(ZipArchive $zip): array
    {
        $this->check($zip->numFiles <= 1502);
        $this->check($zip->locateName('package.json') !== false, 'This archive is missing package.json at its root. Upload an installable .proxtheme or .zip package, not a source archive.');
        $names = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $this->check($stat !== false);
            $name = $zip->getNameIndex($i);
            $this->check(is_string($name) && ! isset($names[$name]) && $zip->getExternalAttributesIndex($i, $os, $attr) && in_array(($attr >> 16) & 0170000, [0, 0100000], true));
            $this->checkEntrySize($stat['size']);
            $total += $stat['size'];
            $this->check($total <= 67108864, 'The unpacked theme exceeds 64 MiB.');
            $names[$name] = $stat['size'];
        }

        return [$names, $total];
    }

    /** @param array<string,mixed> $data */
    private function checkOwnership(array $data): void
    {
        foreach (glob($this->root().'/'.$data['id'].'@*', GLOB_ONLYDIR) ?: [] as $existing) {
            $this->check(is_file($existing.'/package.json'));
            $oldRaw = File::get($existing.'/package.json');
            $old = json_decode($oldRaw, true);
            $this->check(is_array($old) && ($old['publisher'] ?? null) === $data['publisher'], 'Another publisher already owns this theme ID.');
            $this->check($data['publisher'] !== null, 'An unsigned theme already uses this ID. Remove it or choose a different ID.');
            if (isset($data['_new_key'])) {
                $this->check(is_file($existing.'/package.sig'), 'Another publisher already owns this theme ID.');
                $this->signedManifest($oldRaw, File::get($existing.'/package.sig'), true, $data['_new_key']);
            }
        }
    }

    /**
     * @param  array<string,int>  $names
     * @param  array<string,string>  $files
     */
    private function extract(ZipArchive $zip, array $names, array $files, ?string $tmp): ?string
    {
        $preview = null;
        foreach ($files as $file => $hash) {
            $this->check(isset($names[$file]));
            $bytes = $zip->getFromName($file, $names[$file] + 1);
            $this->check(is_string($bytes) && strlen($bytes) === $names[$file] && hash('sha256', $bytes) === $hash, 'A theme file failed its integrity check. Download the package again.');
            if ($file === 'preview.png') {
                $this->check(strlen($bytes) <= 524288 && str_starts_with($bytes, "\x89PNG\r\n\x1a\n"));
                $preview = 'data:image/png;base64,'.base64_encode($bytes);
            }
            if ($tmp !== null) {
                File::ensureDirectoryExists(dirname("$tmp/$file"), 0700, true);
                $this->check(file_put_contents("$tmp/$file", $bytes) === strlen($bytes));
            }
        }

        return $preview;
    }

    /** @return array<string,mixed> */
    public function upload(string $path, ?string $confirmation, ?string $replaces = null, ?string $publisherKey = null, ?string $approvedFingerprint = null, bool $allowNew = false): array
    {
        $zip = new ZipArchive;
        $this->check($zip->open($path, ZipArchive::RDONLY) === true);
        // Extract only verified entries. Publish the whole directory in one rename.
        $tmp = $this->root().'/.stage-'.bin2hex(random_bytes(16));
        try {
            [$names, $total] = $this->inventory($zip);
            $raw = (string) $zip->getFromName('package.json', 524289);
            $sig = isset($names['package.sig']) ? (string) $zip->getFromName('package.sig', 129) : null;
            $this->check(strlen($raw) <= 524288 && ($sig === null || strlen($sig) <= 128));
            $data = $this->verify($raw, $sig, $allowNew, $publisherKey);
            $this->check(count($names) === count($data['files']) + ($sig === null ? 1 : 2), 'The theme archive contains unexpected files.');
            $key = $data['id'].'@'.$data['version'];
            $target = $this->root().'/'.$key;
            $previous = $this->replacementDigest($target, $data);
            $this->checkOwnership($data);
            $digest = hash('sha256', $raw);
            $fingerprint = isset($data['_new_key']) ? $this->fingerprint($data['_new_key']) : null;
            if ($confirmation !== null) {
                $this->check(hash_equals($digest, $confirmation) && $previous === $replaces, 'The package or installed version changed. Review the file again.');
                if ($fingerprint !== null) {
                    $this->check($approvedFingerprint !== null && hash_equals($fingerprint, $approvedFingerprint), 'Confirm the publisher fingerprint before installing this theme.');
                }
                File::ensureDirectoryExists($tmp, 0700, true);
            }
            $preview = $this->extract($zip, $names, $data['files'], $confirmation === null ? null : $tmp);
            if ($confirmation !== null) {
                $this->check(file_put_contents("$tmp/package.json", $raw) === strlen($raw)
                    && ($sig === null || file_put_contents("$tmp/package.sig", $sig) === strlen($sig)));
                if ($fingerprint !== null) {
                    // Publisher approval is explicit and remains valid if a later file move fails.
                    PanelSettings::saveThemePublisher($data['publisher'], $data['_new_key'], true);
                }
                $this->publish($tmp, $target, $key, $previous !== null);
            }

            return [
                'key' => $key,
                'appearance' => $data['publisher'] === null,
                'official' => $data['publisher'] !== null && isset(config('proxmotion.theme_official_keys', [])[$data['publisher']]),
                'publisher' => $data['publisher'],
                'newPublisherFingerprint' => $fingerprint,
                'name' => $data['name'],
                'size' => $total,
                'digest' => $digest,
                'preview' => $preview,
                'replaces' => $previous,
            ];
        } finally {
            $zip->close();
            if (is_dir($tmp)) {
                File::deleteDirectory($tmp);
            }
        }
    }

    /** @return list<array<string,string>> */
    public function updates(): array
    {
        $url = config('proxmotion.theme_feed');
        $this->check(is_string($url) && str_starts_with($url, 'https://'));
        $response = Http::withoutRedirecting()->timeout(8)->withOptions(['stream' => true])->get($url);
        $this->check($response->successful());
        $stream = $response->toPsrResponse()->getBody();
        $json = Utils::copyToString($stream, 1048577);
        $this->check(strlen($json) <= 1048576);
        $items = json_decode($json, true, 8);
        $this->check(is_array($items) && count($items) <= 50);
        $highest = [];
        foreach (glob($this->root().'/*@*', GLOB_ONLYDIR) ?: [] as $path) {
            $old = $this->installed(basename($path));
            if ($old !== null && $old['publisher'] !== null) {
                $current = $highest[$old['id']][$old['publisher']] ?? null;
                if ($current === null || version_compare($current, $old['version'], '<')) {
                    $highest[$old['id']][$old['publisher']] = $old['version'];
                }
            }
        }

        $updates = [];
        foreach ($items as $item) {
            try {
                $this->check(is_array($item) && is_string($item['manifest'] ?? null) && is_string($item['signature'] ?? null));
                $data = $this->verify($item['manifest'], $item['signature']);
            } catch (ValidationException) {
                continue;
            }
            $current = $highest[$data['id']][$data['publisher']] ?? null;
            if ($current !== null && version_compare($current, $data['version'], '<') && ! is_dir($this->root().'/'.$data['id'].'@'.$data['version'])) {
                $updates[] = ['name' => $data['name'], 'version' => $data['version'], 'notes' => is_string($data['notes'] ?? null) ? $data['notes'] : ''];
            }
        }

        return $updates;
    }
}
