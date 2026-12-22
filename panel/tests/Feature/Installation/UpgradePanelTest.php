<?php

namespace Tests\Feature\Installation;

use App\Console\Commands\UpgradePanel;
use App\Domain\Installation\PanelUpdates;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\Concerns\ReplacesArtisanCommands;
use Tests\TestCase;

/**
 * proxmotion:upgrade (docs/adr/0052 §4): maintenance mode around the
 * migrations, workers told to restart before the panel opens again.
 */
class UpgradePanelTest extends TestCase
{
    use RefreshDatabase, ReplacesArtisanCommands;

    private ?string $migrations = null;

    private ?string $cachedConfig = null;

    protected function setUp(): void
    {
        parent::setUp();

        // The cache driver keeps the maintenance state in the test's array
        // store instead of storage/framework/down.
        config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        if ($this->migrations !== null) {
            File::deleteDirectory($this->migrations);
        }

        if ($this->cachedConfig !== null) {
            File::delete(base_path($this->cachedConfig));
            unset($_SERVER['APP_CONFIG_CACHE'], $_ENV['APP_CONFIG_CACHE']);
        }

        // A failed upgrade leaves its maintenance marker behind.
        File::delete([UpgradePanel::upgradeMarker(storage_path()), storage_path('framework/proxmotion-prepare.lock')]);

        parent::tearDown();
    }

    private function migrationsRan(): \Closure
    {
        $ran = false;
        Event::listen([MigrationsStarted::class, NoPendingMigrations::class], function () use (&$ran) {
            $ran = true;
        });

        return function () use (&$ran) {
            return $ran;
        };
    }

    public function test_a_failed_switch_to_maintenance_mode_changes_nothing()
    {
        $this->replaceCommand('down {--retry=}', fn () => 1);
        $migrationsRan = $this->migrationsRan();

        $this->artisan('proxmotion:upgrade')
            ->expectsOutputToContain('could not go into maintenance mode')
            ->assertFailed();

        $this->assertFalse($migrationsRan());
        $this->assertNull(Cache::get('illuminate:queue:restart'));
    }

    public function test_in_production_the_caches_are_built_before_the_panel_opens()
    {
        $this->app->detectEnvironment(fn () => 'production');
        $downWhileCaching = null;
        $this->replaceCommand('optimize', function () use (&$downWhileCaching) {
            $downWhileCaching = app()->isDownForMaintenance();

            return 0;
        });

        $this->artisan('proxmotion:upgrade')->assertSuccessful();

        $this->assertTrue($downWhileCaching);
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_a_failing_cache_build_leaves_the_panel_in_maintenance_mode()
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->replaceCommand('optimize', fn () => throw new LogicException('Your configuration files are not serializable.'));

        $this->artisan('proxmotion:upgrade')
            ->expectsOutputToContain('not serializable')
            ->expectsOutputToContain('stays in maintenance mode')
            ->assertFailed();

        $this->assertTrue(app()->isDownForMaintenance());
        $this->assertNull(Cache::get('illuminate:queue:restart'));
    }

    public function test_the_native_updater_can_keep_the_panel_down_after_migrations()
    {
        $migrationsRan = $this->migrationsRan();

        $this->artisan('proxmotion:upgrade', ['--keep-down' => true])->assertSuccessful();

        $this->assertTrue($migrationsRan());
        $this->assertTrue(app()->isDownForMaintenance());
        $this->assertFileExists(UpgradePanel::upgradeMarker(storage_path()));
        $this->assertNotNull(Cache::get('illuminate:queue:restart'));
    }

    public function test_a_run_after_a_failed_upgrade_opens_the_panel_again()
    {
        $this->replaceCommand('queue:restart', fn () => 1);
        $this->artisan('proxmotion:upgrade')->assertFailed();
        $this->assertTrue(app()->isDownForMaintenance());

        try {
            $this->replaceCommand('queue:restart', fn () => 0);
            $this->artisan('proxmotion:upgrade', ['--when-needed' => true])->assertSuccessful();

            $this->assertFalse(app()->isDownForMaintenance());
            $this->assertFileDoesNotExist(storage_path('framework/proxmotion-upgrade.down'));
        } finally {
            File::delete(storage_path('framework/proxmotion-upgrade.down'));
        }
    }

