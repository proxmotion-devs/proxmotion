<?php

declare(strict_types=1);

namespace Tests\Feature\PanelBackups;

use App\Console\Commands\UpgradePanel;
use App\Domain\Installation\PanelUpdates;
use App\Domain\Installation\UpgradeHistory;
use App\Domain\PanelBackups\BackupCipher;
use App\Domain\PanelBackups\BackupKeys;
use App\Domain\PanelBackups\DatabaseDump;
use App\Domain\PanelBackups\InterruptedWork;
use App\Domain\PanelBackups\PanelBackupFailed;
use App\Domain\PanelBackups\PanelBackups;
use App\Domain\PanelBackups\PanelBackupStore;
use App\Domain\Settings\PanelSettings;
use App\Enums\BulkItemStatus;
use App\Enums\BulkOperationKind;
use App\Enums\BulkOperationStatus;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\AuditLog;
use App\Models\BulkOperation;
use App\Models\Location;
use App\Models\PanelBackup;
use App\Models\PanelUpgrade;
use App\Models\ProvisioningBatch;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\ReplacesArtisanCommands;
use Tests\TestCase;

/**
 * Backups of the panel itself (docs/adr/0068): the archive format, taking,
 * verifying, test restores, restores, retention, schedules and remote copies.
 */
class PanelBackupsTest extends TestCase
{
    use RefreshDatabase, ReplacesArtisanCommands;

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

        File::delete([UpgradePanel::upgradeMarker(storage_path()), storage_path('framework/proxmotion-prepare.lock')]);

