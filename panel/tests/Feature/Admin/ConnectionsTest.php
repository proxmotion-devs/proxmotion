<?php

namespace Tests\Feature\Admin;

use App\Domain\PanelBackups\PanelBackupStore;
use App\Domain\Settings\Connections;
use App\Domain\Settings\PanelMail;
use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use League\Flysystem\UnableToWriteFile;
use Mockery;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\TestCase;

/** The mail server and backup targets set up in the panel (docs/adr/0081). */
class ConnectionsTest extends TestCase
{
    use RefreshDatabase;

    private const array MAIL = [
        'mailer' => 'smtp', 'host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'starttls',
        'username' => 'panel', 'password' => 'first-secret', 'from_address' => 'panel@example.com', 'from_name' => 'Hosting',
    ];

    // An address of its own: nothing is looked up.
    private const array SFTP = [
        'host' => '192.0.2.10', 'port' => 22, 'username' => 'backup', 'password' => 'sftp-secret', 'private_key' => '',
        'root' => '/srv/panel', 'host_fingerprint' => 'SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
    ];

    private const array S3 = [
        'endpoint' => 'https://192.0.2.20:9000', 'region' => 'us-east-1', 'bucket' => 'panel-backups', 'prefix' => 'proxmotion',
        'key' => 'access', 'secret' => 's3-secret', 'path_style' => true,
    ];

