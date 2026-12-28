<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

use App\Proxmox\Resources\ClusterResource;

/**
 * GET /nodes/{node}/apt/repositories: where a node gets its packages from
 * (Sys.Audit on the node, docs/adr/0098, 0099).
 */
final readonly class NodeRepositories
{
    /**
     * @param  list<array{name: string, origin: string|null, uris: list<string>, suites: list<string>, components: list<string>, is_enabled: bool}>  $repositories
     * @param  list<string>  $problems
     */
    public function __construct(public array $repositories, public array $problems) {}

    /**
     * @param  array<mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $infos = ClusterResource::listOfArrays($data['infos'] ?? []);
        $repositories = $problems = [];

        foreach (ClusterResource::listOfArrays($data['files'] ?? []) as $file) {
            foreach (ClusterResource::listOfArrays($file['repositories'] ?? []) as $index => $repository) {
                $about = fn (string $kind): array => array_values(array_filter($infos, fn (array $info): bool => ($info['kind'] ?? null) === $kind
                    && ($info['path'] ?? null) === ($file['path'] ?? '') && (int) ($info['index'] ?? -1) === $index));
                $isEnabled = (bool) ($repository['Enabled'] ?? false);
                $repositories[] = [
                    'name' => basename(self::text($file['path'] ?? null) ?? ''),
                    'origin' => self::text($about('origin')[0]['message'] ?? null),
                    'uris' => self::texts($repository['URIs'] ?? []),
                    'suites' => self::texts($repository['Suites'] ?? []),
                    'components' => self::texts($repository['Components'] ?? []),
                    'is_enabled' => $isEnabled,
                ];

                foreach ($isEnabled ? $about('warning') : [] as $warning) {
                    $problems[] = self::text($warning['message'] ?? null);
                }
            }
        }

        foreach (ClusterResource::listOfArrays($data['errors'] ?? []) as $error) {
            $problems[] = self::text($error['error'] ?? null);
        }

        return new self(array_slice($repositories, 0, 100), array_slice(array_values(array_unique(array_filter($problems))), 0, 20));
    }

    /**
     * The Debian release the enabled Debian repositories name, e.g. trixie.
     * Null when they name none or several.
     */
    public function debianRelease(): ?string
    {
        $releases = [];

        foreach ($this->repositories as $repository) {
            foreach ($repository['is_enabled'] && $repository['origin'] === 'Debian' ? $repository['suites'] : [] as $suite) {
                if (preg_match('/^([a-z]+)(?:-(?:updates|security|backports))?$/', $suite, $match) === 1) {
                    $releases[$match[1]] = true;
                }
            }
        }

        return count($releases) === 1 ? array_key_first($releases) : null;
    }

    private static function text(mixed $value): ?string
    {
        // An address may carry a login, which is nobody's business here.
        return is_string($value) && $value !== '' ? mb_substr((string) preg_replace('#//[^/@\s]+@#', '//', $value), 0, 300) : null;
    }

    /**
     * @return list<string>
     */
    private static function texts(mixed $values): array
    {
        return array_slice(array_values(array_filter(array_map(self::text(...), (array) $values))), 0, 20);
    }
}