    public function test_a_maintenance_mode_set_after_a_failed_upgrade_was_opened_stays()
    {
        $this->replaceCommand('queue:restart', fn () => 1);
        $this->artisan('proxmotion:upgrade')->assertFailed();
        $this->artisan('up')->assertSuccessful();
        $this->artisan('down')->assertSuccessful();

        $this->replaceCommand('queue:restart', fn () => 0);
        $this->artisan('proxmotion:upgrade')->assertSuccessful();

        $this->assertTrue(app()->isDownForMaintenance());
    }

    public function test_a_failed_restart_signal_leaves_the_panel_in_maintenance_mode()
    {
        $this->replaceCommand('queue:restart', fn () => 1);

        $this->artisan('proxmotion:upgrade')
            ->expectsOutputToContain('queue:restart failed')
            ->assertFailed();

        $this->assertTrue(app()->isDownForMaintenance());
    }

    public function test_a_cached_configuration_is_removed_and_the_upgrade_runs_again_in_a_fresh_process()
    {
        $this->cachedConfig = 'storage/framework/testing-config-'.uniqid().'.php';
        file_put_contents(base_path($this->cachedConfig), '<?php return [];');
        $_SERVER['APP_CONFIG_CACHE'] = $_ENV['APP_CONFIG_CACHE'] = $this->cachedConfig;
        // As if this process had loaded its configuration from that file.
        $this->app->instance('config_loaded_from_cache', true);
        Process::fake();
        $migrationsRan = $this->migrationsRan();

        $this->artisan('proxmotion:upgrade', ['--keep-down' => true])->assertSuccessful();

        $this->assertFileDoesNotExist(base_path($this->cachedConfig));
        Process::assertRan(fn ($process) => in_array('proxmotion:upgrade', (array) $process->command, true)
            && in_array('--keep-down', (array) $process->command, true)
            && in_array('--no-interaction', (array) $process->command, true) === false);
        $this->assertFalse($migrationsRan());
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_the_panel_is_closed_while_migrating_and_reopened_after_the_restart_signals()
    {
        $downWhileMigrating = null;
        Event::listen([MigrationsStarted::class, NoPendingMigrations::class], function () use (&$downWhileMigrating) {
            $downWhileMigrating = app()->isDownForMaintenance();
        });

        $this->artisan('proxmotion:upgrade')
            ->expectsOutputToContain('Proxmotion is upgraded to '.config('proxmotion.version').'.')
            ->assertSuccessful();

        $this->assertTrue($downWhileMigrating);
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertNotNull(Cache::get('illuminate:queue:restart'));
        $this->assertNotNull(Cache::get('laravel:reverb:restart'));
    }

    public function test_when_needed_leaves_the_panel_open_without_pending_migrations()
    {
        $migrating = false;
        Event::listen([MigrationsStarted::class, NoPendingMigrations::class], function () use (&$migrating) {
            $migrating = true;
        });

        // The Docker images' migrate role, run on every `docker compose up` (docs/adr/0054).
        $this->artisan('proxmotion:upgrade', ['--when-needed' => true])
            ->expectsOutputToContain('No migrations are pending: the panel stays open.')
            ->assertSuccessful();

        $this->assertFalse($migrating);
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertNull(Cache::get('illuminate:queue:restart'));
    }

    public function test_jumping_releases_runs_every_pending_migration_in_order_once(): void
    {
        config(['proxmotion.version' => '1.0.5']);
        app(PanelUpdates::class)->recordInstalledVersion();
        config(['proxmotion.version' => '1.0.9']);
        $this->migrations = storage_path('framework/testing/jump-migrations');
        File::ensureDirectoryExists($this->migrations);
        foreach ([9, 7, 6, 8] as $patch) {
            File::put($this->migrations."/2099_01_01_00000{$patch}_patch.php", '<?php return new class extends Illuminate\Database\Migrations\Migration { public function up(): void { file_put_contents(__DIR__."/order", "'.$patch.'", FILE_APPEND); } };');
        }
        $this->app->make('migrator')->path($this->migrations);

        $this->artisan('proxmotion:upgrade')->assertSuccessful();
        $this->artisan('proxmotion:upgrade', ['--when-needed' => true])->assertSuccessful();
        $this->assertSame('6789', File::get($this->migrations.'/order'));
        $this->assertDatabaseHas('panel_upgrades', ['from_version' => '1.0.5', 'to_version' => '1.0.9', 'migrations' => 4, 'status' => 'succeeded']);
    }

    public function test_when_needed_upgrades_with_pending_migrations()
    {
        $directory = storage_path('framework/testing/pending-migrations');
        File::ensureDirectoryExists($directory);
        File::put($directory.'/2099_01_01_000000_pending_test_migration.php', '<?php return new class extends Illuminate\Database\Migrations\Migration { public function up(): void {} };');
        $this->app->make('migrator')->path($directory);

        try {
            $downWhileMigrating = null;
            Event::listen(MigrationsStarted::class, function () use (&$downWhileMigrating) {
                $downWhileMigrating = app()->isDownForMaintenance();
            });

            $this->artisan('proxmotion:upgrade', ['--when-needed' => true])
                ->expectsOutputToContain('Proxmotion is upgraded to')
                ->assertSuccessful();

            $this->assertTrue($downWhileMigrating);
            $this->assertFalse(app()->isDownForMaintenance());
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_a_killed_run_is_not_waited_for()
    {
        Sleep::fake();
        $this->assertTrue(Cache::lock('proxmotion:prepare', 3600, 'killed-run')->get());
        File::put(storage_path('framework/proxmotion-prepare.lock'), 'killed-run');

        $this->artisan('proxmotion:upgrade')->expectsOutputToContain('was interrupted')->assertSuccessful();

        Sleep::assertNeverSlept();
        $this->assertTrue(Cache::lock('proxmotion:prepare', 1)->get());
    }

    public function test_a_run_in_progress_is_waited_for()
    {
        Sleep::fake();
        $this->assertTrue(Cache::lock('proxmotion:prepare', 3600, 'live-run')->get());
        $file = fopen(storage_path('framework/proxmotion-prepare.lock'), 'c+');
        fwrite($file, 'live-run');
        fflush($file);
        flock($file, LOCK_EX);
        $migrationsRan = $this->migrationsRan();

        $this->artisan('proxmotion:upgrade')
            ->expectsOutputToContain('waiting up to 15 minutes')
            ->expectsOutputToContain('is still running')
            ->assertFailed();

        fclose($file);
        $this->assertFalse($migrationsRan());
    }

    public function test_a_maintenance_mode_set_before_the_upgrade_stays()
    {
        $this->artisan('down')->assertSuccessful();

        $this->artisan('proxmotion:upgrade')->assertSuccessful();

        $this->assertTrue(app()->isDownForMaintenance());
    }

    public function test_a_failed_migration_leaves_the_panel_in_maintenance_mode()
    {
        $this->migrations = sys_get_temp_dir().'/proxmotion-upgrade-'.uniqid();
        File::ensureDirectoryExists($this->migrations);
        file_put_contents($this->migrations.'/2099_01_01_000000_fails.php', <<<'PHP'
            <?php

            use Illuminate\Database\Migrations\Migration;

            return new class extends Migration
            {
                public function up(): void
                {
                    throw new RuntimeException('The migration failed.');
                }
            };
            PHP);
        $this->app->make('migrator')->path($this->migrations);

        $this->artisan('proxmotion:upgrade')
            ->expectsOutputToContain('stays in maintenance mode')
            ->assertFailed();

        $this->assertTrue(app()->isDownForMaintenance());
        $this->assertNull(Cache::get('illuminate:queue:restart'));

        // Nobody can open Updates now: the page itself says that the upgrade failed.
        $page = fn (bool $stopped) => $this->get('/login')->assertServiceUnavailable()
            ->assertInertia(fn (Assert $page) => $page->component('errors/Show')->where('stopped', $stopped));
        $page(true);

        // An administrator's own maintenance mode later on is not a failed upgrade.
        $this->artisan('up');
        $this->artisan('down');
        $page(false);
    }

    public function test_missing_requirements_stop_the_upgrade_before_maintenance()
    {
        config(['app.key' => '']);

        $this->artisan('proxmotion:upgrade')->assertFailed();

        $this->assertFalse(app()->isDownForMaintenance());
    }
}
