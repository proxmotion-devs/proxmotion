<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FrameworkMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{string, bool}> */
    public static function modes(): array
    {
        return [['file', false], ['file', true], ['cache', false], ['cache', true]];
    }

    #[DataProvider('modes')]
    public function test_down_answers_before_authentication_and_keeps_the_browser_page(string $driver, bool $render): void
    {
        $storage = storage_path('framework/testing/maintenance-'.uniqid());
        File::ensureDirectoryExists($storage.'/framework');
        $this->app->useStoragePath($storage);
        config(['app.maintenance.driver' => $driver, 'app.maintenance.store' => 'array']);
        view()->addLocation($storage);
        File::put($storage.'/offline.php', '<p>Offline for upgrades</p>');

        try {
            $this->artisan('down', $render ? ['--render' => 'offline', '--retry' => 45] : [])->assertSuccessful();

            foreach ([$this->get('/api/v1/status'), $this->postJson('/api/v1/servers')] as $response) {
                $response->assertServiceUnavailable()->assertHeader('Retry-After', $render ? '45' : '60')
                    ->assertExactJson([
                        'error' => 'maintenance',
                        'message' => 'Maintenance is in progress. Please try again later.',
                        'maintenance' => ['message' => null, 'until' => null],
                    ]);
            }

            $page = $this->get('/login')->assertServiceUnavailable()->assertDontSee('"error":"maintenance"', false);
            if ($render) {
                $page->assertSee('Offline for upgrades');
            }
        } finally {
            $this->artisan('up')->assertSuccessful();
            File::deleteDirectory($storage);
        }
    }
}
