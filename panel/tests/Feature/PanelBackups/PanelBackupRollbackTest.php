<?php

declare(strict_types=1);

namespace Tests\Feature\PanelBackups;

use App\Domain\PanelBackups\BackupKeys;
use App\Domain\PanelBackups\PanelArchive;
use App\Domain\PanelBackups\PanelBackupFailed;
use App\Domain\PanelBackups\PanelBackups;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\PanelBackup;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * A restore onto a database a newer release migrated, as after a rollback
 * to the release a pre-update backup was taken with (docs/adr/0070 §1): the
 * schema is rebuilt by this code's migrations before the rows go back. Not
 * in a transaction, since wiping SQLite vacuums it.
 */
class PanelBackupRollbackTest extends TestCase
{
    use DatabaseMigrations;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/pmx-backups-'.Str::random(8);
        config([
            'proxmotion.panel_backups.key' => BackupKeys::generate(),
            'proxmotion.panel_backups.directory' => $this->directory,
            'app.maintenance.driver' => 'cache',
            'app.maintenance.store' => 'array',
        ]);
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_a_newer_schema_is_rebuilt_before_the_rows_are_restored(): void
    {
        Location::factory()->create(['name' => 'Before the upgrade']);
        $backup = app(PanelBackups::class)->create('pre_update');

        // What the newer release changed.
        Schema::create('from_a_newer_release', fn ($table) => $table->id());
        DB::table('migrations')->insert(['migration' => '2099_01_01_000000_create_from_a_newer_release', 'batch' => 99]);
        Location::factory()->create(['name' => 'After the upgrade']);

        // As in production, where Laravel refuses db:wipe.
        DB::prohibitDestructiveCommands();

        try {
            app(PanelBackups::class)->restore((string) $backup->path(), safetyBackup: false);
        } finally {
            DB::prohibitDestructiveCommands(false);
        }

        $this->assertFalse(Schema::hasTable('from_a_newer_release'));
        $this->assertFalse(DB::table('migrations')->where('migration', '2099_01_01_000000_create_from_a_newer_release')->exists());
        $this->assertSame(['Before the upgrade'], DB::table('locations')->pluck('name')->all());
        $this->assertTrue(PanelBackup::query()->whereKey($backup->id)->exists(), 'The backup history survives the restore.');
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_a_pre_update_backup_holds_no_files_the_previous_release_does_not_know(): void
    {
        // Left on the disk by a rollback to a release without icons.
        Storage::disk('local')->put('os-icons/left.svg', '<svg/>');
        Storage::disk('local')->put('branding/logo.png', 'logo');
        $entries = fn (PanelBackup $backup): array => app(PanelArchive::class)->open(
            (string) $backup->path(),
            fn (array $manifest): array => array_values(array_filter(array_keys($manifest['entries']), fn (string $entry): bool => str_starts_with($entry, 'files/'))),
        );

        $this->assertSame(['files/branding/logo.png', 'files/os-icons/left.svg'], $entries(app(PanelBackups::class)->create('manual')));

        // The database before the upgrade.
        Schema::table('os_templates', fn (Blueprint $table) => $table->renameColumn('icon_source', 'not_there_yet'));

        $preUpdate = app(PanelBackups::class)->create('pre_update');
        // The migrations are rolled back after the test.
        Schema::table('os_templates', fn (Blueprint $table) => $table->renameColumn('not_there_yet', 'icon_source'));

        $this->assertSame(['files/branding/logo.png'], $entries($preUpdate));
    }

    public function test_a_table_no_migration_knows_does_not_stop_a_restore(): void
    {
        Location::factory()->create(['name' => 'Before the upgrade']);
        // Half of a migration that was cut off, or somebody else's table.
        Schema::create('not_the_panels', fn ($table) => $table->id());
        DB::table('not_the_panels')->insert(['id' => 1]);
        $backup = app(PanelBackups::class)->create('manual');
        $this->assertTrue(app(PanelBackups::class)->testRestore($backup));
        DB::table('migrations')->insert(['migration' => '2099_01_01_000000_from_a_newer_release', 'batch' => 99]);

        $steps = [];
        app(PanelBackups::class)->restore((string) $backup->path(), safetyBackup: false, progress: function (string $step) use (&$steps): void {
            $steps[] = $step;
        });

        $this->assertContains('Leaving out tables this version does not have: not_the_panels', $steps);
        $this->assertSame(['Before the upgrade'], DB::table('locations')->pluck('name')->all());
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertSame('not_the_panels', AuditLog::query()->where('action', 'panel.backup_restored')->sole()->properties['tables_left_out'] ?? null);
    }

    public function test_a_lost_table_of_the_panel_is_rebuilt_and_restored(): void
    {
        Location::factory()->create(['name' => 'Before the loss']);
        $backup = app(PanelBackups::class)->create('manual');
        Schema::disableForeignKeyConstraints();
        Schema::drop('locations');
        Schema::enableForeignKeyConstraints();

        app(PanelBackups::class)->restore((string) $backup->path(), safetyBackup: false);

        $this->assertSame(['Before the loss'], DB::table('locations')->pluck('name')->all());
        $this->assertNull(AuditLog::query()->where('action', 'panel.backup_restored')->sole()->properties['tables_left_out'] ?? null);
    }

    public function test_kept_rows_of_a_newer_schema_fit_the_rebuilt_tables(): void
    {
        $backup = app(PanelBackups::class)->create('pre_update');
        Schema::table('panel_backups', fn ($table) => $table->string('from_a_newer_release')->default('x'));
        DB::table('migrations')->insert(['migration' => '2099_01_01_000000_extend_panel_backups', 'batch' => 99]);

        app(PanelBackups::class)->restore((string) $backup->path(), safetyBackup: false);

        $this->assertFalse(Schema::hasColumn('panel_backups', 'from_a_newer_release'));
        $this->assertTrue(PanelBackup::query()->whereKey($backup->id)->exists());
    }

    public function test_a_restore_stopped_after_the_tables_were_dropped_is_finished_by_the_next_run(): void
    {
        Location::factory()->create(['name' => 'Before the upgrade']);
        $backup = app(PanelBackups::class)->create('pre_update');
        $path = (string) $backup->path();
        DB::table('migrations')->insert(['migration' => '2099_01_01_000000_from_a_newer_release', 'batch' => 99]);

        // Stops right after the drop, like a host that restarts there.
        Event::listen(MigrationsStarted::class, function (): void {
            throw new RuntimeException('stopped');
        });

        try {
            app(PanelBackups::class)->restore($path);
            $this->fail('The restore did not stop.');
        } catch (PanelBackupFailed) {
        }

        $this->assertFalse(Schema::hasTable('panel_backups'));
        Event::forget(MigrationsStarted::class);

        app(PanelBackups::class)->restore($path);

        $this->assertSame(['Before the upgrade'], DB::table('locations')->pluck('name')->all());
        $this->assertTrue(PanelBackup::query()->where('uuid', $backup->uuid)->exists());
        $this->assertTrue(PanelBackup::query()->where('kind', 'pre_restore')->exists(), 'The safety backup stays listed.');
        $this->assertFileDoesNotExist($this->directory.'/kept-rows.json');
    }
}
