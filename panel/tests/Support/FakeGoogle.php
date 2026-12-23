<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Google\GoogleApi;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** One Google Drive in memory, answering like the requests of docs/adr/0083 expect. */
final class FakeGoogle
{
    /** @var array<string, array{name: string, folder: bool, bytes: string, size: int, done: bool}> */
    public array $files = [];

    /** @var list<string> */
    public array $calls = [];

    /** What the next piece meets: null, "lost" (stored, its answer lost) or "half" (only a part stored). */
    public ?string $nextPiece = null;

    public string $device = 'pending';

    public string $scope = GoogleApi::SCOPE;

    public bool $revoked = false;

    private int $ids = 0;

    public function __construct()
    {
        Http::fake(fn (Request $request) => $this->answer($request));
    }

    /** @return list<string> names of the finished files */
    public function names(): array
    {
        return array_values(array_map(static fn (array $file): string => $file['name'], array_filter($this->files, static fn (array $file): bool => ! $file['folder'] && $file['done'])));
    }

    private function answer(Request $request): mixed
    {
        $url = parse_url($request->url());
        parse_str($url['query'] ?? '', $query);
        $path = $url['path'] ?? '';
        $this->calls[] = $request->method().' '.$path;

        if ($url['host'] === 'oauth2.googleapis.com') {
            return $this->oauth($path, $request->data());
        }

        if ($request->method() === 'PUT') {
            return $this->piece((string) $query['upload_id'], $request);
        }

        if ($request->header('Authorization') !== ['Bearer access-1']) {
            return $request->method() === 'DELETE' && isset($query['upload_id']) ? Http::response('', 499) : Http::response(['error' => ['errors' => [['reason' => 'authError']]]], 401);
        }

        if ($path === '/drive/v3/about') {
            return Http::response(['user' => ['permissionId' => 'account-1', 'emailAddress' => 'backups@example.com']]);
        }

        if ($path === '/drive/v3/files/generateIds') {
            return Http::response(['ids' => ['file-id-000'.++$this->ids]]);
        }

        if ($path === '/upload/drive/v3/files') {
            $data = json_decode($request->body(), true);
            $this->files[$data['id']] = ['name' => $data['name'], 'folder' => false, 'bytes' => '', 'size' => (int) $request->header('X-Upload-Content-Length')[0], 'done' => false];

            return Http::response('', 200, ['Location' => 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&upload_id='.$data['id']]);
        }

        if ($path === '/drive/v3/files' && $request->method() === 'POST') {
            $id = 'folder-id-0'.++$this->ids;
            $this->files[$id] = ['name' => $request->data()['name'], 'folder' => true, 'bytes' => '', 'size' => 0, 'done' => true];

            return Http::response(['id' => $id]);
        }

        if ($path === '/drive/v3/files') {
            preg_match("/name = '(.*?)' and trashed = false and mimeType (!?=)/", (string) $query['q'], $match);
            $found = array_filter($this->files, static fn (array $file): bool => $file['done'] && $file['name'] === $match[1] && $file['folder'] === ($match[2] === '='));

            return Http::response(['files' => array_map(static fn (string $id): array => ['id' => $id], array_keys($found))]);
        }

        $id = basename($path);

        if (! ($this->files[$id]['done'] ?? false)) {
            return Http::response(['error' => ['errors' => [['reason' => 'notFound']]]], 404);
        }

        if ($request->method() === 'DELETE') {
            unset($this->files[$id]);

            return Http::response('', 204);
        }

        if (($query['alt'] ?? '') === 'media') {
            preg_match('/bytes=(\d+)-(\d+)/', $request->header('Range')[0], $range);

            return Http::response(substr($this->files[$id]['bytes'], (int) $range[1], $range[2] - $range[1] + 1), 206);
        }

        return Http::response(['size' => (string) strlen($this->files[$id]['bytes']), 'trashed' => false]);
    }

    private function piece(string $id, Request $request): mixed
    {
        $file = &$this->files[$id];
        $range = $request->header('Content-Range')[0];
        $lost = false;

        if (preg_match('/bytes (\d+)-(\d+)\//', $range, $match) === 1) {
            if ((int) $match[1] !== strlen($file['bytes'])) {
                return Http::response('', 400);
            }

            $body = $request->body();
            $lost = $this->nextPiece === 'lost';
            $file['bytes'] .= $this->nextPiece === 'half' ? substr($body, 0, intdiv(strlen($body), 2)) : $body;
            $this->nextPiece = null;
        }

        $file['done'] = strlen($file['bytes']) === $file['size'];

        if ($lost) {
            throw new ConnectionException('cURL error 28 for '.$request->url());
        }

        return $file['done'] ? Http::response(['id' => $id]) : Http::response('', 308, $file['bytes'] === '' ? [] : ['Range' => 'bytes=0-'.(strlen($file['bytes']) - 1)]);
    }

    /** @param  array<string, mixed>  $data */
    private function oauth(string $path, array $data): mixed
    {
        if ($path === '/device/code') {
            return Http::response(['device_code' => 'device-secret', 'user_code' => 'GQVQ-JKEC', 'verification_url' => 'https://www.google.com/device', 'expires_in' => 1800, 'interval' => 5]);
        }

        if ($data['grant_type'] === 'refresh_token') {
            return $this->revoked ? Http::response(['error' => 'invalid_grant'], 400) : Http::response(['access_token' => 'access-1', 'expires_in' => 3599]);
        }

        if ($this->device === 'down') {
            throw new ConnectionException('timeout');
        }

        return match ($this->device) {
            'pending' => Http::response(['error' => 'authorization_pending'], 428),
            'denied' => Http::response(['error' => 'access_denied'], 403),
            default => Http::response(['access_token' => 'access-1', 'refresh_token' => 'refresh-secret', 'expires_in' => 3599, 'scope' => $this->scope]),
        };
    }
}
