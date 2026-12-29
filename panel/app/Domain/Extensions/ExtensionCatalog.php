<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Domain\Apps\VersionRange;
use App\Domain\Installation\ComponentFeed;
use App\Support\Ssh\Signature;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * The signed list of extensions Proxmotion approved, of the keys it verified
 * and of what it revoked (docs/adr/0109 §10). `extensions:catalog` downloads it
 * once a day; pages read only what is stored, and only while its signature fits.
 *
 * @phpstan-type Release array{version: string, digest: string, url: string, panel: string|null, notes: array<string, string>}
 * @phpstan-type Listed array{id: string, name: string, publisher: string, key: string, category: string, description: array<string, string>, homepage: string|null, versions: list<Release>}
 * @phpstan-type Catalog array{issued: string, publishers: array<string, string>, extensions: array<string, Listed>, revoked: array<string, array<string, string>>}
 */
final class ExtensionCatalog
{
    public const string NAMESPACE = 'proxmotion-extension-catalog';

    private const string URL = 'https://github.com/proxmotion-devs/proxmotion/releases/download/extension-catalog/catalog.json';

    private const string PACKAGE_URL = '~\Ahttps://github\.com/[A-Za-z0-9-]{1,39}/[A-Za-z0-9._-]{1,100}/releases/download/[A-Za-z0-9._-]{1,100}/[A-Za-z0-9._-]{1,150}\.proxext\z~';

    /** @var Catalog|false|null false: there is none */
    private array|false|null $current = null;

    public static function enabled(): bool
    {
        return (bool) config('proxmotion.extension_catalog');
    }

    /** @return Catalog|null null when it is switched off or was never downloaded */
    public function current(): ?array
    {
        if (! self::enabled()) {
            return null;
        }
        if ($this->current === null) {
            $row = DB::table('extension_catalogs')->first();
            try {
                $this->current = $row?->content === null ? false : self::verified((string) $row->content, (string) $row->signature);
            } catch (InvalidExtension) {
                $this->current = false;
            }
        }

        return $this->current === false ? null : $this->current;
    }

    /** @return array{enabled: bool, checked_at: string|null, failed: bool} */
    public function state(): array
    {
        $row = DB::table('extension_catalogs')->first();

        return ['enabled' => self::enabled(), 'failed' => (bool) ($row->failed ?? false),
            'checked_at' => $row?->checked_at === null ? null : Carbon::parse((string) $row->checked_at)->toIso8601String()];
    }

    /**
     * Downloads the list. The one before stays when that fails, when the signature
     * does not fit, or when the answer is older: an old list could hide a revocation.
     */
    public function refresh(): bool
    {
        if (! self::enabled()) {
            return false;
        }
        $content = $signature = $new = null;
        $failed = true;
        try {
            $feed = app(ComponentFeed::class);
            $content = $feed->asset(self::URL, 1048576);
            if ($content === null) {
                $failed = $this->fresh()->current() !== null; // None was published yet.
            } else {
                $signature = (string) $feed->asset(self::URL.'.sig', 4096);
                $new = self::verified($content, $signature);
            }
        } catch (Throwable) {
            // Kept: the stored list and the time of this attempt.
        }

        // Compared and written by one at a time: of two downloads the older must not win.
        return Cache::lock('extension-catalog', 30)->block(10, function () use ($content, $signature, $new, $failed): bool {
            $values = ['checked_at' => now(), 'updated_at' => now()];
            if ($new !== null) {
                $stored = $this->fresh()->current();
                $same = DB::table('extension_catalogs')->value('content') === $content;
                $failed = $stored !== null && ! $same && strcmp($new['issued'], $stored['issued']) <= 0;
                $values = $failed ? $values : [...$values, 'content' => $content, 'signature' => $signature];
            }
            DB::table('extension_catalogs')->updateOrInsert(['id' => 1], [...$values, 'failed' => $failed]);
            $this->fresh();

            return ! $failed;
        });
    }

    /** Forgets what was read: another process may have stored a newer list. */
    public function fresh(): self
    {
        $this->current = null;

        return $this;
    }

