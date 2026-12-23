<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Domain\Settings\PanelSettings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** The address customers download backups from (docs/adr/0086). */
final class DownloadAddressTest extends TestCase
{
    use RefreshDatabase;

    private const string MIRROR = 'https://mirror.example.com';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://panel.example.com']);
    }

    public function test_it_serves_nothing_but_downloads(): void
    {
        $this->get(self::MIRROR.'/login')->assertOk();
        PanelSettings::save(['download_url' => self::MIRROR]);

        foreach (['/', '/login', '/admin/servers', '/api/v1/status', '/up', '/internal/console', '/branding/x', '/00000000-0000-4000-8000-000000000000', '/index.php/login'] as $path) {
            $this->get(self::MIRROR.$path)->assertNotFound()->assertContent('Not found.');
            $this->post(self::MIRROR.$path)->assertNotFound();
        }

        $this->get('https://MIRROR.example.com/login')->assertNotFound();
        $this->get('https://mirror.example.com./login')->assertNotFound();
        $this->get('https://panel.example.com/login')->assertOk();
    }

    public function test_a_link_keeps_its_signature_on_both_addresses(): void
    {
        PanelSettings::save(['download_url' => self::MIRROR, 'panel_networks' => ['203.0.113.0/24']]);
        $path = '/00000000-0000-4000-8000-000000000000/00000000-0000-4000-8000-000000000001';
        $link = URL::temporarySignedRoute('backup.download', 60, ['server' => substr($path, 1, 36), 'backup' => substr($path, 38), 'nonce' => 'abc'], absolute: false);

        // 416 comes after the signature, 403 before it.
        foreach ([self::MIRROR, 'https://panel.example.com'] as $address) {
            $this->get($address.$link, ['Range' => 'bytes=0-'])->assertStatus(416);
            $this->get($address.str_replace('000001?', '000002?', $link), ['Range' => 'bytes=0-'])->assertForbidden();
            $this->get($address.$path)->assertForbidden();
        }
    }

    public function test_only_another_host_name_is_taken(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());
        $settings = PanelSettings::all();

        foreach (['http://mirror.example.com', 'https://mirror.example.com/backups', 'https://user@mirror.example.com', 'mirror.example.com', 'https://PANEL.example.com:8443', 'https://panel.example.com.'] as $url) {
            $this->from('https://panel.example.com/admin/settings/backups')->put('https://panel.example.com/admin/settings/backups', ['download_url' => $url] + $settings)->assertSessionHasErrors('download_url');
        }

        // APP_URL says another name than the one in use.
        config(['app.url' => 'https://192.0.2.10']);
        $this->put('https://panel.example.com/admin/settings/backups', ['download_url' => 'https://panel.example.com'] + $settings)->assertSessionHasErrors('download_url');
        $this->assertNull(PanelSettings::get('download_url'));
    }
}
