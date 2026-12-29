<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Models\Extension;
use App\Models\ExtensionPublisher;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * Whose extensions run here (docs/adr/0109 §10): approved packages of the
 * catalog, and packages of the publishers an Owner trusts.
 */
final class Publishers
{
    /** Exactly this package is in the catalog. */
    public const string APPROVED = 'approved';

    /** An Owner trusts the publisher. */
    public const string TRUSTED = 'trusted';

    /** Proxmotion verified whose key it is, but did not look at this package. */
    public const string VERIFIED = 'verified';

    public const string UNKNOWN = 'unknown';

    /** An Owner no longer trusts the publisher. */
    public const string WITHDRAWN = 'withdrawn';

    public const string REVOKED = 'revoked';

    /** @var Collection<string, ExtensionPublisher>|null for the extensions of one page */
    private ?Collection $known = null;

    public function __construct(private readonly ExtensionCatalog $catalog) {}

    public function trust(string $publicKey, string $id, string $digest): string
    {
        $this->known ??= ExtensionPublisher::query()->get()->keyBy('public_key');
        $known = $this->known->get($publicKey);

        return match (true) {
            $this->catalog->revoked($publicKey, $digest) !== null => self::REVOKED,
            $known?->withdrawn_at !== null => self::WITHDRAWN,
            $this->catalog->approves($publicKey, $id, $digest) => self::APPROVED,
            $known?->trusted_at !== null => self::TRUSTED,
            $this->catalog->publisher($publicKey) !== null => self::VERIFIED,
            default => self::UNKNOWN,
        };
    }

    /**
     * Why an extension must not run, or null. Always asks the database: a long run
     * of readings has to notice a new catalog and an Owner's decision.
     *
     * @return array{key: string, params: array<string, string>}|null
     */
    public function refusal(string $publicKey, string $digest): ?array
    {
        $reason = $this->catalog->fresh()->revoked($publicKey, $digest);
        if ($reason !== null) {
            return ['key' => 'Proxmotion revoked it: :reason', 'params' => ['reason' => $reason]];
        }

        return ExtensionPublisher::query()->where('public_key', $publicKey)->whereNotNull('withdrawn_at')->exists()
            ? ['key' => 'An Owner no longer trusts its publisher.', 'params' => []] : null;
    }

    /** Remembers the publisher of an installed package. $owner: the Owner who accepted the key. */
    public function record(string $name, string $publicKey, ?User $owner): void
    {
        $publisher = ExtensionPublisher::query()->where('public_key', $publicKey)->first()
            ?? (new ExtensionPublisher)->forceFill(['name' => $name, 'public_key' => $publicKey]);
        if ($owner !== null && $publisher->trusted_at === null) {
            $publisher->forceFill(['trusted_at' => now(), 'trusted_by' => $owner->id]);
        }
        $publisher->save();
        $this->known = null;
    }

    /** Giving trust back restores what was before: a publisher known only from approved packages gets no more than that. */
    public function change(ExtensionPublisher $publisher, bool $trusted): void
    {
        $publisher->forceFill(['withdrawn_at' => $trusted ? null : now()])->save();
        $this->known = null;
    }

    /** @return list<array<string, mixed>> */
    public function listing(): array
    {
        $extensions = Extension::query()->installed()->orderBy('name')->get(['name', 'public_key'])->groupBy('public_key');

        return array_values(ExtensionPublisher::query()->with('truster:id,name')->orderBy('name')->orderBy('id')->get()
            ->map(fn (ExtensionPublisher $publisher): array => [
                'id' => $publisher->id, 'name' => $publisher->name, 'fingerprint' => hash('sha256', (string) base64_decode($publisher->public_key, true)),
                'verified' => $this->catalog->publisher($publisher->public_key) !== null,
                'trust' => match (true) {
                    $this->catalog->revoked($publisher->public_key, '') !== null => self::REVOKED,
                    $publisher->withdrawn_at !== null => self::WITHDRAWN,
                    $publisher->trusted_at !== null => self::TRUSTED,
                    default => self::APPROVED,
                },
                'trusted_at' => $publisher->trusted_at?->toIso8601String(), 'trusted_by' => $publisher->truster?->name,
                'extensions' => array_values(($extensions[$publisher->public_key] ?? collect())->pluck('name')->all()),
            ])->all());
    }
}
