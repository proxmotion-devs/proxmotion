<?php

declare(strict_types=1);

namespace App\Domain\Google;

use App\Domain\Settings\Connections;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use SensitiveParameter;
use Throwable;

/**
 * Files of the panel in one Google Drive (docs/adr/0083). Every file gets its
 * ID before its first byte is sent, so a lost answer never loses a file.
 */
final class GoogleDrive
{
    private const string FOLDER = 'application/vnd.google-apps.folder';

    /** Google takes pieces of a multiple of 256 KiB. */
    public const int PIECE = 8 * 1024 * 1024;

    /** @param  array<string, mixed>  $account  client_id, client_secret, refresh_token */
    public function __construct(private readonly GoogleApi $api, #[SensitiveParameter] private readonly array $account) {}

    /**
     * The account an Owner connected on Panel settings.
     *
     * @return array<string, mixed>|null
     */
    public static function connected(): ?array
    {
        $saved = Connections::saved('google');

        return filled($saved['refresh_token'] ?? null) ? $saved : null;
    }

    /**
     * For what was set up with an account earlier: after signing in to the
     * same account again, the new sign-in counts.
     *
     * @param  array<string, mixed>  $account
     */
    public static function with(#[SensitiveParameter] array $account): self
    {
        $now = self::connected();

        return new self(app(GoogleApi::class), $now !== null && ($now['account_id'] ?? null) === ($account['account_id'] ?? '') ? $now : $account);
    }

    /** @return array{id: string, email: string} */
    public function owner(): array
    {
        $user = $this->ask('GET', '/drive/v3/about?fields=user(permissionId,emailAddress)')->json('user');

        if (! is_array($user) || ! is_string($user['permissionId'] ?? null)) {
            throw new DriveFailed('Google did not say which account this is.');
        }

        return ['id' => $user['permissionId'], 'email' => is_string($user['emailAddress'] ?? null) ? $user['emailAddress'] : ''];
    }

    /** An ID for a file that will be made. */
    public function newId(): string
    {
        $id = $this->ask('GET', '/drive/v3/files/generateIds?count=1&space=drive&type=files')->json('ids.0');

        return self::id($id);
    }

    /** The folder of that name, made when there is none. */
    public function folder(string $name): string
    {
        $found = $this->named($name, true)[0] ?? null;

        return $found ?? self::id($this->ask('POST', '/drive/v3/files?fields=id', ['name' => $name, 'mimeType' => self::FOLDER])->json('id'));
    }

    /** @return list<string> IDs of the panel's files of that name, the oldest first */
    public function named(string $name, bool $folder = false): array
    {
        $query = "name = '".addcslashes($name, "\\'")."' and trashed = false and mimeType ".($folder ? '=' : '!=')." '".self::FOLDER."'";
        $files = $this->ask('GET', '/drive/v3/files?'.http_build_query(['q' => $query, 'orderBy' => 'createdTime', 'pageSize' => 100, 'fields' => 'files(id)', 'spaces' => 'drive']))->json('files');

        return array_map(static fn (mixed $file): string => self::id(is_array($file) ? $file['id'] ?? null : null), is_array($files) ? array_values($files) : []);
    }

    /** Begin a file: the address its pieces go to, valid for a week and as good as a password. */
    public function begin(string $id, string $name, string $folder, int $size): string
    {
        $response = $this->ask('POST', '/upload/drive/v3/files?uploadType=resumable&fields=id', ['id' => $id, 'name' => $name, 'parents' => [$folder]], [
            'X-Upload-Content-Type' => 'application/octet-stream', 'X-Upload-Content-Length' => $size,
        ]);
        $address = $response->header('Location');

        if (! str_starts_with($address, GoogleApi::DRIVE.'/')) {
            throw new DriveFailed('Google answered with an unexpected address.');
        }

        return $address;
    }

    /**
     * Send the bytes from $offset on. A piece whose answer was lost is asked
     * for first, never sent blindly a second time. At most six minutes, so a
     * part always fits the job that copies it.
     *
     * @param  resource  $stream  positioned anywhere; its start is the byte at $offset
     */
    public function put(#[SensitiveParameter] string $address, int $offset, int $total, $stream): void
    {
        $length = (int) (fstat($stream)['size'] ?? 0);
        $end = $offset + $length;
        $position = $offset;

        for ($try = 0; $try < 3; $try++) {
            rewind($stream);
            fseek($stream, $position - $offset);
            $bytes = (string) stream_get_contents($stream);
            $response = null;

            try {
                $response = $this->api->send('PUT', $address, ['Content-Range' => "bytes {$position}-".($end - 1)."/{$total}"], $bytes, 'application/octet-stream', 90);
            } catch (DriveFailed) {
                // Whether it arrived is asked next.
            }

            if ($response === null || ! in_array($response->status(), [200, 201, 308], true)) {
                $response = $this->api->send('PUT', $address, ['Content-Range' => "bytes */{$total}"], timeout: 30);
            }

            if (in_array($response->status(), [200, 201], true)) {
                return;
            }

            if ($response->status() !== 308) {
                throw GoogleApi::failed($response);
            }

            $received = preg_match('/\Abytes=0-(\d+)\z/', $response->header('Range'), $match) === 1 ? (int) $match[1] + 1 : 0;

            if ($received >= $end) {
                return;
            }

            if ($received < $offset) {
                throw new DriveFailed('Google lost a part of the file.');
            }

            $position = $received;
        }

        throw new DriveFailed('Google did not take a part of the file.');
    }

    /** The bytes of a finished file; null when there is none. */
    public function size(string $id): ?int
    {
        try {
            $file = $this->ask('GET', '/drive/v3/files/'.rawurlencode($id).'?fields=size,trashed')->json();
        } catch (DriveFailed $e) {
            return $e->status === 404 ? null : throw $e;
        }

        return is_array($file) && ($file['trashed'] ?? false) !== true && is_numeric($file['size'] ?? null) ? (int) $file['size'] : null;
    }

    public function read(string $id, int $offset, int $length): string
    {
        $response = $this->ask('GET', '/drive/v3/files/'.rawurlencode($id).'?alt=media', headers: ['Range' => "bytes={$offset}-".($offset + $length - 1)]);

        if ($response->status() !== 206 && ! ($offset === 0 && strlen($response->body()) <= $length)) {
            throw new DriveFailed('Google sent another part of the file.');
        }

        return $response->body();
    }

    /** Gone for good, not moved to the trash. A file that is not there is fine. */
    public function delete(string $id): void
    {
        try {
            $this->ask('DELETE', '/drive/v3/files/'.rawurlencode($id));
        } catch (DriveFailed $e) {
            if ($e->status !== 404) {
                throw $e;
            }
        }
    }

    /** End an upload that will not be finished. */
    public function abandon(#[SensitiveParameter] string $address): void
    {
        $this->api->send('DELETE', $address);
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @param  array<string, string|int>  $headers
     */
    private function ask(string $method, string $path, ?array $json = null, array $headers = []): Response
    {
        $body = $json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR);
        $send = fn (bool $fresh): Response => $this->api->send($method, GoogleApi::DRIVE.$path, $headers + ['Authorization' => 'Bearer '.$this->token($fresh)], $body);
        $response = $send(false);

        if ($response->status() === 401) {
            $response = $send(true);
        }

        return $response->successful() ? $response : throw GoogleApi::failed($response);
    }

    /** An access token lasts an hour; it is kept encrypted for less. */
    private function token(bool $fresh): string
    {
        [$client, $secret, $refresh] = array_map(fn (string $key): string => (string) ($this->account[$key] ?? ''), ['client_id', 'client_secret', 'refresh_token']);
        $key = 'google-access:'.hash('sha256', $client.'|'.$refresh);
        $kept = $fresh ? null : Cache::get($key);

        if (is_string($kept)) {
            try {
                return Crypt::decryptString($kept);
            } catch (Throwable) {
                // Of another APP_KEY.
            }
        }

        $access = $this->api->access($client, $secret, $refresh);

        if ($access['seconds'] > 600) {
            Cache::put($key, Crypt::encryptString($access['token']), $access['seconds'] - 300);
        }

        return $access['token'];
    }

    private static function id(mixed $id): string
    {
        return is_string($id) && preg_match('/\A[\w-]{10,200}\z/', $id) === 1 ? $id : throw new DriveFailed('Google answered without a file ID.');
    }
}