        parent::tearDown();
    }

    private function backups(): PanelBackups
    {
        return app(PanelBackups::class);
    }

    private function tempFile(string $content = ''): string
    {
        File::ensureDirectoryExists($this->directory);
        $path = $this->directory.'/'.Str::random(8);
        file_put_contents($path, $content);

        return $path;
    }

    public function test_the_cipher_round_trips_several_chunks_and_an_empty_file(): void
    {
        $cipher = new BackupCipher(random_bytes(32));

        foreach ([random_bytes(2_500_000), ''] as $plain) {
            $source = $this->tempFile($plain);
            $sealed = $source.'.enc';
            $opened = $source.'.dec';
            $sha = $cipher->encrypt($source, $sealed);

            $this->assertSame(hash_file('sha256', $sealed), $sha);
            $this->assertStringStartsWith(BackupCipher::MAGIC, (string) file_get_contents($sealed));
            $cipher->decrypt($sealed, $opened);
            $this->assertSame($plain, file_get_contents($opened));
        }
    }

    public function test_the_cipher_refuses_altered_truncated_and_foreign_archives(): void
    {
        $key = random_bytes(32);
        $cipher = new BackupCipher($key);
        $source = $this->tempFile(random_bytes(2_200_000));
        $sealed = $source.'.enc';
        $cipher->encrypt($source, $sealed);
        $bytes = (string) file_get_contents($sealed);

        $altered = $bytes;
        $altered[100] = chr(ord($altered[100]) ^ 1);
        // Cut after the first chunk: what remains decrypts but is not final.
        $truncated = substr($bytes, 0, 24 + 5 + 1048576 + 16);
        $cases = [
            'altered' => [$altered, $cipher],
            'truncated' => [$truncated, $cipher],
            'other key' => [$bytes, new BackupCipher(random_bytes(32))],
            'trailing data' => [$bytes.'x', $cipher],
        ];

        foreach ($cases as $name => [$content, $using]) {
            $file = $this->tempFile($content);

            try {
                $using->decrypt($file, $file.'.out');
                $this->fail("The {$name} archive was accepted.");
            } catch (PanelBackupFailed) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_backup_holds_the_database_and_branding_and_verifies(): void
    {
        Location::factory()->create(['name' => 'Backup test location']);
        Storage::disk('local')->put('branding/logo.png', 'logo-bytes');
        $user = User::factory()->create();

        $backup = $this->backups()->create('manual', $user);

        $this->assertSame('succeeded', $backup->status, json_encode($backup->error) ?: '');
        $this->assertTrue($backup->hasFile());
        $this->assertSame($user->id, $backup->user_id);
        $this->assertSame(1, $backup->summary['tables']['locations'] ?? null);
        $this->assertSame(1, $backup->summary['files'] ?? null);
        $this->assertArrayNotHasKey('panel_backups', $backup->summary['tables'] ?? []);
        $this->assertArrayNotHasKey('migrations', $backup->summary['tables'] ?? []);
        $this->assertSame(hash_file('sha256', (string) $backup->path()), $backup->sha256);
        $this->assertSame('0600', substr(sprintf('%o', fileperms((string) $backup->path())), -4));
        $this->assertStringNotContainsString('Backup test location', (string) file_get_contents((string) $backup->path()));

        $this->assertTrue($this->backups()->verify($backup));
        $this->assertTrue($backup->fresh()?->verify_ok);

        $preview = $this->backups()->inspect((string) $backup->path());
        $this->assertTrue($preview['compatible']);
        $this->assertTrue($preview['app_key_matches']);
        $this->assertSame($backup->summary['rows'], $preview['rows']);
    }

    public function test_a_damaged_archive_fails_verification(): void
    {
        $backup = $this->backups()->create();
        $path = (string) $backup->path();
        $bytes = (string) file_get_contents($path);
        $bytes[strlen($bytes) - 20] = chr(ord($bytes[strlen($bytes) - 20]) ^ 1);
        file_put_contents($path, $bytes);

        $this->assertFalse($this->backups()->verify($backup));
        $this->assertFalse($backup->fresh()?->verify_ok);
        $this->assertNotNull($backup->fresh()?->verify_error);
    }

    public function test_without_a_backup_key_the_attempt_is_recorded_as_failed(): void
    {
        config(['proxmotion.panel_backups.key' => null]);

        $backup = $this->backups()->create();

        $this->assertSame('failed', $backup->status);
        $this->assertStringContainsString('PROXMOTION_BACKUP_KEY', $backup->error['key'] ?? '');
        $this->assertNull($backup->file);
    }

    public function test_a_restore_test_rebuilds_every_row_in_a_separate_database(): void
    {
        Location::factory()->count(3)->create();
        $backup = $this->backups()->create();
        $before = DB::table('locations')->count();

        $this->assertTrue($this->backups()->testRestore($backup), json_encode($backup->fresh()?->restore_test_error) ?: '');

        $this->assertTrue($backup->fresh()?->restore_test_ok);
        $this->assertSame($before, DB::table('locations')->count());
        $this->assertSame([], glob($this->directory.'/.restore-test-*') ?: []);
    }

    public function test_columns_the_database_works_out_itself_do_not_stop_a_restore(): void
    {
        Server::factory()->create(['external_id' => 'service-1', 'vmid' => 4101]);
        $backup = $this->backups()->create();

        $this->assertTrue($this->backups()->testRestore($backup), json_encode($backup->fresh()?->restore_test_error) ?: '');
    }

    public function test_archives_that_still_hold_the_generated_columns_can_be_restored(): void
    {
        $server = Server::factory()->create(['external_id' => 'service-1', 'vmid' => 4101]);
        $row = (array) DB::table('servers')->where('id', $server->id)->first();
        $this->assertArrayHasKey('live_external_id', $row);
        File::ensureDirectoryExists($this->directory);
        file_put_contents($this->directory.'/servers.jsonl', json_encode($row)."\n");

        // Not the test's own database: its open transaction keeps foreign keys on.
        touch($this->directory.'/import.sqlite');
        config(['database.connections.import_test' => ['driver' => 'sqlite', 'database' => $this->directory.'/import.sqlite', 'prefix' => '']]);
        Artisan::call('migrate', ['--database' => 'import_test', '--force' => true]);

        $this->assertSame(['servers' => 1], (new DatabaseDump('import_test'))->import($this->directory, ['servers']));
        $this->assertSame('service-1', DB::connection('import_test')->table('servers')->value('live_external_id'));
        DB::purge('import_test');
    }

    public function test_a_restore_brings_back_rows_and_files_and_keeps_the_backup_history(): void
    {
        $kept = Location::factory()->create(['name' => 'Kept']);
        Storage::disk('local')->put('branding/logo.png', 'old-logo');
        $user = User::factory()->create();
        $backup = $this->backups()->create('manual', $user);

        Location::factory()->create(['name' => 'Added later']);
        $kept->forceFill(['name' => 'Renamed later'])->save();
        Storage::disk('local')->put('branding/logo.png', 'new-logo');
        Storage::disk('local')->put('branding/extra.png', 'extra');

        $steps = [];
        $this->backups()->restore((string) $backup->path(), $user, progress: function (string $step) use (&$steps): void {
            $steps[] = $step;
        });

        $this->assertContains('Ending what was under way when the backup was taken', $steps);
        $this->assertSame(['Kept'], DB::table('locations')->pluck('name')->all());
        $this->assertSame('old-logo', Storage::disk('local')->get('branding/logo.png'));
        $this->assertFalse(Storage::disk('local')->exists('branding/extra.png'));
        $this->assertFalse(app()->isDownForMaintenance());
        // The installation's own history: the restored backup, and the safety backup before it.
        $this->assertNotNull($backup->fresh()?->restored_at);
        $this->assertTrue(PanelBackup::query()->where('kind', 'pre_restore')->where('status', 'succeeded')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'panel.backup_restored')->exists());
    }

    public function test_a_restore_refuses_another_schema_and_another_app_key_before_changing_anything(): void
    {
        Location::factory()->create(['name' => 'Stays']);
        $backup = $this->backups()->create();
        $path = (string) $backup->path();

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        try {
            $this->backups()->restore($path);
            $this->fail('A backup of another APP_KEY was restored.');
        } catch (PanelBackupFailed $error) {
            $this->assertStringContainsString('another APP_KEY', $error->getMessage());
        }

        DB::table('migrations')->insert(['migration' => '2099_01_01_000000_from_the_future', 'batch' => 99]);
        $newer = $this->backups()->create();

        try {
            $this->backups()->restore((string) $newer->path(), allowDifferentAppKey: true);
            $this->fail('A backup of a newer schema was restored.');
        } catch (PanelBackupFailed $error) {
            $this->assertStringContainsString('newer database schema', $error->getMessage());
        }

        $this->assertSame(['Stays'], DB::table('locations')->pluck('name')->all());
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_retention_keeps_the_newest_scheduled_and_safety_backups(): void
    {
        PanelSettings::save(['panel_backup_keep' => 2]);

        for ($i = 0; $i < 4; $i++) {
            $this->backups()->create('scheduled');
        }

        $manual = $this->backups()->create('manual');

        $this->assertSame(2, PanelBackup::query()->where('kind', 'scheduled')->count());
        $this->assertTrue($manual->fresh()?->hasFile());
        $this->assertCount(3, glob($this->directory.'/*.pmxbackup') ?: []);
    }

    public function test_a_scheduled_backup_is_due_once_per_slot_after_its_time(): void
    {
        PanelSettings::save(['panel_backup_schedule' => 'weekly', 'panel_backup_time' => '03:00']);
        $monday = CarbonImmutable::parse('2027-01-11 02:59');

        $this->assertNull($this->backups()->due($monday));
        $this->assertSame('2027-01-11 03:00', $this->backups()->due($monday->addMinutes(5))?->format('Y-m-d H:i'));
        $this->assertSame('2027-01-11 03:00', $this->backups()->due(CarbonImmutable::parse('2027-01-14 12:00'))?->format('Y-m-d H:i'));

        $this->travelTo(CarbonImmutable::parse('2027-01-11 03:10'));
        $this->artisan('panel-backups:schedule')->assertSuccessful();
        $this->assertSame(1, PanelBackup::query()->where('kind', 'scheduled')->count());
        $this->assertNull($this->backups()->due(CarbonImmutable::parse('2027-01-12 03:10')));
        $this->artisan('panel-backups:schedule')->assertSuccessful();
        $this->assertSame(1, PanelBackup::query()->where('kind', 'scheduled')->count());

        PanelSettings::save(['panel_backup_schedule' => 'none']);
        $this->assertNull($this->backups()->due(CarbonImmutable::parse('2027-02-01 12:00')));
    }

    public function test_copies_go_to_the_chosen_remote_targets_and_are_deleted_with_the_backup(): void
    {
        config(['proxmotion.panel_backups.s3' => ['endpoint' => 'https://s3.example.com', 'region' => 'us-east-1', 'bucket' => 'b', 'prefix' => 'p', 'key' => 'k', 'secret' => 's', 'path_style' => true]]);
        config(['filesystems.disks.panel-backup-s3' => ['driver' => 'local', 'root' => $this->directory.'/remote']]);
        $remote = Storage::fake('panel-backup-s3');
        PanelSettings::save(['panel_backup_targets' => ['s3', 'sftp']]);

        $backup = $this->backups()->create();

        $this->assertSame('succeeded', $backup->copies['s3']['status'] ?? null);
        $this->assertArrayNotHasKey('sftp', $backup->copies ?? [], 'An unconfigured target gets no copy.');
        $remote->assertExists((string) $backup->file);

        // A restore on a host that lost the local copy fetches it.
        File::delete((string) $backup->path());
        $this->assertSame((string) $backup->path(), $this->backups()->localPath($backup));
        $this->assertFileExists((string) $backup->path());

        $this->backups()->delete($backup);
        $remote->assertMissing((string) $backup->file);
        $this->assertNull(app(PanelBackupStore::class)->test('s3'));
    }

    public function test_the_cli_creates_lists_verifies_and_restores(): void
    {
        Location::factory()->create(['name' => 'From the backup']);

        $this->artisan('panel-backups:create')->expectsOutputToContain('saved as')->assertSuccessful();
        $backup = PanelBackup::query()->sole();
        Location::query()->delete();

        $this->artisan('panel-backups:list')->expectsOutputToContain($backup->uuid)->assertSuccessful();
        $this->artisan('panel-backups:verify', ['backup' => $backup->uuid])->expectsOutputToContain('intact')->assertSuccessful();
        $this->artisan('panel-backups:test', ['backup' => $backup->uuid])->assertSuccessful();
        $this->artisan('panel-backups:restore', ['backup' => (string) $backup->file])
            ->expectsConfirmation('This replaces every record of the panel with the backup. Changes since it was taken are lost. Continue?', 'no')
            ->assertFailed();
        $this->assertSame(0, DB::table('locations')->count());

        $this->artisan('panel-backups:restore', ['backup' => (string) $backup->file, '--force' => true, '--no-safety-backup' => true])->assertSuccessful();
        $this->assertSame(['From the backup'], DB::table('locations')->pluck('name')->all());
        $this->assertSame(0, PanelBackup::query()->where('kind', 'pre_restore')->count());
    }

    public function test_the_key_command_fills_only_an_empty_line_and_never_prints_the_key(): void
    {
        config(['proxmotion.panel_backups.key' => null]);
        $env = $this->tempFile("APP_NAME=Proxmotion\nPROXMOTION_BACKUP_KEY=\n");
        $this->app->loadEnvironmentFrom(basename($env));
        $this->app->useEnvironmentPath(dirname($env));

        $this->artisan('panel-backups:key')->assertSuccessful();

        $written = (string) file_get_contents($env);
        $this->assertMatchesRegularExpression('/^PROXMOTION_BACKUP_KEY=base64:[A-Za-z0-9+\/]{43}=$/m', $written);
        $this->assertTrue(BackupKeys::configured());

        // A second run changes nothing.
        $this->artisan('panel-backups:key')->assertSuccessful();
        $this->assertSame($written, file_get_contents($env));
    }

    public function test_an_upgrade_with_pending_migrations_takes_a_pre_update_backup_and_records_itself(): void
    {
        $this->replaceCommand('migrate {--force}', fn () => 0);
        DB::table('migrations')->where('migration', 'like', '%create_panel_backups_and_upgrades_tables')->delete();

        $this->artisan('proxmotion:upgrade')->expectsOutputToContain('Pre-update panel backup')->assertSuccessful();

        $backup = PanelBackup::query()->where('kind', 'pre_update')->sole();
        $upgrade = PanelUpgrade::query()->sole();
        $this->assertSame('succeeded', $upgrade->status);
        $this->assertSame(1, $upgrade->migrations);
        $this->assertSame($backup->uuid, $upgrade->backup_uuid);
        $this->assertSame(config('proxmotion.version'), $upgrade->to_version);
    }

    public function test_a_failed_pre_update_backup_stops_the_upgrade_in_maintenance_mode(): void
    {
        $this->replaceCommand('migrate {--force}', fn () => 0);
        DB::table('migrations')->where('migration', 'like', '%create_panel_backups_and_upgrades_tables')->delete();
        // Another backup holds the lock, so this one cannot start.
        $lock = Cache::lock('panel-backups', 60);
        $lock->get();

        $this->artisan('proxmotion:upgrade')
            ->expectsOutputToContain('The pre-update panel backup failed')
            ->assertFailed();

        $this->assertTrue(app()->isDownForMaintenance());
        $this->assertSame(0, PanelUpgrade::query()->count());
        $lock->release();

        $this->artisan('proxmotion:upgrade', ['--skip-backup' => true])->assertSuccessful();
        $this->assertSame('succeeded', PanelUpgrade::query()->sole()->status);
    }

    public function test_a_pre_update_backup_records_the_schema_it_holds_and_can_be_found(): void
    {
        config(['proxmotion.version' => '1.1.0']);
        $upgrade = new PanelUpgrade;
        $upgrade->forceFill(['from_version' => '0.9.0', 'to_version' => '1.0.0', 'status' => 'succeeded', 'migrations' => 1, 'started_at' => now()])->save();

        $before = $this->backups()->create('pre_update');
        $manual = $this->backups()->create('manual');

        $this->assertSame('1.0.0', $before->summary['schema_version'] ?? null);
        $this->assertSame('1.1.0', $manual->summary['schema_version'] ?? null);
        $this->assertSame('1.0.0', $this->backups()->inspect((string) $before->path())['schema_version']);

        $this->artisan('panel-backups:find', ['--schema-version' => '1.0.0'])->expectsOutput((string) $before->file)->assertSuccessful();
        $this->artisan('panel-backups:find', ['--schema-version' => '0.9.0'])->assertFailed();
        $this->artisan('panel-backups:find', ['--kind' => 'manual', '--schema-version' => '1.1.0'])->expectsOutput((string) $manual->file)->assertSuccessful();

        File::delete((string) $before->path());
        $this->artisan('panel-backups:find', ['--schema-version' => '1.0.0'])->assertFailed();
    }

    public function test_the_first_upgrade_of_an_installation_knows_the_version_it_comes_from(): void
    {
        config(['proxmotion.version' => '1.0.0']);
        $this->artisan('proxmotion:upgrade', ['--when-needed' => true])->assertSuccessful();

        config(['proxmotion.version' => '1.1.0']);
        $before = $this->backups()->create('pre_update');

        $this->assertSame('1.0.0', $before->summary['schema_version'] ?? null);
    }

    public function test_an_upgrade_after_a_rollback_knows_the_version_it_comes_from(): void
    {
        // The old release did not record that it runs again.
        config(['proxmotion.version' => '1.1.0']);
        $this->upgraded('1.0.0', '1.1.0');
        $this->assertSame('1.0.0', UpgradeHistory::previousVersion());

        // One that does.
        $this->travel(1)->minutes();
        config(['proxmotion.version' => '1.0.5']);
        app(PanelUpdates::class)->recordInstalledVersion();
        config(['proxmotion.version' => '1.1.0']);
        $this->assertSame('1.0.5', UpgradeHistory::previousVersion());
    }

    public function test_a_backup_older_than_the_last_upgrade_is_not_offered_for_its_rollback(): void
    {
        config(['proxmotion.version' => '1.1.0']);
        $this->upgraded('0.9.0', '1.0.0');
        $first = $this->backups()->create('pre_update');
        $this->travel(1)->minutes();
        $this->upgraded('1.0.0', '1.1.0', $first->uuid);
        $this->artisan('panel-backups:find', ['--schema-version' => '1.0.0'])->expectsOutput((string) $first->file)->assertSuccessful();

        // Back on 1.0.0, then upgraded again without a backup.
        $this->travel(1)->minutes();
        $this->upgraded('1.1.0', '1.0.0');
        $this->upgraded('1.0.0', '1.1.0');
        $this->artisan('panel-backups:find', ['--schema-version' => '1.0.0'])->assertFailed();
    }

    public function test_the_backup_of_an_attempt_that_a_second_run_finished_is_found(): void
    {
        config(['proxmotion.version' => '1.1.0']);
        $this->upgraded('0.9.0', '1.0.0');
        $this->travel(1)->minutes();
        $backup = $this->backups()->create('pre_update');
        $this->upgraded('1.0.0', '1.1.0', $backup->uuid, 'failed');

        // The first run had migrated everything.
        $this->travel(1)->minutes();
        $this->upgraded('1.0.0', '1.1.0');

        $this->artisan('panel-backups:find', ['--schema-version' => '1.0.0'])->expectsOutput((string) $backup->file)->assertSuccessful();
    }

    public function test_an_interrupted_upgrade_keeps_its_backup_when_it_is_run_again(): void
    {
        $this->replaceCommand('migrate {--force}', fn () => 1);
        $this->replaceCommand('down {--retry=}', fn () => app()->maintenanceMode()->activate([]) ?? 0);
        DB::table('migrations')->where('migration', 'like', '%create_panel_backups_and_upgrades_tables')->delete();

        $this->artisan('proxmotion:upgrade')->assertFailed();
        $backup = PanelBackup::query()->where('kind', 'pre_update')->sole();

        // Minutes later, and once more after that run failed as well.
        $marker = UpgradePanel::upgradeMarker(storage_path());
        touch($marker, time() - 600);
        touch((string) $backup->path(), time() - 590);
        $this->artisan('proxmotion:upgrade')->expectsOutputToContain('of the interrupted upgrade kept')->assertFailed();
        $this->assertTrue(UpgradePanel::stopped());
        $this->artisan('proxmotion:upgrade')->expectsOutputToContain('of the interrupted upgrade kept')->assertFailed();

        $this->assertSame(1, PanelBackup::query()->where('kind', 'pre_update')->count());
        $this->assertSame([$backup->uuid, $backup->uuid, $backup->uuid], PanelUpgrade::query()->pluck('backup_uuid')->all());

        // Opened by hand in the meantime, so records may have changed: a new one is taken,
        // also when an administrator closed the panel again before the next run.
        $this->artisan('up')->assertSuccessful();
        app()->maintenanceMode()->activate([]);
        $this->artisan('proxmotion:upgrade')->assertFailed();
        $this->assertSame(2, PanelBackup::query()->where('kind', 'pre_update')->count());
    }

    public function test_a_failed_upgrade_hides_no_backup_of_an_earlier_version(): void
    {
        config(['proxmotion.version' => '1.2.0']);
        $first = $this->backupOf('1.0.0');
        $this->upgraded('1.0.0', '1.1.0', $first->uuid);
        $this->travel(1)->minutes();
        $second = $this->backupOf('1.1.0');
        $this->upgraded('1.1.0', '1.2.0', $second->uuid, 'failed');

        $this->artisan('panel-backups:find', ['--schema-version' => '1.1.0'])->expectsOutput((string) $second->file)->assertSuccessful();
        $this->artisan('panel-backups:find', ['--schema-version' => '1.0.0'])->expectsOutput((string) $first->file)->assertSuccessful();
    }

    private function backupOf(string $version): PanelBackup
    {
        $backup = $this->backups()->create('pre_update');
        $backup->forceFill(['summary' => ['schema_version' => $version] + ($backup->summary ?? [])])->save();

        return $backup;
    }

    public function test_a_backup_of_a_half_migrated_database_is_not_offered(): void
    {
        config(['proxmotion.version' => '1.1.0']);
        $this->upgraded('0.9.0', '1.0.0');
        $this->travel(1)->minutes();
        $intact = $this->backups()->create('pre_update');
        $this->upgraded('1.0.0', '1.1.0', $intact->uuid, 'running');
        DB::table('migrations')->insert(['migration' => '2099_01_01_000000_first_of_two', 'batch' => 99]);
        $half = $this->backups()->create('pre_update');
        $this->upgraded('1.0.0', '1.1.0', $half->uuid, 'failed');

        $this->artisan('panel-backups:find', ['--schema-version' => '1.0.0'])->expectsOutput((string) $intact->file)->assertSuccessful();
    }

    private function upgraded(string $from, string $to, ?string $backup = null, string $status = 'succeeded'): void
    {
        (new PanelUpgrade)->forceFill([
            'from_version' => $from, 'to_version' => $to, 'status' => $status, 'migrations' => $backup === null ? 0 : 1,
            'backup_uuid' => $backup, 'started_at' => now(), 'finished_at' => now(),
        ])->save();
    }

    public function test_what_came_back_with_a_backup_does_not_run_again(): void
    {
        $user = User::factory()->create();
        $task = function (Server $server, TaskType $type, TaskStatus $status): Task {
            $task = new Task;
            $task->forceFill(['server_id' => $server->id, 'type' => $type, 'status' => $status, 'steps' => [], 'secret' => 'root-password', 'dispatch_due_at' => now()])->save();

            return $task;
        };
        $reinstalled = Server::factory()->create(['status' => ServerStatus::Reinstalling]);
        $reinstall = $task($reinstalled, TaskType::Reinstall, TaskStatus::Queued);
        $started = Server::factory()->create(['status' => ServerStatus::Active]);
        $start = $task($started, TaskType::Start, TaskStatus::Running);
        $done = $task($started, TaskType::Reboot, TaskStatus::Succeeded);
        $operation = new BulkOperation;
        $operation->forceFill(['user_id' => $user->id, 'request_uuid' => (string) Str::uuid(), 'kind' => BulkOperationKind::Power, 'status' => BulkOperationStatus::Running, 'options' => [], 'concurrency' => 1])->save();
        $operation->items()->forceCreate(['position' => 1, 'server_id' => $started->id, 'hostname' => $started->hostname, 'status' => BulkItemStatus::Pending]);
        $batch = ProvisioningBatch::query()->create(['user_id' => $user->id, 'request_uuid' => (string) Str::uuid(), 'configuration' => [], 'quantity' => 1]);
        $batch->items()->create(['position' => 1]);

        $this->assertSame(2, app(InterruptedWork::class)->end());

        foreach ([$reinstall, $start] as $ended) {
            $this->assertSame(TaskStatus::Failed, $ended->refresh()->status);
            $this->assertSame(InterruptedWork::MESSAGE, $ended->error);
            $this->assertNull($ended->secret);
        }
        $this->assertSame(TaskStatus::Succeeded, $done->refresh()->status);
        $this->assertSame(ServerStatus::Error, $reinstalled->refresh()->status);
        $this->assertSame(ServerStatus::Active, $started->refresh()->status);
        $this->assertSame(BulkOperationStatus::Cancelled, $operation->refresh()->status);
        $this->assertSame(BulkItemStatus::Cancelled, $operation->items()->sole()->status);
        $this->assertSame(InterruptedWork::MESSAGE, $batch->items()->sole()->error);
    }
}
