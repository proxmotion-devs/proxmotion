<?php

declare(strict_types=1);

namespace Tests\Feature\PanelBackups;

use App\Domain\PanelBackups\BackupKeys;
use App\Domain\PanelBackups\PanelBackups;
use App\Models\Location;
use App\Models\PanelBackup;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
}
