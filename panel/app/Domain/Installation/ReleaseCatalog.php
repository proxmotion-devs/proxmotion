<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Match the host resolver (ADR 0061). Only consider published numeric
 * versions and the two suffixes understood by deploy/installer/install.sh.
 *
 * @phpstan-type Release array{version:string,channel:string,notes:string,url:string}
 */
final class ReleaseCatalog
{
    private const string VERSION = '/\A(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-(rc|beta)\.(0|[1-9]\d*))?\z/';

    public const CHANNELS = ['stable' => ['stable'], 'rc' => ['stable', 'rc'], 'beta' => ['stable', 'rc', 'beta']];

    public static function channel(string $version): ?string
    {
        return preg_match(self::VERSION, $version, $matches) ? ($matches[4] ?? 'stable') : null;
    }

    /** @return array<string,list<Release>> */
    public function fetch(): array
    {
        $end = microtime(true) + 15;
        $releases = [];
        for ($page = 1; $page <= 100; $page++) {
            $remaining = $end - microtime(true);
            if ($remaining <= 0) {
                throw new RuntimeException('Release check timed out.');
            }
            $response = Http::acceptJson()->withoutRedirecting()->timeout($remaining)->connectTimeout(min(4, $remaining))
                ->withOptions(['stream' => true, 'read_timeout' => 5])
                ->get('https://api.github.com/repos/proxmotion-devs/proxmotion/releases', ['page' => $page, 'per_page' => 100]);
            if (! $response->successful()) {
                throw new RuntimeException('Release catalog unavailable.');
            }
            $stream = $response->toPsrResponse()->getBody();
            $body = Utils::copyToString($stream, 16777217);
            $stream->close();
            if (strlen($body) > 16777216) {
                throw new RuntimeException('Release page too large.');
            }
            $rows = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
            if (! is_array($rows) || count($rows) > 100) {
                throw new RuntimeException('Invalid release page.');
            }
            foreach ($rows as $row) {
                if (! is_object($row) || ! is_bool($row->draft ?? null)) {
                    throw new RuntimeException('Invalid release.');
                }
                if ($row->draft || (property_exists($row, 'published_at') && $row->published_at === null)) {
                    continue;
                }
                if (! is_string($row->published_at ?? null) || $row->published_at === '' || ! is_string($row->tag_name ?? null) || ! is_bool($row->prerelease ?? null)) {
                    throw new RuntimeException('Incomplete release.');
                }
                if (! str_starts_with($row->tag_name, 'v')) {
                    continue;
                }
                $version = substr($row->tag_name, 1);
                $channel = self::channel($version);
                if ($channel === null || ($channel === 'stable' && $row->prerelease)) {
                    continue;
                }
                $releases[$version] = [
                    'version' => $version, 'channel' => $channel,
                    'notes' => is_string($row->body ?? null) ? Str::limit(trim($row->body), 4000) : '',
                    'url' => 'https://github.com/proxmotion-devs/proxmotion/releases/tag/v'.$version,
                ];
            }
            if (count($rows) < 100) {
                break;
            }
        }
        if ($page > 100 || ! $releases) {
            throw new RuntimeException('No complete release catalog.');
        }
        uksort($releases, static fn (string $a, string $b): int => version_compare($b, $a));
        $catalog = [];
        foreach (self::CHANNELS as $name => $allowed) {
            $catalog[$name] = array_slice(array_values(array_filter($releases, static fn (array $release): bool => in_array($release['channel'], $allowed, true))), 0, 8);
        }

        return $catalog;
    }
}
