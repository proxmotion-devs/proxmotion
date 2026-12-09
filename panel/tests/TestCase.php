<?php

namespace Tests;

use App\Domain\Apps\AppPackages;
use App\Domain\Apps\PackageRefused;
use App\Domain\Apps\RecipeInvalid;
use App\Domain\Apps\RecipeLoader;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /** The recipes syncRecipes() installs; the fixtures unless a test points elsewhere. */
    protected ?string $recipesDirectory = null;

    /**
     * Refuse to run against anything but the in-memory SQLite database of
     * phpunit.xml: RefreshDatabase drops every table of the database it gets,
     * and a cached configuration (php artisan config:cache) ignores the
     * variables phpunit.xml sets, which would point the tests at the real one.
     */
    public function createApplication()
    {
        $app = parent::createApplication();
        $config = $app->make('config');
        $connection = $config->get('database.default');

        if ($connection !== 'sqlite' || $config->get("database.connections.{$connection}.database") !== ':memory:') {
            throw new \RuntimeException('The tests must use the in-memory SQLite database of phpunit.xml, not ['.$connection.']: they would drop its tables. Run php artisan config:clear if the configuration is cached.');
        }

        return $app;
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    /**
     * Install every recipe of the recipes directory (tests/Fixtures/recipes by default) as a package, as an
     * administrator does with their .proxapp files (docs/adr/0042). Returns the slugs created, updated, held or refused.
     *
     * @return array{created: list<string>, updated: list<string>, held: list<string>, skipped: list<string>}
     */
    protected function syncRecipes(): array
    {
        $loader = new RecipeLoader($this->recipesDirectory ?? base_path('tests/Fixtures/recipes'));
        $packages = app(AppPackages::class);
        $result = ['created' => [], 'updated' => [], 'held' => [], 'skipped' => []];

        foreach ($loader->slugs() as $slug) {
            try {
                ['recipe' => $recipe, 'files' => $files] = $loader->load($slug);
                $outcome = $packages->install(['slug' => $slug, 'definition' => $recipe->definition, 'files' => $files], null, null);
            } catch (RecipeInvalid|PackageRefused) {
                $result['skipped'][] = $slug;

                continue;
            }

            if ($outcome !== null) {
                $result[$outcome][] = $slug;
            }
        }

        return $result;
    }

    /**
     * An anti-spoofing IP set without the link-local address of the server's
     * MAC, which NetworkConfig::antiSpoofingAddresses() adds to its addresses.
     *
     * @param  list<string>|null  $entries
     * @return list<string>
     */
    protected static function withoutLinkLocal(?array $entries): array
    {
        return array_values(array_filter($entries ?? [], fn (string $entry): bool => ! str_starts_with(strtolower($entry), 'fe80:')));
    }
}