    /** Why Proxmotion revoked a key or a package, or null. */
    public function revoked(string $publicKey, string $digest): ?string
    {
        $revoked = $this->current()['revoked'] ?? [];
        $reason = $revoked[$publicKey] ?? $revoked[$digest] ?? null;

        return $reason === null ? null : ($reason[app()->getLocale()] ?? $reason['en']);
    }

    /** Whether exactly this package was approved. A package without a signature ('') fits only a publisher without a key. */
    public function approves(string $publicKey, string $id, string $digest): bool
    {
        $listed = $this->current()['extensions'][$id] ?? null;

        return $listed !== null && hash_equals($listed['key'], $publicKey) && in_array($digest, array_column($listed['versions'], 'digest'), true);
    }

    /** The name Proxmotion verified for a key. */
    public function publisher(string $publicKey): ?string
    {
        return $publicKey === '' ? null : (array_search($publicKey, $this->current()['publishers'] ?? [], true) ?: null);
    }

    /** Whether a package uses the name of a verified publisher without having its key. */
    public function impersonates(string $name, string $publicKey): bool
    {
        $key = $this->current()['publishers'][$name] ?? null;

        return $key !== null && ! hash_equals($key, $publicKey);
    }

    /**
     * The newest version of a listed extension that this panel can run.
     *
     * @param  Listed  $listed
     * @return Release|null
     */
    public function newest(array $listed, ?string $panel = null): ?array
    {
        $fit = array_filter($listed['versions'], fn (array $release): bool => $this->revoked($listed['key'], $release['digest']) === null
            && ExtensionManifest::fits($release['panel'], $panel ?? (string) config('proxmotion.version')));
        usort($fit, fn (array $a, array $b): int => version_compare($b['version'], $a['version']));

        return $fit[0] ?? null;
    }

    /**
     * Downloads an approved package and hands its path to $work.
     *
     * @template T
     *
     * @param  Closure(string): T  $work
     * @return T
     *
     * @throws InvalidExtension
     */
    public function package(string $id, string $version, Closure $work): mixed
    {
        $release = array_find($this->current()['extensions'][$id]['versions'] ?? [], fn (array $release): bool => $release['version'] === $version);
        if ($release === null) {
            throw new InvalidExtension([__('The catalog no longer has this version. Reload the page.')]);
        }
        try {
            $content = app(ComponentFeed::class, ['seconds' => 60])->asset($release['url'], 8388608, 45);
        } catch (Throwable) {
            $content = null;
        }
        if ($content === null) {
            throw new InvalidExtension([__('The package could not be downloaded. Try again later.')]);
        }
        $path = tempnam(sys_get_temp_dir(), 'extension');
        if ($path === false) {
            throw new RuntimeException('Could not write the package.');
        }
        try {
            File::put($path, $content);
            if (! hash_equals($release['digest'], app(ExtensionPackages::class)->read($path)->digest)) {
                throw new InvalidExtension([__('The downloaded package is not the one the catalog approved.')]);
            }

            return $work($path);
        } finally {
            File::delete($path);
        }
    }

    /**
     * @return Catalog
     *
     * @throws InvalidExtension
     */
    private static function verified(string $content, string $signature): array
    {
        if (! Signature::verify($content, $signature, (string) config('proxmotion.extension_catalog_key'), self::NAMESPACE)) {
            throw new InvalidExtension(['The signature of the catalog does not fit.']);
        }

        return self::parse($content);
    }

