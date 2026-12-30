<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use App\Domain\Extensions\Extensions;
use App\Domain\Installation\PanelUpdates;
use App\Domain\Installation\UpgradePreflight;
use App\Domain\PanelBackups\BackupKeys;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\Extension;
use App\Models\ExtensionDevice;
use App\Models\PanelBackup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/** Going back to the version before an update, and panel upgrades (docs/adr/0109 §12). */
class ExtensionRecoveryTest extends ExtensionTestCase
{
    /**
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     */
    private function updated(array $second = [], array $first = []): Extension
    {
        $extension = $this->install($this->package($first));
        $this->post(self::URL, $this->update($this->package([...$second, 'version' => '1.1.0'])))->assertSessionHasNoErrors();

        return $extension->refresh();
    }

    private function device(Extension $extension): ExtensionDevice
    {
        $device = $extension->devices()->make()->forceFill(['name' => 'Rack', 'host' => '192.0.2.10', 'port' => 443, 'username' => 'reader', 'password' => 'secret',
            'settings' => [], 'state' => ['format' => 2], 'is_enabled' => true, 'claimed_until' => now()->addMinute()]);
        $device->save();

        return $device;
    }

    private function back(Extension $extension, string $version = '1.0.0'): TestResponse
    {
        return $this->from(self::URL."/{$extension->key}")->post(self::URL."/{$extension->key}/rollback", ['version' => $version]);
    }

    public function test_an_update_is_undone_and_can_be_installed_again(): void
    {
        $extension = $this->updated();
        $device = $this->device($extension);
        $this->get(self::URL."/{$extension->key}")->assertInertia(fn (Assert $page) => $page->where('extension.previous', ['version' => '1.0.0', 'problems' => [], 'unencrypted' => false]));

        $this->back($extension)->assertSessionHasNoErrors();

        $this->assertSame('1.0.0', $extension->refresh()->currentVersion?->version);
        $this->assertSame(['1.0.0'], $extension->versions()->pluck('version')->all());
        $this->assertDirectoryExists($this->packages->path($extension->key, '1.0.0'));
        $this->assertDirectoryDoesNotExist($this->packages->path($extension->key, '1.1.0'));
        $this->assertSame(['secret', null, null, true], [$device->refresh()->password, $device->state, $device->claimed_until, $device->is_enabled]);
        $entry = AuditLog::query()->where('action', 'extension.rolled_back')->firstOrFail();
        $this->assertSame(['1.1.0', '1.0.0'], [$entry->properties['from'], $entry->properties['to']]);
        $this->get(self::URL."/{$extension->key}")->assertInertia(fn (Assert $page) => $page->where('extension.previous', null)->where('extension.state', 'ready'));

        $this->back($extension)->assertSessionHasErrors('package');
        $this->post(self::URL, $this->update($this->package(['version' => '1.1.0'])))->assertSessionHasNoErrors();
        $this->assertSame('1.1.0', $extension->refresh()->currentVersion?->version);
    }

    public function test_a_version_that_cannot_be_read_is_given_up(): void
    {
        $extension = $this->updated();
        $files = $this->packages->path($extension->key, '1.1.0').'/extension.json';
        chmod($files, 0644);
        File::put($files, '{}');
        DB::table('extension_versions')->where('id', $extension->current_version_id)->update(['manifest' => '{}', 'package' => 'x']);

        $this->back($extension)->assertSessionHasNoErrors();

        $this->assertSame('1.0.0', $extension->refresh()->currentVersion?->version);
        app(Extensions::class)->files($extension->currentVersion, $extension->key);
    }

    public function test_a_damaged_package_leaves_the_current_version_running(): void
    {
        $extension = $this->updated();
        DB::table('extension_versions')->where('extension_id', $extension->id)->where('version', '1.0.0')->update(['package' => base64_encode('broken')]);

        $this->back($extension)->assertSessionHasErrors('package');

        $this->assertSame('1.1.0', $extension->refresh()->currentVersion?->version);
        $this->assertDirectoryDoesNotExist($this->packages->path($extension->key, '1.0.0'));
        app(Extensions::class)->files($extension->currentVersion, $extension->key);
    }

