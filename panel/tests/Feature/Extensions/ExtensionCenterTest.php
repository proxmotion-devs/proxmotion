<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use App\Domain\Extensions\Extensions;
use App\Domain\Extensions\InvalidExtension;
use App\Domain\PanelBackups\DatabaseDump;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\Extension;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;

/** The *Extensions* page (docs/adr/0109 §8). */
class ExtensionCenterTest extends ExtensionTestCase
{
    public function test_a_package_is_looked_at_before_it_is_installed(): void
    {
        $file = $this->package();
        $this->from(self::URL)->post(self::URL.'/inspect', ['package' => $file])->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $this->assertSame(0, Extension::query()->count());
        $this->assertDirectoryDoesNotExist($this->packages->root());
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('admin/extensions/Index')
            ->where('inspection.digest', $this->digest($file))->where('inspection.new_publisher', true)
            ->where('inspection.allowed', true)->where('inspection.objections', [])
            ->has('inspection.details.requests.0')->where('confirmed', true)->where('extensions', []));

        $extension = $this->install($file);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('inspection', null)->has('extensions', 1)
            ->where('extensions.0.key', $extension->key)->where('extensions.0.state', 'ready')->missing('extensions.0.package'));
        $entry = AuditLog::query()->where('action', 'extension.installed')->sole();
        $this->assertSame($this->digest($file), $entry->properties['digest']);
    }

    public function test_another_package_than_the_one_looked_at_is_refused(): void
    {
        $seen = $this->digest($this->package());
        $this->post(self::URL, ['package' => $this->package(['version' => '9.9.9']), 'digest' => $seen, 'trusted' => true])->assertSessionHasErrors('package');
        $this->post(self::URL, ['package' => $this->package(), 'digest' => $seen])->assertSessionHasErrors('trusted');
        $this->assertSame(0, Extension::query()->count());
    }

    /** @param  array<string, mixed>  $changes */
    #[DataProvider('unfit')]
    public function test_a_package_that_does_not_fit_is_not_installed(array $changes): void
    {
        $file = $this->package($changes);
        $this->post(self::URL.'/inspect', ['package' => $file]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->has('inspection.objections', 1));
        $this->post(self::URL, ['package' => $file, 'digest' => $this->digest($file), 'trusted' => true])->assertSessionHasErrors('package');
        $this->assertSame(0, Extension::query()->count());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unfit(): array
    {
        return [
            'another panel version' => [['panel' => '>=9.0.0']],
            'a missing extension' => [['dependencies' => ['base-device' => '>=1.0.0']]],
        ];
    }

    public function test_an_installed_extension_is_not_installed_again(): void
    {
        $this->install($this->package());
        // The same version, and a newer one another publisher signed.
        foreach (['k' => '1.0.0', 'z' => '9.9.9'] as $seed => $version) {
            $file = $this->package(['version' => $version], $seed);
            $this->post(self::URL, ['package' => $file, 'digest' => $this->digest($file), 'trusted' => true])->assertSessionHasErrors('package');
        }
        $this->assertSame(1, Extension::query()->count());
    }

    public function test_only_an_owner_accepts_a_new_publisher(): void
    {
        $file = $this->package();
        $owner = auth()->user();
        $this->signIn($this->manager());
        $this->post(self::URL.'/inspect', ['package' => $file]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('inspection.allowed', false));
        $this->post(self::URL, ['package' => $file, 'digest' => $this->digest($file), 'trusted' => true])->assertSessionHasErrors('package');

        $this->signIn($owner);
        $this->install($file);
        $this->signIn($this->manager());
        $second = $this->package(['id' => 'second-device']);
        $this->assertSame('second-device', $this->install($second)->key);
    }

    public function test_permissions_and_a_confirmed_password(): void
    {
        $extension = $this->install($this->package());
        $this->withSession(['auth.password_confirmed_at' => 0]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('confirmed', false));
        $this->get('/admin/unlock-extensions')->assertRedirect(route('password.confirm'));
        $this->delete(self::URL.'/'.$extension->key)->assertRedirect(route('password.confirm'));

        $this->signIn(User::factory()->withTwoFactor()->withPermissions([Permission::ExtensionsView])->create());
        $this->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page->where('manage', false));
        $this->post(self::URL.'/inspect', ['package' => $this->package()])->assertForbidden();
        $this->post(self::URL)->assertForbidden();
        $this->delete(self::URL.'/'.$extension->key)->assertForbidden();
        $this->signIn(User::factory()->withTwoFactor()->withPermissions([Permission::ServersView])->create());
        $this->get(self::URL)->assertForbidden();
    }

    public function test_changed_files_are_shown_and_written_again(): void
    {
        $extension = $this->install($this->package());
        $version = $extension->currentVersion;
        $directory = $this->packages->path($extension->key, (string) $version?->version);
        $this->writable($directory);
        chmod($directory.'/extension.json', 0600);
        File::append($directory.'/extension.json', ' ');
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('extensions.0.state', 'damaged'));

        $this->post(self::URL.'/'.$extension->key.'/repair')->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('extensions.0.state', 'ready'));
    }

    public function test_missing_files_come_back_from_the_stored_package(): void
    {
        $extension = $this->install($this->package());
        $version = $extension->currentVersion;
        $this->assertNotNull($version);
        $this->packages->remove($extension->key, $version->version);
        $this->assertDirectoryExists(app(Extensions::class)->files($version, $extension->key));

        $this->packages->remove($extension->key, $version->version);
        $version->forceFill(['package' => base64_encode(File::get($this->package(['version' => '9.9.9'])->getPathname()))])->save();
        $this->expectException(InvalidExtension::class);
        app(Extensions::class)->files($version, $extension->key);
    }

    public function test_an_extension_others_need_stays(): void
    {
        $first = $this->install($this->package());
        $second = $this->install($this->package(['id' => 'second-device', 'dependencies' => [$first->key => '>=0.0.1']]));
        $this->delete(self::URL.'/'.$first->key)->assertSessionHasErrors('package');
        $this->delete(self::URL.'/'.$second->key)->assertSessionHasNoErrors();
        $this->delete(self::URL.'/'.$first->key)->assertSessionHasNoErrors();
        $this->assertSame(0, Extension::query()->count());
        $this->assertSame([], glob($this->packages->root().'/*'));
        $this->assertSame(2, AuditLog::query()->where('action', 'extension.uninstalled')->count());
    }

    public function test_an_extension_a_new_panel_cannot_run_is_shown(): void
    {
        $this->install($this->package(['panel' => '<2.0.0']));
        config(['proxmotion.version' => '2.0.0']);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('extensions.0.state', 'incompatible'));
    }

    public function test_panel_backups_carry_the_packages(): void
    {
        $this->assertContains('extension_versions', app(DatabaseDump::class)->tables());
    }
}
