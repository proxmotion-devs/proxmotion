<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use App\Domain\Extensions\ExtensionCatalog;
use App\Domain\Extensions\Extensions;
use App\Domain\Extensions\ModuleFiles;
use App\Domain\Installation\ComponentFeed;
use App\Models\AuditLog;
use App\Models\Extension;
use App\Models\ExtensionPublisher;
use App\Models\User;
use App\Support\Ssh\Signature;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Whose packages run, and the signed catalog (docs/adr/0109 §10). */
class ExtensionTrustTest extends ExtensionTestCase
{
    private const string PACKAGE = 'https://github.com/example/sample/releases/download/v1/sample.proxext';

    private const array ENTRY = ['id' => 'a-b', 'name' => 'A', 'publisher' => 'example', 'category' => 'other', 'description' => ['en' => 'x'],
        'versions' => [['version' => '1.0.0', 'digest' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'url' => self::PACKAGE]]];

    /** @var array<string, string|null> what GitHub answers by address */
    private array $assets = [];

    protected function setUp(): void
    {
        parent::setUp();
        $public = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(str_repeat('c', 32)));
        config(['proxmotion.extension_catalog_key' => base64_encode(Signature::pack('ssh-ed25519').Signature::pack($public)), 'proxmotion.extension_catalog' => true]);
        $this->app->bind(ComponentFeed::class, fn () => new class(fn (string $url): ?string => array_key_exists($url, $this->assets) ? $this->assets[$url] : throw new RuntimeException) extends ComponentFeed
        {
            public function __construct(private readonly \Closure $answer)
            {
                parent::__construct();
            }

            public function asset(string $url, int $limit, float $seconds = 5): ?string
            {
                return ($this->answer)($url);
            }
        });
    }

    private static function key(string $seed = 'k'): string
    {
        return base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(str_repeat($seed, 32))));
    }

    /** As `ssh-keygen -Y sign` writes it. */
    private static function sign(string $message, string $namespace = ExtensionCatalog::NAMESPACE, string $seed = 'c'): string
    {
        $pair = sodium_crypto_sign_seed_keypair(str_repeat($seed, 32));
        $signed = 'SSHSIG'.Signature::pack($namespace).Signature::pack('').Signature::pack('sha512').Signature::pack(hash('sha512', $message, true));
        $blob = 'SSHSIG'.pack('N', 1).Signature::pack(Signature::pack('ssh-ed25519').Signature::pack(sodium_crypto_sign_publickey($pair)))
            .Signature::pack($namespace).Signature::pack('').Signature::pack('sha512')
            .Signature::pack(Signature::pack('ssh-ed25519').Signature::pack(sodium_crypto_sign_detached($signed, sodium_crypto_sign_secretkey($pair))));

        return "-----BEGIN SSH SIGNATURE-----\n".chunk_split(base64_encode($blob), 70, "\n")."-----END SSH SIGNATURE-----\n";
    }

    /** @param array<string, mixed> $changes */
    private function publish(array $changes = [], ?string $signature = null): void
    {
        $content = json_encode([...['format' => 1, 'issued' => '2027-02-12T10:00:00Z', 'publishers' => [], 'extensions' => [], 'revoked' => []], ...$changes], JSON_THROW_ON_ERROR);
        $url = 'https://github.com/proxmotion-devs/proxmotion/releases/download/extension-catalog/catalog.json';
        $this->assets[$url] = $content;
        $this->assets[$url.'.sig'] = $signature ?? self::sign($content);
        // Each request and command of a real panel starts with nothing remembered.
        $this->app->forgetInstance(ExtensionCatalog::class);
    }

    /** @return array<string, mixed> a catalog with the sample extension */
    private function listing(UploadedFile $file, string $version = '1.0.0'): array
    {
        $this->assets[self::PACKAGE] = File::get($file->getPathname());

        return ['publishers' => [['name' => 'example', 'key' => self::key()]], 'extensions' => [['id' => 'sample-sensors', 'name' => 'Sample sensors', 'publisher' => 'example',
            'category' => 'hardware', 'description' => ['en' => 'Reads it.'], 'versions' => [['version' => $version, 'digest' => $this->digest($file), 'url' => self::PACKAGE, 'panel' => '>=1.1.0']]]]];
    }

    private function trust(UploadedFile $file): string
    {
        return $this->from(self::URL)->post(self::URL.'/inspect', ['package' => $file])->getSession()->get('extension_inspection')['trust'];
    }

    public function test_a_real_signature_of_ssh_keygen_is_understood(): void
    {
        // Made with: ssh-keygen -Y sign -f key -n proxmotion-extension-catalog catalog.json
        $file = __DIR__.'/../../Fixtures/extensions/catalog-signature.json';
        $made = json_decode(File::get($file), true);
        $this->assertTrue(Signature::verify($made['message'], $made['signature'], $made['key'], ExtensionCatalog::NAMESPACE));
        $this->assertFalse(Signature::verify($made['message'].' ', $made['signature'], $made['key'], ExtensionCatalog::NAMESPACE));
        $this->assertFalse(Signature::verify($made['message'], $made['signature'], $made['key'], 'proxmotion-release'));
        $this->assertFalse(Signature::verify($made['message'], $made['signature'], config('proxmotion.extension_catalog_key'), ExtensionCatalog::NAMESPACE));
        $this->assertFalse(Signature::verify($made['message'], 'x', $made['key'], ExtensionCatalog::NAMESPACE));
    }

    public function test_an_approved_extension_is_downloaded_and_installed_without_an_owner(): void
    {
        $this->publish($this->listing($this->package()));
        $this->signIn($this->manager());
        $this->post('/admin/extension-catalog')->assertRedirect();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('catalog.failed', false)->where('catalog.extensions.0.version', '1.0.0')
            ->where('catalog.extensions.0.installed', null)->where('owner', false)->where('publishers', []));

        $seen = $this->from(self::URL)->post(self::URL.'/inspect', ['listed' => 'sample-sensors@1.0.0'])->assertSessionHasNoErrors()->getSession()->get('extension_inspection');
        $this->assertSame(['approved', true], [$seen['trust'], $seen['allowed']]);
        $this->post(self::URL, ['listed' => 'sample-sensors@1.0.0', 'digest' => $seen['digest']])->assertSessionHasNoErrors();
        $this->assertSame('sample-sensors', Extension::query()->sole()->key);
        // That the package was approved trusts nothing else of its publisher.
        $this->assertNull(ExtensionPublisher::query()->sole()->trusted_at);
        $this->assertSame('verified', $this->trust($this->package(['version' => '1.5.0'])));
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('extensions.0.trust', 'approved')->where('catalog.extensions.0.installed', '1.0.0')->where('publishers.0.verified', true));

        // Another package than the approved one behind the same address.
        $this->assets[self::PACKAGE] = File::get($this->package(['version' => '1.0.0', 'name' => 'Changed'])->getPathname());
        $this->post(self::URL.'/inspect', ['listed' => 'sample-sensors@1.0.0'])->assertSessionHasErrors('package');
        $this->post(self::URL.'/inspect', ['listed' => 'sample-sensors@9.0.0'])->assertSessionHasErrors('package');
        $this->post(self::URL.'/inspect', ['listed' => '../x'])->assertSessionHasErrors('listed');
        $this->post(self::URL.'/inspect')->assertSessionHasErrors('package');
    }

    public function test_a_package_without_a_signature_needs_the_catalog(): void
    {
        $file = $this->package([], null);
        $objection = 'It is not signed, and the catalog does not list it.';
        $refused = function (UploadedFile $file) use ($objection): void {
            $seen = $this->from(self::URL)->post(self::URL.'/inspect', ['package' => $file])->getSession()->get('extension_inspection');
            $this->assertContains($objection, array_column($seen['objections'], 'key'));
            $this->post(self::URL, [...$this->update($file), 'from' => Extension::query()->exists() ? '1.0.0' : null])->assertSessionHasErrors('package');
        };
        // Not even an Owner can accept it.
        $refused($file);
        $this->assertSame(0, Extension::query()->count());

        $catalog = [...$this->listing($file), 'publishers' => [['name' => 'example']]];
        $this->publish($catalog);
        $this->artisan('extensions:catalog')->assertSuccessful();
        $this->signIn($this->manager());
        $seen = $this->from(self::URL)->post(self::URL.'/inspect', ['listed' => 'sample-sensors@1.0.0'])->assertSessionHasNoErrors()->getSession()->get('extension_inspection');
        $this->assertSame(['approved', true, [], null], [$seen['trust'], $seen['allowed'], $seen['objections'], $seen['details']['fingerprint']]);
        $this->post(self::URL, ['listed' => 'sample-sensors@1.0.0', 'digest' => $seen['digest']])->assertSessionHasNoErrors();
        $extension = Extension::query()->sole();
        $this->assertSame('', $extension->public_key);
        $this->assertSame(0, ExtensionPublisher::query()->count());
        // Its files are written again from the stored package and compared with the list.
        app(Extensions::class)->repair($extension);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('extensions.0.state', 'ready')->where('extensions.0.trust', 'approved'));

        // Neither an unlisted version nor one of a stranger's key replaces it.
        $this->signIn(User::factory()->withTwoFactor()->create());
        $refused($this->package(['version' => '1.1.0'], null));
        $this->post(self::URL, $this->update($this->package(['version' => '1.1.0'], 'x')))->assertSessionHasErrors('package');

        // The next version of the catalog does, and a digest can be revoked.
        $new = $this->package(['version' => '1.2.0'], null);
        $this->publish([...$this->listing($new, '1.2.0'), 'publishers' => [['name' => 'example']], 'issued' => '2027-02-13T10:00:00Z']);
        $this->artisan('extensions:catalog')->assertSuccessful();
        $this->post(self::URL, $this->update($new))->assertSessionHasNoErrors();
        $this->publish(['revoked' => [['digest' => $this->digest($new), 'reason' => ['en' => 'Broken.']]], 'issued' => '2027-02-14T10:00:00Z']);
        $this->artisan('extensions:catalog')->assertSuccessful();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('extensions.0.version', '1.2.0')->where('extensions.0.state', 'untrusted'));
    }

    public function test_the_catalog_offers_updates(): void
    {
        $this->install($this->package());
        $new = $this->package(['version' => '1.2.0', 'requests' => ['GET /redfish/v1/*', 'GET /new']]);
        $this->publish($this->listing($new, '1.2.0'));
        $this->artisan('extensions:catalog')->assertSuccessful();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('extensions.0.update', '1.2.0'));

        // It fits a panel the installed one does not.
        $this->assertSame(['installed' => 1, 'unfit' => ['Sample sensors' => '1.2.0']], app(Extensions::class)->unfitFor('2.0.0'));

        // It may do more than the installed one: that needs an agreement of its own.
        $entered = ['listed' => 'sample-sensors@1.2.0', 'digest' => $this->digest($new), 'from' => '1.0.0'];
        $this->post(self::URL, $entered)->assertSessionHasErrors(['package' => 'This version may send new requests or connects in another way. Agree to that first.']);
        $this->post(self::URL, [...$entered, 'expansion' => true, 'from' => '0.9.0'])->assertSessionHasErrors(['package' => 'Another version was installed meanwhile. Look at the package again.']);
        $this->post(self::URL, [...$entered, 'expansion' => true])->assertSessionHasNoErrors();
        $this->assertSame(['GET /new'], AuditLog::query()->where('action', 'extension.updated')->sole()->properties['new_requests']);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('extensions.0.update', null));
    }

    public function test_only_a_newer_list_with_the_right_signature_replaces_the_last_one(): void
    {
        $this->artisan('extensions:catalog')->assertFailed();
        $this->publish(['issued' => '2027-02-12T10:00:00Z', 'revoked' => [['key' => self::key(), 'reason' => ['en' => 'It leaks.', 'tr' => 'Sızdırıyor.']]]]);
        $this->artisan('extensions:catalog')->assertSuccessful();
        $this->assertSame('revoked', $this->trust($this->package()));

        $this->artisan('extensions:catalog')->assertSuccessful();
        // An older list, and another one of the same time.
        foreach (['2027-02-11T10:00:00Z', '2027-02-12T10:00:00Z'] as $issued) {
            $this->publish(['issued' => $issued]);
            $this->artisan('extensions:catalog')->assertFailed();
        }
        foreach ([self::sign('other'), self::sign((string) reset($this->assets), 'proxmotion-release'), self::sign((string) reset($this->assets), seed: 'd')] as $signature) {
            $this->publish(['issued' => '2027-02-13T10:00:00Z'], $signature);
            $this->artisan('extensions:catalog')->assertFailed();
        }
        $this->app->forgetInstance(ExtensionCatalog::class);
        $this->assertSame('revoked', $this->trust($this->package()));
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('catalog.failed', true));

        // What is stored counts only while its signature fits, and only when it is switched on.
        DB::table('extension_catalogs')->update(['signature' => 'x']);
        $this->assertSame('unknown', $this->trust($this->package()));
        config(['proxmotion.extension_catalog' => false]);
        $this->publish(['issued' => '2027-02-14T10:00:00Z']);
        $this->artisan('extensions:catalog')->assertFailed();
        $this->assertStringNotContainsString('02-14', (string) DB::table('extension_catalogs')->value('content'));
        $this->post('/admin/extension-catalog')->assertStatus(409);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('catalog.enabled', false));
    }

    public function test_what_is_revoked_or_no_longer_trusted_does_not_run(): void
    {
        $file = $this->package();
        $extension = $this->install($file);
        $device = $extension->devices()->make()->forceFill(['name' => 'Rack', 'host' => '192.0.2.10', 'port' => 443, 'settings' => ['chassis' => '1'], 'next_read_at' => now()]);
        $device->save();
        $publisher = ExtensionPublisher::query()->sole();
        $this->assertSame(['trusted_by' => auth()->id()], $publisher->only('trusted_by'));

        $this->put("/admin/extension-publishers/{$publisher->id}", ['trusted' => false])->assertSessionHasNoErrors();
        $this->artisan('extensions:collect')->assertSuccessful();
        $this->assertSame(['blocked', 'The extension may no longer run. Its page says why.'], [$device->refresh()->status, $device->error]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('extensions.0.state', 'untrusted')->where('extensions.0.problem.key', 'An Owner no longer trusts its publisher.'));
        $newer = $this->package(['version' => '1.1.0']);
        $this->post(self::URL, ['package' => $newer, 'digest' => $this->digest($newer), 'trusted' => true])->assertSessionHasErrors('package');

        $this->put("/admin/extension-publishers/{$publisher->id}", ['trusted' => true])->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('extensions.0.state', 'ready'));
        $this->publish(['revoked' => [['digest' => $this->digest($file), 'reason' => ['en' => 'It leaks.']]]]);
        $this->artisan('extensions:catalog')->assertSuccessful();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('extensions.0.state', 'untrusted')->where('extensions.0.problem.params.reason', 'It leaks.'));
        $this->assertSame(['extension_publisher.withdrawn', 'extension_publisher.trusted'], AuditLog::query()->where('action', 'like', 'extension_publisher.%')->orderBy('id')->pluck('action')->all());

        $this->signIn($this->manager());
        $this->put("/admin/extension-publishers/{$publisher->id}", ['trusted' => true])->assertForbidden();
    }

    public function test_revoking_a_module_removes_its_pages_routes_and_files(): void
    {
        File::ensureDirectoryExists($this->work.'/source/ui');
        File::put($this->work.'/source/ui/page.js', 'export default 1');
        $file = $this->package(['api' => '1.1', 'module' => [
            'permissions' => [], 'routes' => [['name' => 'index', 'method' => 'GET', 'path' => '/index']],
            'pages' => [['key' => 'main', 'path' => '/', 'title' => ['en' => 'Main'], 'entry' => 'ui/page.js', 'nav' => true]],
        ]]);
        $extension = $this->install($file);
        $base = '/admin/modules/'.$extension->key;
        $asset = route('module-files', [ModuleFiles::token($extension, auth()->user()), 'ui/page.js']);
        $this->get($asset)->assertOk();
        $this->publish(['revoked' => [['digest' => $this->digest($file), 'reason' => ['en' => 'Withdrawn.']]]]);
        $this->artisan('extensions:catalog')->assertSuccessful();
        foreach ([$base, $base.'/-/frame/main', $base.'/-/api/index', $asset] as $address) {
            $this->getJson($address)->assertNotFound();
        }
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('modules', []));
    }

    public function test_trust_given_back_is_no_more_than_before(): void
    {
        $this->publish($this->listing($file = $this->package()));
        $this->artisan('extensions:catalog');
        $this->post(self::URL, ['package' => $file, 'digest' => $this->digest($file)])->assertSessionHasNoErrors();
        $publisher = ExtensionPublisher::query()->sole();
        $this->put("/admin/extension-publishers/{$publisher->id}", ['trusted' => false]);
        $this->put("/admin/extension-publishers/{$publisher->id}", ['trusted' => true]);
        $this->assertNull($publisher->refresh()->trusted_at);
        $this->assertSame('verified', $this->trust($this->package(['version' => '1.5.0'])));
    }

    public function test_an_approval_that_ended_does_not_become_trust_in_the_publisher(): void
    {
        $file = $this->package();
        $this->post(self::URL, ['package' => $file, 'digest' => $this->digest($file)])->assertSessionHasErrors(['package' => 'The catalog no longer approves this package. Look at it again.']);
        $this->assertSame(0, ExtensionPublisher::query()->count());
    }

    public function test_sign_ins_are_not_handed_to_a_version_without_encryption(): void
    {
        $extension = $this->install($this->package());
        $device = $extension->devices()->make()->forceFill(['name' => 'Rack', 'host' => '192.0.2.10', 'port' => 443, 'username' => 'reader', 'password' => 'secret', 'settings' => []]);
        $device->forceFill(['failed_readings' => 3, 'pending_notices' => [['kind' => 'reading', 'severity' => 'warning', 'parts' => []]]])->save();
        $new = $this->package(['version' => '1.1.0', 'connection' => ['scheme' => 'http', 'port' => 80, 'auth' => 'basic']]);
        $seen = $this->from(self::URL)->post(self::URL.'/inspect', ['package' => $new])->getSession()->get('extension_inspection');
        $this->assertTrue($seen['changes']['unencrypted']);
        $this->assertSame('http, basic', $seen['changes']['connection']['to']);
        $this->post(self::URL, $this->update($new))->assertSessionHasNoErrors();
        $this->assertSame([null, null, false], [$device->refresh()->username, $device->password, $device->is_enabled]);
        // Pausing them ends what was reported about them.
        $this->assertSame([0, null], [$device->failed_readings, $device->pending_notices]);
    }

    public function test_the_name_of_a_verified_publisher_needs_its_key(): void
    {
        $this->publish(['publishers' => [['name' => 'example', 'key' => self::key('z')]]]);
        $this->artisan('extensions:catalog');
        $file = $this->package(['publisher' => 'example']);
        $this->assertContains('It names the publisher :name, but is not signed with the key of that publisher.',
            array_column($this->from(self::URL)->post(self::URL.'/inspect', ['package' => $file])->getSession()->get('extension_inspection')['objections'], 'key'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalid(): iterable
    {
        $extension = self::ENTRY;
        yield 'format' => [['format' => 2]];
        yield 'no publishers' => [['publishers' => null]];
        yield 'a broken key' => [['publishers' => [['name' => 'example', 'key' => 'abc']]]];
        yield 'an unknown publisher' => [['extensions' => [[...$extension, 'publisher' => 'other']]]];
        yield 'a package elsewhere' => [['extensions' => [[...$extension, 'versions' => [[...$extension['versions'][0], 'url' => 'https://example.com/a.proxext']]]]]];
        yield 'a revocation of two things' => [['revoked' => [['key' => self::key(), 'digest' => str_repeat('a', 64), 'reason' => ['en' => 'x']]]]];
        yield 'a digest as a key' => [['revoked' => [['key' => str_repeat('a', 64), 'reason' => ['en' => 'x']]]]];
        yield 'a revocation without a reason' => [['revoked' => [['digest' => str_repeat('a', 64)]]]];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('invalid')]
    public function test_a_list_with_a_mistake_is_refused_as_a_whole(array $changes): void
    {
        $right = ['publishers' => [['name' => 'example', 'key' => self::key()]], 'extensions' => [self::ENTRY], 'revoked' => [['digest' => str_repeat('b', 64), 'reason' => ['en' => 'x']]]];
        $this->publish($right);
        $this->artisan('extensions:catalog')->assertSuccessful();
        $this->publish([...$right, ...$changes]);
        $this->artisan('extensions:catalog')->assertFailed();
    }

    public function test_the_list_in_the_repository_is_valid(): void
    {
        $file = dirname(base_path()).'/extensions/catalog.json';
        if (! is_file($file)) {
            $this->markTestSkipped('Only panel/ is here.');
        }
        $data = json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('issued', $data, 'The workflow adds the time.');
        ExtensionCatalog::parse(json_encode([...$data, 'issued' => '2027-01-01T00:00:00Z'], JSON_THROW_ON_ERROR));
        $this->addToAssertionCount(1);
    }
}