    private function owner(): static
    {
        return $this->actingAs(User::factory()->withTwoFactor()->create())->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    /** @param array<string, mixed> $values */
    private function put_(string $connection, array $values): TestResponse
    {
        return $this->put(route('admin.settings.connections.update', $connection), $values);
    }

    public function test_only_owners_open_and_change_connections_after_confirming_the_password(): void
    {
        $manager = User::factory()->withPermissions([Permission::SettingsView, Permission::SettingsManage])->withTwoFactor()->create();
        $this->actingAs($manager)->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $url = route('admin.settings.connections.edit', 'mail');

        $this->get($url)->assertForbidden();
        $this->put_('mail', self::MAIL)->assertForbidden();
        $this->delete(route('admin.settings.connections.destroy', 'mail'))->assertForbidden();
        $this->post(route('admin.settings.connections.test', 's3'))->assertForbidden();

        $this->actingAs(User::factory()->withTwoFactor()->create())->withSession(['auth.password_confirmed_at' => 0]);
        $this->get($url)->assertRedirect(route('password.confirm'));
        $this->put_('mail', self::MAIL)->assertRedirect(route('password.confirm'));
        $this->assertNull(PanelSettings::connection('mail'));
    }

    public function test_a_saved_mail_server_is_used_and_its_password_never_shown(): void
    {
        $this->owner()->put_('mail', self::MAIL)->assertSessionHasNoErrors();

        $stored = (string) DB::table('settings')->where('key', 'connection_mail')->value('value');
        $this->assertStringNotContainsString('first-secret', $stored);
        $this->assertStringNotContainsString('smtp.example.com', $stored);

        $page = $this->get(route('admin.settings.connections.edit', 'mail'))->assertOk();
        $page->assertInertia(fn (Assert $page) => $page->component('admin/settings/Connection')
            ->where('source', 'panel')->where('values.host', 'smtp.example.com')->missing('values.password')->where('secrets', ['password']));
        $this->assertStringNotContainsString('first-secret', (string) $page->getContent());

        $this->assertSame('smtp', PanelMail::mailer());
        $this->assertSame('panel@example.com', config('mail.from.address'));
        $transport = app(MailManager::class)->mailer()->getSymfonyTransport();
        $this->assertInstanceOf(EsmtpTransport::class, $transport);
        $this->assertSame('smtp.example.com', $transport->getStream()->getHost());
        $this->assertTrue($transport->isTlsRequired());
        $this->assertSame('first-secret', $transport->getPassword());

        $log = AuditLog::query()->where('action', 'settings.connection_saved')->sole();
        $this->assertStringNotContainsString('first-secret', (string) json_encode($log->properties));
        $this->assertSame('changed', $log->properties['changes']['password']);
    }

    public function test_a_worker_follows_a_change_and_env_comes_back(): void
    {
        config(['mail.default' => 'log', 'mail.from' => ['address' => 'env@example.com', 'name' => 'Env']]);
        $this->owner();
        Connections::save('mail', self::MAIL);
        PanelMail::apply();
        $first = app(MailManager::class)->mailer();

        Connections::save('mail', [...self::MAIL, 'host' => 'other.example.com', 'encryption' => 'tls', 'port' => 465]);
        PanelMail::apply();
        $second = app(MailManager::class)->mailer();
        $this->assertNotSame($first, $second);
        $this->assertSame('other.example.com', $second->getSymfonyTransport()->getStream()->getHost());
        $this->assertTrue($second->getSymfonyTransport()->getStream()->isTLS());
        PanelMail::apply();
        $this->assertSame($second, app(MailManager::class)->mailer());

        $this->delete(route('admin.settings.connections.destroy', 'mail'))->assertSessionHasNoErrors();
        $this->assertSame('log', PanelMail::mailer());
        $this->assertSame('env@example.com', config('mail.from.address'));
        $this->assertSame('env', Connections::source('mail'));
    }

    public function test_a_saved_password_never_goes_to_another_server(): void
    {
        $this->owner()->put_('mail', self::MAIL)->assertSessionHasNoErrors();

        // Unchanged server and account: an empty field keeps it.
        $this->put_('mail', [...self::MAIL, 'password' => '', 'from_name' => 'New'])->assertSessionHasNoErrors();
        $this->assertSame('first-secret', Connections::saved('mail')['password'] ?? null);

        foreach (['host' => 'evil.example.com', 'port' => 2525, 'encryption' => 'auto', 'username' => 'other'] as $field => $value) {
            $this->put_('mail', [...self::MAIL, 'password' => '', $field => $value])->assertSessionHasErrors('password');
        }

        $this->assertSame('smtp.example.com', Connections::saved('mail')['host'] ?? null);

        // A server that needs no sign-in forgets the password.
        $this->put_('mail', [...self::MAIL, 'host' => 'relay.example.com', 'username' => '', 'password' => ''])->assertSessionHasNoErrors();
        $this->assertNull(Connections::saved('mail')['password'] ?? null);
    }

    public function test_invalid_connections_are_refused(): void
    {
        $this->owner();

        foreach ([['host' => 'bad host'], ['port' => 0], ['encryption' => 'none'], ['mailer' => 'ses'], ['from_address' => ''], ['password' => '']] as $change) {
            $this->put_('mail', [...self::MAIL, ...$change])->assertSessionHasErrors(array_key_first($change));
        }

        foreach ([['host' => '127.0.0.1'], ['host' => '169.254.169.254'], ['root' => '../etc'], ['host_fingerprint' => 'nonsense'], ['private_key' => 'not a key'], ['password' => '']] as $change) {
            $this->put_('sftp', [...self::SFTP, ...$change])->assertSessionHasErrors(array_key_first($change));
        }

        foreach ([['endpoint' => 'http://192.0.2.20'], ['endpoint' => 'https://127.0.0.1'], ['bucket' => 'No'], ['secret' => '']] as $change) {
            $this->put_('s3', [...self::S3, ...$change])->assertSessionHasErrors(array_key_first($change));
        }

        $this->put(route('admin.settings.connections.update', 'mail'), ['mailer' => 'log'])->assertSessionHasNoErrors();
        $this->assertSame('log', PanelMail::mailer());
        $this->assertSame(['mail'], array_values(array_filter(array_keys(Connections::FIELDS), fn (string $name) => PanelSettings::connection($name) !== null)));
    }

    public function test_backup_targets_saved_in_the_panel_replace_those_of_env(): void
    {
        config(['proxmotion.panel_backups.s3' => ['bucket' => 'from-env', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1', 'endpoint' => null, 'prefix' => '', 'path_style' => true]]);
        $store = app(PanelBackupStore::class);
        $this->assertSame(['s3'], $store->configured());

        $this->owner()->put_('sftp', self::SFTP)->assertSessionHasNoErrors();
        $this->put_('s3', self::S3)->assertSessionHasNoErrors();
        $this->assertSame(['s3', 'sftp'], $store->configured());

        $store->disk('sftp');
        $this->assertSame('192.0.2.10', config('filesystems.disks.panel-backup-sftp.host'));
        $this->assertSame(substr(self::SFTP['host_fingerprint'], 7), config('filesystems.disks.panel-backup-sftp.hostFingerprint'));
        $store->disk('s3');
        $this->assertSame('panel-backups', config('filesystems.disks.panel-backup-s3.bucket'));

        // A worker builds the disk again after a change.
        $this->put_('s3', [...self::S3, 'secret' => '', 'prefix' => 'other'])->assertSessionHasNoErrors();
        $store->disk('s3');
        $this->assertSame('other', config('filesystems.disks.panel-backup-s3.root'));
        $this->assertSame('s3-secret', config('filesystems.disks.panel-backup-s3.secret'));

        $this->delete(route('admin.settings.connections.destroy', 's3'));
        $store->disk('s3');
        $this->assertSame('from-env', config('filesystems.disks.panel-backup-s3.bucket'));
    }

    public function test_a_backup_is_fetched_without_a_database(): void
    {
        config([
            'proxmotion.panel_backups.directory' => $directory = sys_get_temp_dir().'/pmx-fetch-'.uniqid(),
            'proxmotion.panel_backups.s3' => ['bucket' => 'from-env', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1', 'endpoint' => null, 'prefix' => '', 'path_style' => true],
        ]);
        $name = 'proxmotion-20261201T000000Z-0b9d7e52-7d0c-4c4e-9a53-3a4b0c9f1d2e.pmxbackup';
        Storage::fake('panel-backup-s3')->put($name, 'archive');
        PanelSettings::flush();
        Schema::drop('settings');

        $this->artisan('panel-backups:fetch', ['target' => 's3', 'name' => $name])->assertSuccessful();
        $this->assertSame('archive', file_get_contents($directory.'/'.$name));
        File::deleteDirectory($directory);
    }

    public function test_only_owners_change_the_clock_and_the_session_lifetime(): void
    {
        $manager = User::factory()->withPermissions([Permission::SettingsView, Permission::SettingsManage])->withTwoFactor()->create();
        $general = collect(PanelSettings::CATEGORIES['general'])->mapWithKeys(fn (string $key) => [$key => PanelSettings::get($key)])
            ->put('time_sources', implode("\n", PanelSettings::get('time_sources')))->all();
        $security = ['panel_networks' => '', 'protected_networks' => '', 'session_lifetime_minutes' => PanelSettings::get('session_lifetime_minutes')];
        $this->actingAs($manager);

        $this->put('/admin/settings/general', [...$general, 'time_sources' => "https://a.evil.example\nhttps://b.evil.example"])->assertSessionHasErrors('time_sources');
        $this->put('/admin/settings/general', [...$general, 'internet_time' => false])->assertSessionHasErrors('internet_time');
        $this->put('/admin/settings/security', [...$security, 'session_lifetime_minutes' => 9000])->assertSessionHasErrors('session_lifetime_minutes');
        $this->put('/admin/settings/general', [...$general, 'timezone' => 'Europe/Berlin'])->assertSessionHasNoErrors();
        $this->put('/admin/settings/security', $security)->assertSessionHasNoErrors();
        $this->assertSame('Europe/Berlin', PanelSettings::get('timezone'));
        $this->assertSame(PanelSettings::OWNERS_ONLY, array_values(array_intersect(PanelSettings::OWNERS_ONLY, PanelSettings::unsaved())));

        // Switched off, sources of .env that would be refused do not stand in the way.
        config(['proxmotion.time.sources' => ['https://one.example.com/']]);
        $this->owner()->put('/admin/settings/general', [...$general, 'internet_time' => false, 'time_sources' => 'https://one.example.com/'])->assertSessionHasNoErrors();
        $this->assertFalse(PanelSettings::get('internet_time'));
        $this->put('/admin/settings/general', [...$general, 'internet_time' => true, 'time_sources' => 'https://one.example.com/'])->assertSessionHasErrors('time_sources');
    }

    public function test_a_target_is_tested_from_the_page(): void
    {
        $this->owner()->put_('s3', self::S3);
        Storage::fake('panel-backup-s3');

        $this->post(route('admin.settings.connections.test', 's3'))->assertInertiaFlash('toast.type', 'success');
        $this->post(route('admin.settings.connections.test', 'sftp'))->assertInertiaFlash('toast.type', 'error');
        $this->post(route('admin.settings.connections.test', 'mail'))->assertNotFound();
    }

    public function test_a_missing_sftp_folder_is_named(): void
    {
        $this->owner()->put_('sftp', self::SFTP);
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('put')->andThrow(UnableToWriteFile::atLocation('x', 'not able to write the file'));
        $disk->shouldReceive('directoryExists')->with('')->andReturn(false, true);
        Storage::set('panel-backup-sftp', $disk);
        $store = app(PanelBackupStore::class);

        $this->assertSame('The folder :folder does not exist on the SFTP server, or this account cannot open it.', $store->test('sftp')['key'] ?? null);
        $this->assertSame('The target could not be reached: :error', $store->test('sftp')['key'] ?? null);
    }

    public function test_what_another_app_key_encrypted_is_not_used(): void
    {
        DB::table('settings')->insert(['key' => 'connection_mail', 'value' => json_encode('nonsense'), 'updated_at' => now()]);
        PanelSettings::flush();
        config(['mail.default' => 'log']);

        $this->assertSame('log', PanelMail::mailer());
        $this->assertSame('unreadable', Connections::source('mail'));
        $this->owner()->get(route('admin.settings.connections.edit', 'mail'))->assertInertia(fn (Assert $page) => $page->where('source', 'unreadable'));
        $this->put_('mail', self::MAIL)->assertSessionHasNoErrors();
        $this->assertSame('smtp', PanelMail::mailer());
    }

    public function test_the_session_lifetime_follows_the_panel(): void
    {
        PanelSettings::save(['session_lifetime_minutes' => 30]);
        $cookie = $this->get(route('login'))->assertOk()->getCookie((string) config('session.cookie'), false);

        $this->assertSame(30, Config::get('session.lifetime'));
        $this->assertNotNull($cookie);
        $this->assertEqualsWithDelta(1800, $cookie->getMaxAge(), 5);
    }
}
