<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Settings\PanelSettings;
use App\Domain\Settings\ThemePackages;
use App\Domain\Settings\Themes;
use App\Enums\Permission;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\User;
use App\Support\ThemeBuild;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Process\Process;
use ZipArchive;

class ThemesTest extends AdminTestCase
{
    public function test_short_pages_use_the_theme_background_across_the_viewport(): void
    {
        $this->get('/admin/ip-pools')
            ->assertOk()
            ->assertSee('background-color: var(--background, oklch(1 0 0));', false)
            ->assertSee('background-color: var(--background, oklch(0.145 0 0));', false)
            ->assertSee('min-height: 100dvh;', false);
    }

    public function test_official_theme_keys_are_scoped_and_can_be_disabled(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($pair));
        $other = sodium_crypto_sign_keypair();
        $custom = base64_encode(sodium_crypto_sign_publickey($other));
        $path = tempnam(sys_get_temp_dir(), 'theme');
        $packages = app(ThemePackages::class);
        $id = 'official-'.bin2hex(random_bytes(5));
        $key = $id.'@1.0.0';
        $make = function (string $theme, string $publisher, bool $alternateSigner = false) use ($path, $pair, $other): void {
            $raw = json_encode([
                'format' => 1, 'name' => 'Demo', 'id' => $theme, 'version' => '1.0.0',
                'panel' => config('proxmotion.version'), 'api' => ThemeBuild::API,
                'publisher' => $publisher, 'files' => ['app.js' => hash('sha256', 'ok')],
                'script' => 'app.js', 'styles' => [],
            ], JSON_THROW_ON_ERROR);
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            $zip->addFromString('app.js', 'ok');
            $zip->addFromString('package.json', $raw);
            $zip->addFromString('package.sig', base64_encode(sodium_crypto_sign_detached($raw, sodium_crypto_sign_secretkey($alternateSigner ? $other : $pair))));
            $zip->close();
        };

