<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Settings\PanelSettings;
use App\Domain\Settings\Themes;
use App\Models\AuditLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use ZipArchive;

class ThemesTest extends AdminTestCase
{
    public function test_the_menu_and_both_routes_require_permission(): void
    {
        $this->get('/admin/themes')->assertOk()->assertInertia(fn (Assert $page) => $page->component('admin/Themes')->where('manageThemes', true)->where('active', 'default')->where('themes.0.key', 'default')->where('themes.1.key', 'harbor'));
        config(['proxmotion.theme_admins' => 'other']);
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
            file_put_contents("$path/theme.json", '{"id":"harbor","api":"1.0"}');
            file_put_contents("$path/manifest.json", '{"resources/js/app.ts":{"file":"app.js"},"resources/css/app.css":{"file":"app.css"}}');
            $payload = ['action' => 'activate', 'key' => 'harbor'];
            $this->post('/admin/themes', $payload)->assertSessionHasErrors('theme');
            touch("$path/app.js");
            touch("$path/app.css");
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

    public function test_signed_packages_install_inactive_and_can_be_updated_rolled_back_and_removed(): void
    {
        $keys = sodium_crypto_sign_keypair();
        $trusted = ['fixture' => base64_encode(sodium_crypto_sign_publickey($keys))];
        config(['proxmotion.theme_keys' => $trusted, 'proxmotion.theme_feed' => 'https://example.test/feed']);
        $id = 'coast-'.bin2hex(random_bytes(6));
        $one = $id.'@1.0.0';
        $two = $id.'@2.0.0';
        $path = tempnam(sys_get_temp_dir(), 'theme');
        $file = fn () => new UploadedFile($path, 'demo.proxtheme', null, null, true);
        try {
            foreach (['1.0.0', '2.0.0'] as $version) {
                $manifest = json_encode(['format' => 1, 'name' => 'Coast', 'id' => $id, 'version' => $version, 'panel' => config('proxmotion.version'), 'api' => '1.0', 'publisher' => 'fixture', 'files' => ['assets/app.js' => hash('sha256', 'ok')], 'script' => 'assets/app.js', 'styles' => []], JSON_THROW_ON_ERROR);
                $signature = base64_encode(sodium_crypto_sign_detached($manifest, sodium_crypto_sign_secretkey($keys)));
                if ($version === '2.0.0') {
                    Http::fake(['*' => Http::response([compact('manifest', 'signature')])]);
                    $this->post('/admin/themes', ['action' => 'updates'])->assertSessionHas('themeUpdates.0.version', '2.0.0');
                }
                $zip = new ZipArchive;
                $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
                $zip->addFromString('package.json', $manifest);
                $zip->addFromString('package.sig', $signature);
                $zip->addFromString('assets/app.js', 'bad');
                $zip->close();
                $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])->assertSessionHasErrors('theme');
                $zip->open($path);
                $zip->addFromString('assets/app.js', 'ok');
                $zip->close();
                $digest = hash('sha256', $manifest);
                $this->post('/admin/themes', ['action' => 'inspect', 'package' => $file()])->assertSessionHas('themeInspection.digest', $digest);
                $this->post('/admin/themes', ['action' => 'install', 'package' => $file(), 'digest' => $digest])->assertSessionHasNoErrors();
                $this->assertSame($version === '1.0.0' ? 'default' : $one, app(Themes::class)->active());
                $this->post('/admin/themes', ['action' => 'activate', 'key' => $id.'@'.$version])->assertSessionHasNoErrors();
                $this->get('/admin/themes')->assertSee("/theme-assets/$id/$version/assets/app.js", false);
                $this->get("/theme-assets/$id/$version/assets/app.js")->assertOk();
                $this->get("/theme-assets/$id/$version/package.json")->assertNotFound();
            }
            $this->post('/admin/themes', ['action' => 'activate', 'key' => $one])->assertSessionHasNoErrors();
            $this->post('/admin/themes', ['action' => 'remove', 'key' => $one])->assertSessionHasErrors('theme');
            $this->post('/admin/themes', ['action' => 'remove', 'key' => $two])->assertSessionHasNoErrors();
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
