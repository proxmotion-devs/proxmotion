<?php

declare(strict_types=1);

namespace Tests\Feature\PanelBackups;

use App\Console\Commands\UpgradePanel;
use App\Domain\Dashboard\Attention;
use App\Domain\PanelBackups\BackupKeys;
use App\Domain\PanelBackups\PanelBackups;
use App\Domain\Settings\Branding;
use App\Domain\Settings\PanelSettings;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Http\Middleware\HandleInertiaRequests;
use App\Jobs\PanelBackups\PendingWork;
use App\Jobs\PanelBackups\RestorePanelBackup;
use App\Jobs\PanelBackups\RunPanelBackup;
use App\Jobs\PanelBackups\TestPanelBackupRestore;
use App\Jobs\PanelBackups\VerifyPanelBackup;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\PanelBackup;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The Panel backups page (docs/adr/0068 §6): permissions, queued work,
 * downloads, the restore preview and confirmation, notifications and the
 * dashboard's attention item.
 */
class PanelBackupAdminTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private User $admin;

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
        $this->admin = User::factory()->withTwoFactor()->create();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        File::delete(UpgradePanel::upgradeMarker(storage_path()));
        Cache::forget(RestorePanelBackup::STATE);
        Cache::forget(PendingWork::KEY);

        parent::tearDown();
    }

    private function backup(): PanelBackup
    {
        return app(PanelBackups::class)->create('manual', $this->admin);
    }

    public function test_the_page_lists_backups_with_their_status_and_permissions(): void
    {
        $backup = $this->backup();
        $viewer = User::factory()->withPermissions([Permission::PanelBackupsView])->withTwoFactor()->create();

        $this->actingAs($viewer)->get('/admin/panel-backups')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/panel-backups/Index')
            ->where('backups.data.0.uuid', $backup->uuid)
            ->where('backups.data.0.status', 'succeeded')
            ->where('backups.data.0.local', true)
            ->where('status.key', true)
            ->where('status.last_success.uuid', $backup->uuid)
            ->where('can.manage', false)
            ->where('can.restore', false)
            ->missing('backups.data.0.sha256'));

        $this->actingAs($viewer)->post('/admin/panel-backups')->assertForbidden();
        $this->actingAs($viewer)->post("/admin/panel-backups/{$backup->uuid}/verify")->assertForbidden();
        $this->actingAs($viewer)->get("/admin/panel-backups/{$backup->uuid}/restore")->assertForbidden();
        $this->actingAs($viewer)->delete("/admin/panel-backups/{$backup->uuid}")->assertForbidden();

        $other = User::factory()->withPermissions([Permission::ServersView])->withTwoFactor()->create();
        $this->actingAs($other)->get('/admin/panel-backups')->assertForbidden();
    }

    public function test_a_running_backup_is_not_shown_as_failed(): void
    {
        $done = $this->backup();
        $running = $done->replicate(['uuid', 'file'])->forceFill(['uuid' => (string) Str::uuid(), 'file' => 'running.pmxbackup', 'status' => 'running']);
        $running->save();

        $ok = fn (?bool $expected) => $this->actingAs($this->admin)->get('/admin/panel-backups')->assertInertia(fn (Assert $page) => $page
            ->where('status.last_attempt.uuid', $running->uuid)
            ->where('status.last_attempt.ok', $expected)
            ->where('status.last_success.uuid', $done->uuid));

        $ok(null);
        $running->forceFill(['status' => 'failed'])->save();
        $ok(false);
    }

    public function test_backups_checks_and_restore_tests_are_queued_and_audited(): void
    {
        $backup = $this->backup();
        Queue::fake();
        $this->actingAs($this->admin);

        $this->post('/admin/panel-backups')->assertRedirect(route('admin.panel-backups.index'));
        $this->post("/admin/panel-backups/{$backup->uuid}/verify")->assertRedirect();
        $this->post("/admin/panel-backups/{$backup->uuid}/test")->assertRedirect();

        Queue::assertPushed(RunPanelBackup::class, fn (RunPanelBackup $job) => $job->userId === $this->admin->id);
        Queue::assertPushed(VerifyPanelBackup::class, fn (VerifyPanelBackup $job) => $job->backupId === $backup->id);
        Queue::assertPushed(TestPanelBackupRestore::class, fn (TestPanelBackupRestore $job) => $job->backupId === $backup->id);
        $this->assertSame(3, AuditLog::query()->whereIn('action', ['panel.backup_requested', 'panel.backup_verify_requested', 'panel.backup_test_requested'])->count());

        config(['proxmotion.panel_backups.key' => null]);
        $this->post('/admin/panel-backups')->assertRedirect()->assertSessionHas('inertia.flash_data.toast.type', 'error');
        Queue::assertPushed(RunPanelBackup::class, 1);
    }

    public function test_the_page_shows_an_operation_from_the_click_until_it_ends(): void
    {
        Queue::fake();
        $page = fn (?string $pending) => $this->actingAs($this->admin)->get(route('admin.panel-backups.index'))
            ->assertInertia(fn (Assert $page) => $page->where('status.pending', $pending)->where('status.busy', $pending !== null));
        $page(null);

        $this->actingAs($this->admin)->post(route('admin.panel-backups.store'));
        $page('queued');

        $job = Queue::pushed(RunPanelBackup::class)->sole();
        $job->middleware()[0]($job, fn () => $page('running'));
        $page(null);

        // Only the latest operation is shown: the end of an older one leaves it alone.
        $this->actingAs($this->admin)->post(route('admin.panel-backups.store'));
        $this->actingAs($this->admin)->post(route('admin.panel-backups.store'));
        [, $second, $third] = Queue::pushed(RunPanelBackup::class)->all();
        $second->middleware()[0]($second, fn () => $page('queued'));
        $page('queued');

        // A job the worker had to stop ends without its middleware.
        $third->failed(null);
        $page(null);
    }

    public function test_the_page_does_not_wait_for_a_job_that_could_not_be_queued(): void
    {
        Queue::shouldReceive('connection')->andThrow(new \RuntimeException('The queue is down.'));

        try {
            (new RunPanelBackup($this->admin->id))->start();
            $this->fail('The error was swallowed.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The queue is down.', $error->getMessage());
        }

        $this->assertNull(PendingWork::state());
    }

    public function test_the_jobs_record_their_results_on_the_backup(): void
    {
        $backup = $this->backup();

        (new VerifyPanelBackup($backup->id))->handle(app(PanelBackups::class));
        (new TestPanelBackupRestore($backup->id))->handle(app(PanelBackups::class));
        (new RunPanelBackup($this->admin->id))->handle(app(PanelBackups::class));

        $backup->refresh();
        $this->assertTrue($backup->verify_ok);
        $this->assertTrue($backup->restore_test_ok);
        $this->assertSame(2, PanelBackup::query()->succeeded()->count());
    }

    public function test_a_new_backup_is_checked_by_itself(): void
    {
        Queue::fake();
        (new RunPanelBackup($this->admin->id))->handle(app(PanelBackups::class));
        $taken = PanelBackup::query()->succeeded()->sole();
        Queue::assertPushed(VerifyPanelBackup::class, fn (VerifyPanelBackup $job): bool => $job->backupId === $taken->id);

        PanelSettings::save(['panel_backup_schedule' => 'daily', 'panel_backup_time' => '00:00']);
        $this->artisan('panel-backups:schedule')->assertSuccessful();
        Queue::assertPushed(VerifyPanelBackup::class, 2);

        // One that failed has nothing to check.
        config(['proxmotion.panel_backups.key' => null]);
        (new RunPanelBackup($this->admin->id))->handle(app(PanelBackups::class));
        Queue::assertPushed(VerifyPanelBackup::class, 2);
    }

    public function test_a_download_continues_from_the_list_after_the_password_was_confirmed(): void
    {
        $backup = $this->backup();
        $this->actingAs($this->admin);
        $download = "/admin/panel-backups/{$backup->uuid}/download";
        $this->get($download)->assertRedirect(route('password.confirm'));

        // The page follows the redirect as an Inertia visit: never the file itself.
        $this->post('/user/confirm-password', ['password' => 'password'], ['X-Inertia' => 'true'])->assertRedirect($download);
        $this->get($download, [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        ])->assertRedirect(route('admin.panel-backups.index'));

        $this->get(route('admin.panel-backups.index'))->assertInertia(fn (Assert $page) => $page
            ->hasFlash('download')
            ->component('admin/panel-backups/Index'));
        $this->assertSame(0, AuditLog::query()->where('action', 'panel.backup_downloaded')->count());
    }

    public function test_a_download_needs_the_password_a_signed_link_and_the_same_administrator(): void
    {
        $backup = $this->backup();
        $this->actingAs($this->admin);

        $this->get("/admin/panel-backups/{$backup->uuid}/download")->assertRedirect(route('password.confirm'));

        $this->withSession(['auth.password_confirmed_at' => time()]);
        $link = $this->get("/admin/panel-backups/{$backup->uuid}/download")->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('signature=', (string) $link);

        $this->get((string) $link)->assertOk()->assertDownload((string) $backup->file);
        $this->assertSame(1, AuditLog::query()->where('action', 'panel.backup_downloaded')->count());

        // Not without the signature, and not for another administrator.
        $this->get("/admin/panel-backups/{$backup->uuid}/file?user={$this->admin->id}")->assertForbidden();
        $other = User::factory()->withPermissions([Permission::PanelBackupsManage])->withTwoFactor()->create();
        $this->actingAs($other)->get((string) $link)->assertForbidden();

        $expired = URL::temporarySignedRoute('admin.panel-backups.file', now()->subMinute(), ['panelBackup' => $backup, 'user' => $this->admin->id]);
        $this->actingAs($this->admin)->get($expired)->assertForbidden();
    }

    public function test_a_restore_shows_its_preview_and_needs_the_password_and_the_panels_name(): void
    {
        $backup = $this->backup();
        Queue::fake();
        $this->actingAs($this->admin);

        $this->get("/admin/panel-backups/{$backup->uuid}/restore")->assertRedirect(route('password.confirm'));

        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/admin/panel-backups/{$backup->uuid}/restore")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/panel-backups/Restore')
            ->where('preview.compatible', true)
            ->where('preview.app_key_matches', true)
            ->where('confirmation', Branding::name())
            ->has('preview.tables'));

        $this->post("/admin/panel-backups/{$backup->uuid}/restore", ['confirm' => 'wrong'])->assertSessionHasErrors('confirm');
        Queue::assertNothingPushed();

        $this->post("/admin/panel-backups/{$backup->uuid}/restore", ['confirm' => Branding::name()])->assertRedirect(route('admin.panel-backups.index'));
        Queue::assertPushed(RestorePanelBackup::class, fn (RestorePanelBackup $job) => $job->backupId === $backup->id && $job->userId === $this->admin->id);
        $this->assertSame('running', Cache::get(RestorePanelBackup::STATE)['status']);
        $this->assertSame(1, AuditLog::query()->where('action', 'panel.backup_restore_requested')->count());
    }

    public function test_the_restore_job_replaces_the_data_and_records_its_outcome(): void
    {
        $backup = $this->backup();
        Location::factory()->create();

        (new RestorePanelBackup($backup->id, $this->admin->id))->handle(app(PanelBackups::class));

        $this->assertSame('succeeded', Cache::get(RestorePanelBackup::STATE)['status']);
        $this->assertSame(0, Location::query()->count());
        $this->assertNotNull($backup->fresh()?->restored_at);

        File::delete((string) $backup->fresh()?->path());
        (new RestorePanelBackup($backup->id, $this->admin->id))->handle(app(PanelBackups::class));
        $this->assertSame('failed', Cache::get(RestorePanelBackup::STATE)['status']);
        $this->assertSame('The archive file :file does not exist.', Cache::get(RestorePanelBackup::STATE)['error']['key']);
    }

    public function test_deleting_removes_the_archive_and_is_audited(): void
    {
        $backup = $this->backup();
        $path = (string) $backup->path();

        $this->actingAs($this->admin)->delete("/admin/panel-backups/{$backup->uuid}")->assertRedirect(route('admin.panel-backups.index'));

        $this->assertFileDoesNotExist($path);
        $this->assertNull(PanelBackup::query()->find($backup->id));
        $this->assertSame(1, AuditLog::query()->where('action', 'panel.backup_deleted')->count());
    }

    public function test_a_failed_scheduled_backup_emails_and_shows_on_the_dashboard_until_one_succeeds(): void
    {
        Notification::fake();
        config(['proxmotion.notifications.enabled' => true]);
        $this->admin->forceFill(['email_verified_at' => now()])->save();

        config(['proxmotion.panel_backups.key' => null]);
        $failed = app(PanelBackups::class)->create('scheduled');
        $this->assertSame('failed', $failed->status);

        Notification::assertSentTo($this->admin, AdminAlert::class, fn (AdminAlert $alert) => $alert->event === NotificationEvent::PanelBackupFailed);
        $keys = array_column(app(Attention::class)->items($this->admin), 'key');
        $this->assertContains('panel-backup', $keys);

        // A manual failure sends nothing more.
        app(PanelBackups::class)->create('manual');
        Notification::assertSentToTimes($this->admin, AdminAlert::class, 1);

        config(['proxmotion.panel_backups.key' => BackupKeys::generate()]);
        $this->backup();
        $this->assertNotContains('panel-backup', array_column(app(Attention::class)->items($this->admin), 'key'));
    }

    public function test_the_next_scheduled_backup_is_shown(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        config(['proxmotion.panel_backups.schedule' => 'daily', 'proxmotion.panel_backups.time' => '02:30']);

        $this->assertSame(now()->startOfDay()->setTime(2, 30)->toIso8601String(), app(PanelBackups::class)->next()?->toIso8601String());

        app(PanelBackups::class)->create('scheduled');
        $this->assertSame(now()->addDay()->startOfDay()->setTime(2, 30)->toIso8601String(), app(PanelBackups::class)->next()?->toIso8601String());
    }
}
