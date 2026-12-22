<?php

declare(strict_types=1);

namespace Tests\Feature;

use Closure;
use ErrorException;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FrameworkMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_retry_date_becomes_the_seconds_left(): void
    {
        $this->freezeSecond();
        foreach ([now()->addMinutes(10)->toRfc7231String() => '600', 'soon' => '60', 90 => '90'] as $retry => $seconds) {
            $this->maintenance(fn (): array => ['retry' => $retry]);
            $this->get('/api/v1/status')->assertServiceUnavailable()->assertHeader('Retry-After', $seconds);
        }
    }

    public function test_a_panel_that_opens_during_the_check_answers_the_request(): void
    {
        $this->maintenance(fn () => throw new ErrorException('file_get_contents(): No such file'), [true, false]);
        $this->get('/api/v1/status')->assertUnauthorized();
    }

    /** @param list<bool> $active */
    private function maintenance(Closure $data, array $active = [true]): void
    {
        $this->app->instance(MaintenanceMode::class, new class($data, $active) implements MaintenanceMode
        {
            /** @param list<bool> $active */
            public function __construct(private Closure $data, private array $active) {}

            public function activate(array $payload): void {}

            public function deactivate(): void {}

            public function active(): bool
            {
                return count($this->active) > 1 ? array_shift($this->active) : $this->active[0];
            }

            public function data(): array
            {
                return ($this->data)();
            }
        });
    }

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