    public function test_a_version_that_does_not_fit_is_not_gone_back_to(): void
    {
        $extension = $this->updated(['panel' => '>=1.1.0'], ['panel' => '<2.0.0']);
        $this->install($this->package(['id' => 'second-device', 'name' => 'Second', 'version' => '1.0.0', 'dependencies' => [$extension->key => '>=1.1.0']]));
        config(['proxmotion.version' => '2.0.0']);

        $this->get(self::URL."/{$extension->key}")->assertInertia(fn (Assert $page) => $page
            ->where('extension.previous.problems.0.key', 'It was made for panel versions :range.')
            ->where('extension.previous.problems.1.key', ':name needs version :range of it.'));
        $this->back($extension)->assertSessionHasErrors('package');
        $this->assertSame('1.1.0', $extension->refresh()->currentVersion?->version);
    }

    public function test_sign_ins_are_not_handed_back_to_a_version_without_encryption(): void
    {
        $extension = $this->updated(['connection' => ['scheme' => 'https', 'port' => 443, 'auth' => 'basic']], ['connection' => ['scheme' => 'http', 'port' => 80, 'auth' => 'basic']]);
        $device = $this->device($extension);

        $this->get(self::URL."/{$extension->key}")->assertInertia(fn (Assert $page) => $page->where('extension.previous.unencrypted', true));
        $this->back($extension)->assertSessionHasNoErrors();

        $this->assertSame([null, null, false], [$device->refresh()->username, $device->password, $device->is_enabled]);
    }

    public function test_only_managers_with_a_confirmed_password_go_back(): void
    {
        $extension = $this->updated();
        $this->withSession(['auth.password_confirmed_at' => 0])->back($extension)->assertRedirect(route('password.confirm'));
        $this->signIn(User::factory()->withTwoFactor()->withPermissions([Permission::ExtensionsView])->create());
        $this->back($extension)->assertForbidden();
        $this->assertSame('1.1.0', $extension->refresh()->currentVersion?->version);
    }

    public function test_the_checks_before_an_upgrade_name_what_will_not_run(): void
    {
        $check = fn (string $target): array => collect(app(UpgradePreflight::class)->check($target, [$target]))->firstWhere('key', 'extensions');
        $this->assertSame(['ok', 'No extensions are installed.'], [$check('1.9.0')['status'], $check('1.9.0')['message']]);

        $this->install($this->package(['panel' => '<2.0.0']));

        $this->assertSame(['ok', 'Every installed extension fits.'], [$check('1.9.0')['status'], $check('1.9.0')['message']]);
        $unfit = $check('2.0.0-beta.1');
        $this->assertSame(['warning', ['version' => '2.0.0-beta.1', 'names' => 'Sample sensors']], [$unfit['status'], $unfit['replace']]);
        // It is named, but does not keep the panel from being upgraded.
        $this->assertTrue(UpgradePreflight::passed([$unfit]));
        $this->assertFalse(UpgradePreflight::passed([[...$unfit, 'key' => 'backup']]));
    }

    public function test_the_agent_goes_on_exactly_when_the_checks_pass(): void
    {
        $this->install($this->package(['panel' => '<2.0.0']));
        Http::fake(['*' => Http::response([['tag_name' => 'v2.0.0-beta.1', 'prerelease' => true, 'draft' => false, 'published_at' => '2027-01-01', 'body' => '']])]);
        $this->assertTrue(app(PanelUpdates::class)->check());
        $this->artisan('agent:preflight', ['target' => '2.0.0-beta.1'])->assertExitCode(1);

        config(['proxmotion.panel_backups.key' => BackupKeys::generate()]);
        (new PanelBackup)->forceFill(['uuid' => (string) Str::uuid(), 'kind' => 'manual', 'status' => 'succeeded', 'size_bytes' => 1024, 'panel_version' => '1.1.0-beta.14', 'verified_at' => now(), 'verify_ok' => true])->save();
        $this->artisan('agent:preflight', ['target' => '2.0.0-beta.1'])->assertExitCode(0);
    }

    public function test_an_upgrade_names_the_extensions_that_stopped(): void
    {
        $this->install($this->package(['panel' => '<2.0.0']));
        $this->artisan('proxmotion:upgrade', ['--when-needed' => true])->doesntExpectOutputToContain('Extensions that were not made')->assertSuccessful();
        config(['proxmotion.version' => '2.0.0']);
        $this->artisan('proxmotion:upgrade', ['--when-needed' => true])->expectsOutputToContain('Sample sensors')->assertSuccessful();
    }
}
