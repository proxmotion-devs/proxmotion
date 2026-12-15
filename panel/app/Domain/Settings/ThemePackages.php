<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Support\ThemeBuild;
use GuzzleHttp\Psr7\Utils;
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
    private function check(bool $ok): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['theme' => __('Invalid, incompatible or untrusted theme package.')]);
        }
    }

    /** @return array<string,mixed> */
    private function verify(string $raw, string $signature): array
    {
        $data = json_decode($raw, true, 16);
        $this->check(is_array($data) && is_string($data['publisher'] ?? null));
        // Only the configured publisher key can authorize the exact manifest bytes.
        $keys = config('proxmotion.theme_keys');
        $key = is_array($keys) ? ($keys[$data['publisher']] ?? null) : null;
        $public = is_string($key) ? base64_decode($key, true) : false;
        $sig = base64_decode($signature, true);
        $this->check(function_exists('sodium_crypto_sign_verify_detached') && is_string($public) && strlen($public) === 32 && is_string($sig) && strlen($sig) === 64 && sodium_crypto_sign_verify_detached($sig, $raw, $public));
        $this->check(($data['format'] ?? null) === 1 && ($data['api'] ?? null) === ThemeBuild::API && ($data['panel'] ?? null) === config('proxmotion.version'));
        foreach (['id', 'name', 'version', 'script', 'publisher'] as $field) {
            $this->check(is_string($data[$field] ?? null) && strlen($data[$field]) <= 128 && trim($data[$field]) !== '');
        }
        $this->check($this->validKey($data['id'].'@'.$data['version']) && ! in_array($data['id'], ['default', 'harbor'], true) && ! is_dir(public_path('build/themes/'.$data['id'])));
        $this->check(is_array($data['files'] ?? null) && count($data['files']) <= 1500 && is_array($data['styles'] ?? null) && array_is_list($data['styles']));
        foreach ($data['files'] as $file => $hash) {
            $this->check(is_string($file) && strlen($file) < 220 && (bool) preg_match('~\A(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*\z~', $file) && isset(self::TYPES[pathinfo($file, PATHINFO_EXTENSION)]) && is_string($hash) && (bool) preg_match('/\A[a-f0-9]{64}\z/', $hash));
        }
        $this->check(isset($data['files'][$data['script']]) && str_ends_with($data['script'], '.js'));
        foreach ($data['styles'] as $style) {
            $this->check(is_string($style) && isset($data['files'][$style]) && str_ends_with($style, '.css'));
        }

        return $data;
    }

    public function validKey(string $key): bool
    {
        return (bool) preg_match('/\A[a-z][a-z0-9-]{0,62}@[0-9]{1,9}\.[0-9]{1,9}\.[0-9]{1,9}\z/', $key);
    }

    /** @return array<string,mixed>|null */
    public function installed(string $key, bool $complete = false): ?array
    {
        if (! $this->validKey($key)) {
            return null;
        }
        $dir = $this->root().'/'.$key;
        if (! is_file("$dir/package.json") || ! is_file("$dir/package.sig")) {
            return null;
        }
        try {
            $raw = (string) file_get_contents("$dir/package.json");
            $data = $this->verify($raw, (string) file_get_contents("$dir/package.sig"));
            $this->check($key === $data['id'].'@'.$data['version']);
            foreach ([$data['script'], ...$data['styles']] as $entry) {
                $this->check(is_file("$dir/$entry") && hash_file('sha256', "$dir/$entry") === $data['files'][$entry]);
            }
            if ($complete) {
                foreach ($data['files'] as $name => $hash) {
                    $this->check(is_file("$dir/$name") && hash_file('sha256', "$dir/$name") === $hash);
                }
            }

            return [...$data, 'digest' => hash('sha256', $raw)];
        } catch (ValidationException) {
            return null;
        }
    }

    private function checkEntrySize(mixed $size): void
    {
        $this->check(is_int($size) && $size >= 0 && $size <= 16777216);
    }

    /** @return array<string,mixed> */
    public function upload(string $path, ?string $confirmation): array
    {
        $zip = new ZipArchive;
        $this->check($zip->open($path, ZipArchive::RDONLY) === true);
        // Extract only verified entries. Publish the whole directory in one rename.
        $tmp = $this->root().'/.stage-'.bin2hex(random_bytes(16));
        try {
            $this->check($zip->numFiles <= 1502);
            $names = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $this->check($stat !== false);
                $name = $zip->getNameIndex($i);
                $this->check(is_string($name) && ! isset($names[$name]) && $zip->getExternalAttributesIndex($i, $os, $attr) && in_array(($attr >> 16) & 0170000, [0, 0100000], true));
                $this->checkEntrySize($stat['size']);
                $total += $stat['size'];
                $this->check($total <= 67108864);
                $names[$name] = $stat['size'];
            }
            $raw = (string) $zip->getFromName('package.json', 524289);
            $sig = (string) $zip->getFromName('package.sig', 129);
            $this->check(strlen($raw) <= 524288 && strlen($sig) <= 128);
            $data = $this->verify($raw, $sig);
            $this->check(count($names) === count($data['files']) + 2);
            $key = $data['id'].'@'.$data['version'];
            $target = $this->root().'/'.$key;
            $this->check(! file_exists($target));
            foreach (glob($this->root().'/'.$data['id'].'@*', GLOB_ONLYDIR) ?: [] as $existing) {
                $this->check(is_file($existing.'/package.json'));
                $old = json_decode((string) file_get_contents($existing.'/package.json'), true);
                $this->check(is_array($old) && ($old['publisher'] ?? null) === $data['publisher']);
            }
            $digest = hash('sha256', $raw);
            if ($confirmation !== null) {
                $this->check(hash_equals($digest, $confirmation));
                File::ensureDirectoryExists($tmp, 0700, true);
            }
            $preview = null;
            foreach ($data['files'] as $file => $hash) {
                $this->check(isset($names[$file]));
                $bytes = $zip->getFromName($file, $names[$file] + 1);
                $this->check(is_string($bytes) && strlen($bytes) === $names[$file] && hash('sha256', $bytes) === $hash);
                if ($file === 'preview.png') {
                    $this->check(strlen($bytes) <= 524288 && str_starts_with($bytes, "\x89PNG\r\n\x1a\n"));
                    $preview = 'data:image/png;base64,'.base64_encode($bytes);
                }
                if ($confirmation !== null) {
                    File::ensureDirectoryExists(dirname("$tmp/$file"), 0700, true);
                    $this->check(file_put_contents("$tmp/$file", $bytes) === strlen($bytes));
                }
            }
            if ($confirmation !== null) {
                $this->check(file_put_contents("$tmp/package.json", $raw) === strlen($raw) && file_put_contents("$tmp/package.sig", $sig) === strlen($sig));
                $this->check(rename($tmp, $target));
            }

            return ['key' => $key, 'publisher' => $data['publisher'], 'name' => $data['name'], 'size' => $total, 'digest' => $digest, 'preview' => $preview];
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
            if ($old !== null) {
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