        try {
            config(['proxmotion.theme_official_keys' => [$id => $public], 'proxmotion.theme_keys' => []]);
            $make($id, $id);
            $review = $packages->upload($path, null);
            $this->assertTrue($review['official']);
            config(['proxmotion.theme_keys' => [$id => $public, 'studio' => $custom]]);
            $packages->upload($path, $review['digest']);
            $this->assertNotNull($packages->installed($key));
            config(['proxmotion.theme_keys' => [$id => $custom]]);
            $this->assertNotNull($packages->installed($key));

            config(['proxmotion.theme_official' => false]);
            $this->assertNull($packages->installed($key));
            $this->assertThrows(fn () => $packages->upload($path, null), ValidationException::class);
            config(['proxmotion.theme_official' => true, 'proxmotion.theme_keys' => [$id => $custom]]);
            $make($id, $id, alternateSigner: true);
            $this->assertThrows(fn () => $packages->upload($path, null), ValidationException::class);
            config(['proxmotion.theme_keys' => ['studio' => $custom]]);
            $this->assertThrows(fn () => $packages->upload($path, null), ValidationException::class);
            $make('another', $id);
            $this->assertThrows(fn () => $packages->upload($path, null), ValidationException::class);
            $make($id, 'studio', alternateSigner: true);
            $this->assertThrows(fn () => $packages->upload($path, null), ValidationException::class);
            $make('another', 'studio', alternateSigner: true);
            $this->assertFalse($packages->upload($path, null)['official']);
        } finally {
            File::deleteDirectory($packages->root().'/'.$key);
            unlink($path);
        }
    }

    public function test_source_archives_explain_how_to_get_an_installable_package(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'theme');
        try {
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            $zip->addFromString('material/theme.json', '{}');
            $zip->addFromString('material/pages/admin/Dashboard.vue', '<template />');
            $zip->close();

            foreach (['material.proxtheme', 'source.zip'] as $name) {
                $file = new UploadedFile($path, $name, null, null, true);
                $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file])
                    ->assertSessionHasErrors(['theme' => __('This archive is missing package.json at its root. Upload an installable .proxtheme or .zip package, not a source archive.')]);
            }
        } finally {
            unlink($path);
        }
    }

    public function test_panel_publisher_approval_pins_the_key_and_can_be_revoked(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $other = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($pair));
        $fingerprint = hash('sha256', sodium_crypto_sign_publickey($pair));
        $publisher = 'studio-'.bin2hex(random_bytes(4));
        $key = $publisher.'@1.0.0';
        $path = tempnam(sys_get_temp_dir(), 'theme');
        $packages = app(ThemePackages::class);
        $make = function (string $version, bool $foreign = false, bool $embedded = true) use ($publisher, $path, $pair, $other): void {
            $signer = $foreign ? $other : $pair;
            $data = [
                'format' => 1, 'id' => $publisher, 'name' => 'Studio', 'version' => $version,
                'panel' => config('proxmotion.version'), 'api' => ThemeBuild::API,
                'publisher' => $publisher, 'script' => 'app.js', 'styles' => [], 'files' => ['app.js' => hash('sha256', 'ok')],
            ];
            if ($embedded) {
                $data['public_key'] = base64_encode(sodium_crypto_sign_publickey($signer));
            }
            $raw = json_encode($data, JSON_THROW_ON_ERROR);
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            $zip->addFromString('app.js', 'ok');
            $zip->addFromString('package.json', $raw);
            $zip->addFromString('package.sig', base64_encode(sodium_crypto_sign_detached($raw, sodium_crypto_sign_secretkey($signer))));
            $zip->close();
        };
        $file = static fn () => new UploadedFile($path, 'studio.proxtheme', null, null, true);

        try {
            $make('1.0.0', embedded: false);
            $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])->assertSessionHasErrors('theme');
            $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file(), 'publisher_key' => $public])
                ->assertSessionHas('themeInspection.newPublisherFingerprint', $fingerprint);
            $make('1.0.0');
            $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])
                ->assertSessionHas('themeInspection.newPublisherFingerprint', $fingerprint);
            $this->assertArrayNotHasKey($publisher, PanelSettings::themePublishers());
            $review = $packages->upload($path, null, allowNew: true);
            $install = ['action' => 'install', 'digest' => $review['digest'], 'trusted' => true];
            $this->post('/admin/themes', [...$install, 'package' => $file()])->assertSessionHasErrors('theme');
            $this->post('/admin/themes', [...$install, 'package' => $file(), 'publisher_fingerprint' => str_repeat('0', 64)])->assertSessionHasErrors('theme');
            $this->assertArrayNotHasKey($publisher, PanelSettings::themePublishers());
            // Theme code runs in an Owner's browser too: who else manages themes cannot decide whose code that is.
            $owner = auth()->user();
            $manager = User::factory()->withTwoFactor()->withPermissions([Permission::ThemesManage])->create();
            $this->actingAs($manager)->post('/admin/themes', [...$install, 'package' => $file(), 'publisher_fingerprint' => $fingerprint])
                ->assertSessionHasErrors(['theme' => __('Only an Owner can trust a theme publisher.')]);
            $this->assertArrayNotHasKey($publisher, PanelSettings::themePublishers());
            $this->assertNull($packages->installed($key));
            $this->actingAs($owner);
            $this->post('/admin/themes', [...$install, 'package' => $file(), 'publisher_fingerprint' => $fingerprint])->assertSessionHasNoErrors();
            $this->assertNotNull($packages->installed($key));
            $this->post('/admin/themes', ['action' => 'activate', 'key' => $key])->assertSessionHasNoErrors();

            $make('2.0.0', foreign: true);
            $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])->assertSessionHasErrors('theme');
            $this->assertSame($public, PanelSettings::themePublishers()[$publisher]['key']);

            $publisherAction = ['publisher' => $publisher, 'publisher_fingerprint' => $fingerprint];
            $this->post('/admin/themes', ['action' => 'revoke-publisher', ...$publisherAction])->assertSessionHasErrors('trusted');
            $this->post('/admin/themes', ['action' => 'revoke-publisher', 'trusted' => true, ...$publisherAction])->assertSessionHasNoErrors();
            $this->assertSame('default', PanelSettings::theme());
            $this->assertNull($packages->installed($key));
            $make('2.0.0');
            $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])->assertSessionHasErrors('theme');
            $this->actingAs($manager)->post('/admin/themes', ['action' => 'restore-publisher', 'trusted' => true, ...$publisherAction])->assertSessionHasErrors('theme');
            $this->assertNull($packages->installed($key));
            $this->actingAs($owner);
            $this->post('/admin/themes', ['action' => 'restore-publisher', 'trusted' => true, ...$publisherAction])->assertSessionHasNoErrors();
            $this->assertNotNull($packages->installed($key));
            $this->assertSame('default', PanelSettings::theme());
            $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])
                ->assertSessionHas('themeInspection', fn (array $review) => array_key_exists('newPublisherFingerprint', $review)
                    && $review['newPublisherFingerprint'] === null);
        } finally {
            File::deleteDirectory($packages->root().'/'.$key);
            unlink($path);
        }
    }

    public function test_negative_archive_sizes_are_rejected_before_reading(): void
    {
        $this->expectException(ValidationException::class);
        (new \ReflectionMethod(ThemePackages::class, 'checkEntrySize'))->invoke(app(ThemePackages::class), -1);
    }

    public function test_appearance_package_installs_as_data_and_switches_back_to_default(): void
    {
        $id = 'palette-'.bin2hex(random_bytes(5));
        $key = $id.'@1.0.0';
        $path = tempnam(sys_get_temp_dir(), 'theme');
        $packages = app(ThemePackages::class);
        $manifest = [
            'format' => 'appearance-v1', 'name' => 'Palette', 'id' => $id, 'version' => '1.0.0',
            'appearance' => ['light' => '#2255aa', 'dark' => '#aabbff', 'font' => 'serif', 'radius' => 'soft'],
        ];
        $make = static function (array $data, bool $extraFile = false) use ($path): string {
            $raw = json_encode($data, JSON_THROW_ON_ERROR);
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            $zip->addFromString('package.json', $raw);
            if ($extraFile) {
                $zip->addFromString('app.js', '// unexpected file');
            }
            $zip->close();

            return hash('sha256', $raw);
        };
        $upload = static fn (string $name) => new UploadedFile($path, $name, null, null, true);

        try {
            $digest = $make($manifest);
            $this->post('/admin/themes', ['action' => 'inspect', 'package' => $upload('palette.zip')])
                ->assertSessionHas('themeInspection.appearance', true)
                ->assertSessionHas('themeInspection.digest', $digest);
            $this->post('/admin/themes', [
                'action' => 'install', 'package' => $upload('palette.proxtheme'), 'digest' => $digest, 'trusted' => true,
            ])->assertSessionHasNoErrors();
            $this->assertSame('default', app(Themes::class)->active());

            config(['proxmotion.version' => '1.0.99']);
            $this->post('/admin/themes', ['action' => 'activate', 'key' => $key])->assertSessionHasNoErrors();
            $this->get('/settings/appearance')->assertOk()
                ->assertSee('--primary:#2255aa;', false)
                ->assertSee('--primary:#aabbff;', false)
                ->assertDontSee('/theme-assets/'.$id.'/', false);
            $this->post('/admin/themes', ['action' => 'activate', 'key' => 'default'])->assertSessionHasNoErrors();
            $this->get('/settings/appearance')->assertDontSee('--primary:#2255aa;', false);

            $make([...$manifest, 'version' => '2.0.0']);
            $this->post('/admin/themes', ['action' => 'inspect', 'package' => $upload('palette.zip')])
                ->assertSessionHasErrors(['theme' => 'An unsigned theme already uses this ID. Remove it or choose a different ID.']);

            $make([...$manifest, 'version' => '2.0.0'], true);
            $this->assertThrows(fn () => $packages->upload($path, null), ValidationException::class);
            $make([...$manifest, 'version' => '2.0.0', 'appearance' => ['font' => 'custom']]);
            $this->assertThrows(fn () => $packages->upload($path, null), ValidationException::class);
            $make([...$manifest, 'id' => 'material']);
            $this->assertThrows(fn () => $packages->upload($path, null), ValidationException::class);
            $make([...$manifest, 'version' => '2.0.0', 'script' => 'app.js']);
            $this->assertThrows(fn () => $packages->upload($path, null), ValidationException::class);
        } finally {
            File::deleteDirectory($packages->root().'/'.$key);
            unlink($path);
        }
    }

    public function test_feed_failures_and_lock_contention_are_validation_errors(): void
    {
        config(['proxmotion.theme_feed' => 'https://example.test/feed']);
        Http::fake(function () {
            $this->assertTrue(Cache::lock('manage-themes', 120)->get());
            throw new \RuntimeException('Stream interrupted');
        });
        $this->post('/admin/themes', ['action' => 'updates'])->assertSessionHasErrors('theme');
        $this->post('/admin/themes', ['action' => 'activate', 'key' => 'default'])->assertSessionHasErrors('theme');
    }

    public function test_packing_collects_shared_styles_once_even_with_cyclic_imports(): void
    {
        $id = 'fixture-'.bin2hex(random_bytes(5));
        $dir = public_path('build/themes/'.$id);
        File::ensureDirectoryExists($dir.'/assets');
        try {
            foreach (['app.js', 'app.css', 'shared.css'] as $name) {
                touch($dir.'/assets/'.$name);
            }
            file_put_contents($dir.'/theme.json', json_encode(['id' => $id, 'name' => 'Fixture', 'portable' => true, 'version' => '1.0.0', 'api' => ThemeBuild::API, 'settings' => []], JSON_THROW_ON_ERROR));
            file_put_contents($dir.'/manifest.json', json_encode([
                'resources/css/app.css' => ['file' => 'assets/app.css'],
                'resources/js/app.ts' => ['file' => 'assets/app.js', 'imports' => ['a']],
                'a' => ['imports' => ['b']],
                'b' => ['imports' => ['a'], 'css' => ['assets/shared.css', 'assets/app.css']],
            ], JSON_THROW_ON_ERROR));
            $process = new Process([PHP_BINARY, base_path('tools/pack-theme.php'), $id, 'fixture', $dir.'/out.proxtheme']);
            $process->setInput(base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())))->mustRun();
            $zip = new ZipArchive;
            $zip->open($dir.'/out.proxtheme');
            $data = json_decode((string) $zip->getFromName('package.json'), true, 16, JSON_THROW_ON_ERROR);
            $zip->close();
            $this->assertSame(['assets/app.css', 'assets/shared.css'], $data['styles']);
            $this->assertSame('1.3', $data['api']);
            $this->assertSame([], $data['settings']);

            file_put_contents($dir.'/theme.json', json_encode(['id' => $id, 'portable' => true, 'api' => '1.1'], JSON_THROW_ON_ERROR));
            $legacy = new Process([PHP_BINARY, base_path('tools/pack-theme.php'), $id, 'fixture', $dir.'/legacy.proxtheme']);
            $legacy->setInput(base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())))->mustRun();
            $this->assertFileExists($dir.'/legacy.proxtheme');
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_the_menu_and_both_routes_require_permission(): void
    {
        $this->get('/admin/themes')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/themes/Index')
            ->where('manageThemes', true)
            ->where('manage.active', 'default')
            ->where('manage.themes.0.key', 'default')
            ->where('manage.themes.1.key', 'harbor'));
        $this->get('/settings/appearance')->assertOk()->assertInertia(fn (Assert $page) => $page->component('settings/Appearance')->where('manageThemes', true)->missing('manage'));
        config(['proxmotion.theme_admins' => 'other']);
        $this->get('/settings/appearance')->assertOk()->assertInertia(fn (Assert $page) => $page->where('manageThemes', false)->missing('manage'));
        $this->get('/admin/themes')->assertForbidden();
        $this->post('/admin/themes', ['action' => 'activate', 'key' => 'default'])->assertForbidden();
    }

    public function test_switching_validates_deployed_assets_and_supports_recovery(): void
    {
        $original = public_path();
        $tmp = sys_get_temp_dir().'/themes-'.bin2hex(random_bytes(8));
        $path = $tmp.'/build/themes/harbor';
        File::ensureDirectoryExists($path);
        $this->app->usePublicPath($tmp);
        try {
            file_put_contents("$path/manifest.json", '{"resources/js/app.ts":{"file":"app.js"},"resources/css/app.css":{"file":"app.css"}}');
            file_put_contents("$path/theme.json", '{"id":"harbor","api":"1.2"}');
            $payload = ['action' => 'activate', 'key' => 'harbor'];
            $this->post('/admin/themes', $payload)->assertSessionHasErrors('theme');
            file_put_contents("$path/theme.json", '{"id":"harbor","api":"1.4"}');
            touch("$path/app.js");
            touch("$path/app.css");
            $this->post('/admin/themes', $payload)->assertSessionHasErrors('theme');
            $this->assertSame('default', app(Themes::class)->active());
            file_put_contents("$path/theme.json", '{"id":"harbor","api":"1.1"}');
            $this->post('/admin/themes', $payload)->assertSessionHasNoErrors();
            $this->assertSame('harbor', app(Themes::class)->active());
            $this->assertTrue(AuditLog::where('action', 'theme.activate')->exists());
            $this->post('/admin/themes', ['action' => 'activate', 'key' => '../invalid'])->assertSessionHasErrors('theme');
            $this->assertSame('harbor', PanelSettings::theme());
            config(['proxmotion.force_default' => true]);
            $this->assertSame('default', app(Themes::class)->active());
            config(['proxmotion.force_default' => false]);
            unlink("$path/app.js");
            $this->assertSame('default', app(Themes::class)->active());
            $this->post('/admin/themes', ['action' => 'activate', 'key' => 'default'])->assertSessionHasNoErrors();
            $this->assertSame('default', PanelSettings::theme());
        } finally {
            $this->app->usePublicPath($original);
            File::deleteDirectory($tmp);
        }
    }

    public function test_only_a_reviewed_rebuild_of_an_incompatible_version_can_replace_it(): void
    {
        $id = 'lagoon-'.bin2hex(random_bytes(6));
        $key = $id.'@1.0.0';
        $keys = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($keys));
        config(['proxmotion.theme_keys' => ['studio' => $public, 'another' => $public], 'proxmotion.version' => 'old']);
        $path = tempnam(sys_get_temp_dir(), 'theme');
        $file = fn () => new UploadedFile($path, 'theme.zip', null, null, true);
        $build = function (string $publisher) use ($id, $keys, $path): string {
            $manifest = json_encode(['format' => 1, 'name' => 'Lagoon', 'id' => $id, 'version' => '1.0.0', 'panel' => config('proxmotion.version'), 'api' => ThemeBuild::API, 'publisher' => $publisher, 'files' => ['app.js' => hash('sha256', 'ok')], 'script' => 'app.js', 'styles' => []], JSON_THROW_ON_ERROR);
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            $zip->addFromString('package.json', $manifest);
            $zip->addFromString('package.sig', base64_encode(sodium_crypto_sign_detached($manifest, sodium_crypto_sign_secretkey($keys))));
            $zip->addFromString('app.js', 'ok');
            $zip->close();

            return hash('sha256', $manifest);
        };
        try {
            $old = $build('studio');
            // A restore may keep the database selection but lose its package directory.
            PanelSettings::selectTheme($key);
            $this->assertSame('default', app(Themes::class)->active());
            $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])->assertSessionHasNoErrors();
            $this->assertSame($key, PanelSettings::theme());
            $this->post('/admin/themes', ['action' => 'install', 'package' => $file(), 'trusted' => true, 'digest' => $old])->assertSessionHasNoErrors();
            $this->assertSame('default', PanelSettings::theme());
            $this->assertSame('default', app(Themes::class)->active());
            $this->post('/admin/themes', ['action' => 'activate', 'key' => $key])->assertSessionHasNoErrors();
            $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])->assertSessionHasErrors('theme');
            $version = app(HandleInertiaRequests::class)->version(request());
            config(['proxmotion.version' => 'new']);
            $this->assertSame('default', app(Themes::class)->active());
            $build('another');
            $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])->assertSessionHasErrors('theme');
            $new = $build('studio');
            $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])->assertSessionHas('themeInspection.replaces', $old);
            $install = ['action' => 'install', 'trusted' => true, 'digest' => $new];
            foreach ([null, $new] as $stale) {
                $this->post('/admin/themes', $install + ['package' => $file(), 'replaces' => $stale])->assertSessionHasErrors('theme');
                $this->assertSame($key, PanelSettings::theme());
                $this->assertSame($old, hash_file('sha256', app(ThemePackages::class)->root()."/$key/package.json"));
            }
            $this->post('/admin/themes', $install + ['package' => $file(), 'replaces' => $old])->assertSessionHasNoErrors();
            $this->assertSame('default', PanelSettings::theme());
            $this->post('/admin/themes', ['action' => 'activate', 'key' => $key])->assertSessionHasNoErrors();
            $this->assertSame($key, app(Themes::class)->active());
            $this->assertNotSame($version, app(HandleInertiaRequests::class)->version(request()));
        } finally {
            File::deleteDirectory(app(ThemePackages::class)->root().'/'.$key);
            unlink($path);
        }
    }

    /** A package takes no SVG, so a theme that extends one with an SVG of its own could not be packed. */
    public function test_the_bundled_themes_embed_their_svgs(): void
    {
        foreach (File::allFiles(base_path('themes')) as $file) {
            if ($file->getExtension() === 'css') {
                $this->assertDoesNotMatchRegularExpression("/\\.svg['\")]/", $file->getContents(), $file->getRelativePathname());
            }
        }
    }

    public function test_signed_packages_install_inactive_and_can_be_updated_rolled_back_and_removed(): void
    {
        $keys = sodium_crypto_sign_keypair();
        $trusted = ['fixture' => base64_encode(sodium_crypto_sign_publickey($keys))];
        config(['proxmotion.theme_keys' => $trusted, 'proxmotion.theme_feed' => 'https://example.test/feed']);
        $id = 'coast-'.bin2hex(random_bytes(6));
        $preview = "\x89PNG\r\n\x1a\nfixture";
        $one = $id.'@1.0.0';
        $two = $id.'@2.0.0';
        $path = tempnam(sys_get_temp_dir(), 'theme');
        try {
            foreach (['1.0.0', '2.0.0'] as $version) {
                $file = fn () => new UploadedFile($path, $version === '1.0.0' ? 'demo.zip' : 'demo.proxtheme', null, null, true);
                $manifest = json_encode(['format' => 1, 'name' => 'Coast', 'id' => $id, 'version' => $version, 'panel' => config('proxmotion.version'), 'api' => ThemeBuild::API, 'publisher' => 'fixture', 'files' => ['assets/app.js' => hash('sha256', 'ok'), 'preview.png' => hash('sha256', $preview)], 'script' => 'assets/app.js', 'styles' => []], JSON_THROW_ON_ERROR);
                $signature = base64_encode(sodium_crypto_sign_detached($manifest, sodium_crypto_sign_secretkey($keys)));
                if ($version === '2.0.0') {
                    $middle = str_replace('2.0.0', '1.5.0', $manifest);
                    $rollback = ['manifest' => $middle, 'signature' => base64_encode(sodium_crypto_sign_detached($middle, sodium_crypto_sign_secretkey($keys)))];
                    Http::fake(['*' => fn () => Http::response([['manifest' => '{}', 'signature' => 'invalid'], ['manifest' => $manifest, 'signature' => $signature], $rollback])]);
                    $this->post('/admin/themes', ['action' => 'updates'])->assertSessionHas('themeUpdates.0.version', '2.0.0');
                }
                $zip = new ZipArchive;
                $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
                $zip->addFromString('package.json', $manifest);
                $zip->addFromString('package.sig', $signature);
                $zip->addFromString('preview.png', $preview);
                $zip->addFromString('assets/app.js', 'bad');
                $zip->close();
                $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])->assertSessionHasErrors('theme');
                $zip->open($path);
                $zip->addFromString('assets/app.js', 'ok');
                $zip->close();
                // A trusted signature cannot override either compatibility boundary.
                if ($version === '1.0.0') {
                    foreach ([['api' => '1.4'], ['api' => '2.0'], ['panel' => 'incompatible'], ['settings' => [['key' => 'radius', 'cssVar' => '--a;}']]]] as $change) {
                        $wrong = json_encode(array_replace(json_decode($manifest, true, 16, JSON_THROW_ON_ERROR), $change), JSON_THROW_ON_ERROR);
                        $zip->open($path);
                        $zip->addFromString('package.json', $wrong);
                        $zip->addFromString('package.sig', base64_encode(sodium_crypto_sign_detached($wrong, sodium_crypto_sign_secretkey($keys))));
                        $zip->close();
                        $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])->assertSessionHasErrors('theme');
                    }
                    $zip->open($path);
                    $zip->addFromString('package.json', $manifest);
                    $zip->addFromString('package.sig', $signature);
                    $zip->close();
                }
                $broken = storage_path('app/private/themes/'.$id.'@9.0.0');
                File::ensureDirectoryExists($broken);
                try {
                    $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])->assertSessionHasErrors('theme');
                } finally {
                    File::deleteDirectory($broken);
                }
                $digest = hash('sha256', $manifest);
                $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])->assertSessionHas('themeInspection.digest', $digest);
                $this->post('/admin/themes', ['action' => 'install', 'package' => $file(), 'digest' => $digest])->assertSessionHasErrors('trusted');
                $this->post('/admin/themes', ['action' => 'install', 'package' => $file(), 'digest' => $digest, 'trusted' => true])->assertSessionHasNoErrors();
                $this->assertSame($version === '1.0.0' ? 'default' : $one, app(Themes::class)->active());
                $previewUrl = "/theme-previews/$id/$version/$digest/preview.png";
                $this->get('/admin/themes')->assertInertia(fn (Assert $page) => $page
                    ->where('manage.themes', fn ($items) => $items->firstWhere('key', $id.'@'.$version)['preview'] === $previewUrl));
                $this->get($previewUrl)->assertOk()
                    ->assertHeader('Content-Type', 'image/png')
                    ->assertHeader('Cache-Control', 'immutable, max-age=31536000, private');
                $this->get("/theme-assets/$id/$version/$digest/preview.png")->assertNotFound();
                $this->get("/theme-assets/$id/$version/$digest/assets/app.js")->assertNotFound()->assertDontSee('data-page');
                if ($version === '1.0.0') {
                    $personal = "/theme-assets/personal/$id/$version/$digest/assets/app.js";
                    $this->get($personal)->assertNotFound();
                    $this->put('/settings/appearance/theme', ['theme' => $id.'@'.$version])->assertSessionHasNoErrors();
                    $this->get('/settings/appearance')->assertSee($personal, false);
                    $this->get($personal)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
                    $this->get("/theme-assets/$id/$version/$digest/assets/app.js")->assertNotFound();
                    auth()->logout();
                    $this->get($personal)->assertNotFound();
                    $this->actingAs($this->admin)->put('/settings/appearance/theme', ['theme' => null])->assertSessionHasNoErrors();
                }
                $this->post('/admin/themes', ['action' => 'activate', 'key' => $id.'@'.$version])->assertSessionHasNoErrors();
                $this->get('/settings/appearance')->assertSee("/theme-assets/$id/$version/$digest/assets/app.js", false);
                $this->get('/admin/themes')->assertOk()
                    ->assertDontSee("/theme-assets/$id/$version/$digest/assets/app.js", false)
                    ->assertInertia(fn (Assert $page) => $page->component('admin/themes/Index'));
                auth()->logout();
                $this->get($previewUrl)->assertRedirect(route('login'));
                $asset = "/theme-assets/$id/$version/$digest/assets/app.js";
                $this->get(route('login'))->assertOk()->assertSee($asset, false);
                $this->withSession(['login.id' => $this->admin->id])->get('/two-factor-challenge')->assertOk()->assertSee($asset, false);
                $this->get(route('console.show', Server::factory()->create()))->assertOk()->assertSee($asset, false);
                $this->get("/theme-assets/$id/$version/$digest/assets/app.js")->assertOk()->assertHeader('X-RateLimit-Limit', '240')->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
                $this->get("/theme-assets/$id/$version/$digest/package.json")->assertNotFound();
                $wrongDigest = str_repeat('0', 64);
                $this->get("/theme-assets/$id/$version/$wrongDigest/assets/app.js")->assertNotFound();
                $this->actingAs($this->admin);
            }
            $this->post('/admin/themes', ['action' => 'updates'])->assertSessionHas('themeUpdates', []);
            $entry = storage_path('app/private/themes/'.$two.'/assets/app.js');
            file_put_contents($entry, 'corrupted');
            $this->assertSame('default', app(Themes::class)->active());
            file_put_contents($entry, 'ok');
            $this->post('/admin/themes', ['action' => 'activate', 'key' => $one])->assertSessionHasNoErrors();
            $this->post('/admin/themes', ['action' => 'remove', 'key' => $one])->assertSessionHasErrors('theme');
            $this->put('/settings/appearance/theme', ['theme' => $two])->assertSessionHasNoErrors();
            $this->get('/admin/themes')->assertInertia(fn (Assert $page) => $page
                ->where('manage.themes', fn ($items) => $items->firstWhere('key', $two)['affectedUsers'] === 1));
            $this->post('/admin/themes', ['action' => 'remove', 'key' => $two])->assertSessionHasNoErrors();
            $this->assertNull($this->admin->refresh()->theme);

            // A publisher may reinstall the same version after removing it. Its assets get new URLs.
            $replacement = str_replace(hash('sha256', 'ok'), hash('sha256', 'updated'), $manifest);
            $replacementDigest = hash('sha256', $replacement);
            $zip->open($path);
            $zip->addFromString('package.json', $replacement);
            $zip->addFromString('package.sig', base64_encode(sodium_crypto_sign_detached($replacement, sodium_crypto_sign_secretkey($keys))));
            $zip->addFromString('assets/app.js', 'updated');
            $zip->close();
            $this->post('/admin/themes', ['action' => 'install', 'package' => $file(), 'digest' => $replacementDigest, 'trusted' => true])->assertSessionHasNoErrors();
            $this->post('/admin/themes', ['action' => 'activate', 'key' => $two])->assertSessionHasNoErrors();
            $this->get($asset)->assertNotFound();
            $this->get("/theme-assets/$id/2.0.0/$replacementDigest/assets/app.js")->assertOk();
            $this->post('/admin/themes', ['action' => 'activate', 'key' => $one])->assertSessionHasNoErrors();
            config(['proxmotion.theme_keys' => []]);
            $this->assertSame('default', app(Themes::class)->active());
            $this->get("/theme-assets/$id/1.0.0/assets/app.js")->assertNotFound();
            $this->post('/admin/themes', ['action' => 'activate', 'key' => 'default'])->assertSessionHasNoErrors();
            $this->post('/admin/themes', ['action' => 'remove', 'key' => $one])->assertSessionHasNoErrors();
            $this->assertDirectoryDoesNotExist(storage_path('app/private/themes/'.$one));
        } finally {
            unlink($path);
            foreach ([$one, $two] as $key) {
                File::deleteDirectory(storage_path('app/private/themes/'.$key));
            }
        }
    }
}