    /**
     * Also what CI checks before the list is signed. Unknown keys are left alone, so
     * that a later list may say more; anything else that is wrong refuses all of it.
     *
     * @return Catalog
     *
     * @throws InvalidExtension
     */
    public static function parse(string $content): array
    {
        $data = json_decode($content, true, 12);
        $wrong = fn (string $where): InvalidExtension => new InvalidExtension(["The catalog is not valid: {$where}."]);
        if (! is_array($data) || ($data['format'] ?? null) !== 1 || preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', (string) (is_string($data['issued'] ?? null) ? $data['issued'] : '')) !== 1) {
            throw $wrong('format or issued');
        }
        $text = fn (mixed $value, string $pattern): bool => is_string($value) && preg_match($pattern, $value) === 1;
        $rows = fn (string $name): array => is_array($data[$name] ?? null) && array_is_list($data[$name]) && array_all($data[$name], fn (mixed $row): bool => is_array($row)) ? $data[$name] : throw $wrong($name);
        $isKey = fn (mixed $value): bool => is_string($value) && strlen((string) base64_decode($value, true)) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && base64_encode((string) base64_decode($value, true)) === $value;

        $publishers = [];
        foreach ($rows('publishers') as $row) {
            if (! $text($row['name'] ?? null, '/\A[a-z][a-z0-9-]{0,62}\z/') || (isset($row['key']) && (! $isKey($row['key']) || in_array($row['key'], $publishers, true))) || isset($publishers[$row['name']])) {
                throw $wrong('publishers');
            }
            // Without a key only the digests of the catalog speak for the packages (docs/adr/0109 §13).
            $publishers[$row['name']] = $row['key'] ?? '';
        }

        $extensions = [];
        foreach ($rows('extensions') as $row) {
            $id = $row['id'] ?? null;
            if (! $text($id, '/\A[a-z][a-z0-9-]{1,62}\z/') || isset($extensions[$id]) || ! $text($row['name'] ?? null, '/\A[^\x00-\x1F\x7F<>]{1,80}\z/u')
                || ! is_string($row['publisher'] ?? null) || ! isset($publishers[$row['publisher']]) || ! in_array($row['category'] ?? null, ExtensionManifest::CATEGORIES, true)
                || ! ExtensionManifest::texts($row['description'] ?? null, 500) || (isset($row['homepage']) && ! $text($row['homepage'], '~\Ahttps://[A-Za-z0-9.-]+(?:/[A-Za-z0-9._\~/%#-]*)?\z~'))
                || ! is_array($row['versions'] ?? null) || ! array_is_list($row['versions']) || $row['versions'] === []) {
                throw $wrong('extension '.(is_string($id) ? $id : '?'));
            }
            $versions = [];
            foreach ($row['versions'] as $release) {
                if (! is_array($release) || ! $text($release['version'] ?? null, '/\A\d{1,5}\.\d{1,5}\.\d{1,5}(?:-(?:beta|rc)\.\d{1,5})?\z/') || isset($versions[$release['version']])
                    || ! $text($release['digest'] ?? null, '/\A[a-f0-9]{64}\z/') || ! $text($release['url'] ?? null, self::PACKAGE_URL)
                    || (isset($release['panel']) && ! (is_string($release['panel']) && VersionRange::isValid($release['panel'])))
                    || (isset($release['notes']) && ! ExtensionManifest::texts($release['notes'], 4000))) {
                    throw $wrong("a version of {$id}");
                }
                $versions[$release['version']] = ['version' => $release['version'], 'digest' => $release['digest'], 'url' => $release['url'],
                    'panel' => $release['panel'] ?? null, 'notes' => $release['notes'] ?? []];
            }
            $extensions[$id] = ['id' => $id, 'name' => $row['name'], 'publisher' => $row['publisher'], 'key' => $publishers[$row['publisher']], 'category' => $row['category'],
                'description' => $row['description'], 'homepage' => $row['homepage'] ?? null, 'versions' => array_values($versions)];
        }

        $revoked = [];
        foreach ($rows('revoked') as $row) {
            $what = $row['key'] ?? $row['digest'] ?? null;
            if (isset($row['key'], $row['digest']) || ! (isset($row['key']) ? $isKey($what) : $text($what, '/\A[a-f0-9]{64}\z/')) || ! ExtensionManifest::texts($row['reason'] ?? null, 500)) {
                throw $wrong('revoked');
            }
            $revoked[$what] = $row['reason'];
        }

        return ['issued' => $data['issued'], 'publishers' => $publishers, 'extensions' => $extensions, 'revoked' => $revoked];
    }
}
