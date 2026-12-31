<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use App\Domain\Extensions\ExtensionPackages;
use App\Domain\Extensions\ExtensionProcess;
use App\Domain\Extensions\InvalidExtension;
use App\Domain\Extensions\RecordedDevice;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

/** Signed packages of extensions (docs/adr/0109 §7). */
class ExtensionPackagesTest extends TestCase
{
    private const string SAMPLE = __DIR__.'/../../Fixtures/extensions/sample';

    private string $work;

    private string $key;

    private ExtensionPackages $packages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->work = sys_get_temp_dir().'/pkg-'.bin2hex(random_bytes(6));
        File::copyDirectory(self::SAMPLE, $this->work.'/source');
        $this->app->useStoragePath($this->work.'/storage');
        $this->key = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat('k', 32)));
        $this->packages = new ExtensionPackages;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->packages->root().'/*', GLOB_ONLYDIR) ?: [] as $directory) {
            foreach ([$directory, ...File::allDirectories($directory)] as $path) {
                chmod($path, 0700);
            }
        }
        File::deleteDirectory($this->work);
        parent::tearDown();
    }

    private function pack(string $name = 'a.proxext'): string
    {
        $this->packages->pack($this->work.'/source', $this->key, $this->work.'/'.$name);

        return $this->work.'/'.$name;
    }

    /** @param  callable(): mixed  $action */
    private function problem(callable $action): string
    {
        try {
            $action();
        } catch (InvalidExtension $e) {
            return $e->getMessage();
        }
        $this->fail('It should have been refused.');
    }

    public function test_a_file_that_disappears_during_verification_is_reported_as_damage(): void
    {
        $directory = $this->packages->unpack($this->packages->read($this->pack()));
        $original = File::getFacadeRoot();
        try {
            File::partialMock()->shouldReceive('get')->once()->andThrow(new FileNotFoundException);
            $this->assertSame('The files of the extension are missing.', $this->problem(fn () => $this->packages->installed($directory)));
        } finally {
            File::swap($original);
        }
    }

    public function test_a_package_is_signed_installed_and_run(): void
    {
        File::put($this->work.'/source/notes.txt', 'mine');
        ['package' => $packed, 'skipped' => $skipped] = $this->packages->pack($this->work.'/source', $this->key, $this->work.'/a.proxext');
        sort($skipped);
        $this->assertSame(['notes.txt', 'recorded.json'], $skipped);
        $this->assertFileEquals($this->work.'/a.proxext', $this->pack('b.proxext'), 'The same source gives the same package.');

        $package = $this->packages->read($this->work.'/a.proxext');
        $this->assertSame([$packed->digest, 'sample-sensors', ['en', 'tr'], 64], [$package->digest, $package->manifest->id, $package->languages(), strlen($package->fingerprint())]);

        $directory = $this->packages->unpack($package);
        $this->assertSame($package->digest, $this->packages->installed($directory)->digest);
        $this->assertSame([], glob($this->packages->root().'/.stage-*'));
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame([0500, 0400], [fileperms($directory.'/src') & 0777, fileperms($directory.'/src/Extension.php') & 0777]);
        }
        $found = (new ExtensionProcess)->collect($directory, $package->manifest, new RecordedDevice(json_decode(File::get(self::SAMPLE.'/recorded.json'), true)), ['chassis' => '1']);
        $this->assertNotSame([], $found->metrics);
        $this->assertStringContainsString('already', $this->problem(fn () => $this->packages->unpack($package)));

        $this->packages->remove($package->manifest->id, $package->manifest->version);
        $this->assertDirectoryDoesNotExist($directory);
    }

    /** @return array<string, array{callable(ZipArchive): mixed, string}> */
    public static function changes(): array
    {
        return [
            'a changed file' => [fn (ZipArchive $zip) => $zip->addFromString('src/Health.php', '<?php'), 'not the listed ones'],
            'a missing file' => [fn (ZipArchive $zip) => $zip->deleteName('src/Health.php'), 'not the listed ones'],
            'an added file' => [fn (ZipArchive $zip) => $zip->addFromString('src/Other.php', '<?php'), 'not the listed ones'],
            'a way out of ui' => [fn (ZipArchive $zip) => $zip->addFromString('ui/../x.js', 'x'), 'does not belong'],
            'php in ui' => [fn (ZipArchive $zip) => $zip->addFromString('ui/script.php', '<?php'), 'does not belong'],
            'too deep' => [fn (ZipArchive $zip) => $zip->addFromString('ui/'.str_repeat('sub/', 9).'x.js', 'x'), 'does not belong'],
            'a way out' => [fn (ZipArchive $zip) => $zip->addFromString('src/../../x.php', '<?php'), 'does not belong'],
            'an absolute path' => [fn (ZipArchive $zip) => $zip->addFromString('/etc/cron.d/x', 'x'), 'does not belong'],
            'a hidden file' => [fn (ZipArchive $zip) => $zip->addFromString('src/.htaccess', 'x'), 'does not belong'],
            'a changed list' => [fn (ZipArchive $zip) => $zip->addFromString('package.json', str_replace('"format": 1', '"format": 2', (string) $zip->getFromName('package.json'))), 'signature'],
            'no signature' => [fn (ZipArchive $zip) => $zip->deleteName('package.sig'), 'not signed'],
            'no list' => [fn (ZipArchive $zip) => $zip->deleteName('package.json'), 'no list'],
            'a list that is none' => [fn (ZipArchive $zip) => $zip->addFromString('package.json', '1'), 'damaged'],
            'a list without its key' => [fn (ZipArchive $zip) => $zip->addFromString('package.json', (string) preg_replace('/ *"public_key".*\n/', '', (string) $zip->getFromName('package.json'))), 'signature'],
            'an empty key' => [function (ZipArchive $zip): void {
                $zip->addFromString('package.json', (string) preg_replace('/"public_key": "[^"]*"/', '"public_key": ""', (string) $zip->getFromName('package.json')));
                $zip->deleteName('package.sig');
            }, 'not signed'],
            'another key' => [function (ZipArchive $zip): void {
                $list = (string) $zip->getFromName('package.json');
                $zip->addFromString('package.sig', base64_encode(sodium_crypto_sign_detached("proxmotion-extension-v1\n".$list, sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))));
            }, 'signature'],
            'a signature made for something else' => [function (ZipArchive $zip): void {
                $key = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat('k', 32)));
                $zip->addFromString('package.sig', base64_encode(sodium_crypto_sign_detached((string) $zip->getFromName('package.json'), $key)));
            }, 'signature'],
            'a huge file' => [fn (ZipArchive $zip) => $zip->addFromString('README.md', str_repeat('x', 1048577)), 'too large'],
        ];
    }

    #[DataProvider('changes')]
    public function test_a_changed_package_is_refused(callable $change, string $problem): void
    {
        $path = $this->pack();
        $zip = new ZipArchive;
        $zip->open($path);
        $change($zip);
        $zip->close();
        $this->assertStringContainsString($problem, $this->problem(fn () => $this->packages->read($path)));
    }

    public function test_module_files_are_listed_and_page_files_must_be_present(): void
    {
        $source = $this->work.'/source';
        $manifest = json_decode(File::get($source.'/extension.json'), true);
        $manifest['api'] = '1.1';
        $path = 'ui/'.str_repeat('sub/', 8).'main-c123.js';
        $manifest['module'] = ['permissions' => [], 'routes' => [], 'pages' => [
            ['key' => 'main', 'title' => ['en' => 'Main'], 'path' => '/', 'entry' => $path, 'style' => 'ui/main.css'],
        ]];
        File::put($source.'/extension.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        File::ensureDirectoryExists(dirname($source.'/'.$path));
        File::put($source.'/'.$path, 'export default 1');
        $this->assertStringContainsString('missing file', $this->problem(fn () => $this->pack()));
        foreach (['css', 'svg', 'png', 'webp', 'woff2', 'json'] as $type) {
            File::put($source.'/ui/main.'.$type, 'content');
        }
        File::put($source.'/ui/wrong.php', '<?php');
        $package = $this->packages->read($this->pack());
        $this->assertArrayNotHasKey('ui/wrong.php', $package->files);
        $directory = $this->packages->unpack($package);
        $this->assertSame('content', $this->packages->installed($directory)->files['ui/main.woff2']);
        $this->assertSame('export default 1', $this->packages->installed($directory)->files[$path]);
        chmod($directory.'/'.$path, 0600);
        File::put($directory.'/'.$path, 'changed');
        $this->expectException(InvalidExtension::class);
        $this->packages->installed($directory);
    }

    public function test_changed_files_on_disk_are_noticed(): void
    {
        $directory = $this->packages->unpack($this->packages->read($this->pack()));
        chmod($directory.'/src', 0700);
        File::put($directory.'/src/Added.php', '<?php');
        $this->assertStringContainsString('not the listed ones', $this->problem(fn () => $this->packages->installed($directory)));
        File::delete($directory.'/src/Added.php');
        $this->packages->installed($directory);
        chmod($directory.'/src/Health.php', 0600);
        File::append($directory.'/src/Health.php', '// x');
        $this->assertStringContainsString('not the listed ones', $this->problem(fn () => $this->packages->installed($directory)));
        $this->assertStringContainsString('missing', $this->problem(fn () => $this->packages->installed($directory.'-none')));
    }

    public function test_an_extension_that_cannot_work_is_not_packed(): void
    {
        File::put($this->work.'/source/src/Health.php', '<?php class {');
        File::put($this->work.'/source/lang/tr.json', '["x"]');
        File::put($this->work.'/source/icon.png', '<svg/>');
        $problem = $this->problem(fn () => $this->pack());
        foreach (['src/Health.php, line 1', 'lang/tr.json', 'icon.png'] as $part) {
            $this->assertStringContainsString($part, $problem);
        }
        $this->assertFileDoesNotExist($this->work.'/a.proxext');
        File::delete($this->work.'/source/src/Extension.php');
        $this->assertStringContainsString('src/Extension.php is missing', $this->problem(fn () => $this->pack()));
    }

    public function test_authors_pack_with_a_key_of_their_own(): void
    {
        $arguments = ['path' => $this->work.'/source', '--key' => $this->work.'/my.key', '--out' => $this->work];
        $this->artisan('extensions:pack', $arguments)->expectsOutputToContain('not an Ed25519')->assertFailed();
        $this->artisan('extensions:pack', [...$arguments, '--new-key' => true])->expectsOutputToContain('Key fingerprint')->assertSuccessful();
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame(0600, fileperms($this->work.'/my.key') & 0777);
        }
        $this->artisan('extensions:pack', [...$arguments, '--new-key' => true])->expectsOutputToContain('never replaced')->assertFailed();
        $this->artisan('extensions:pack', $arguments)->expectsOutputToContain('higher version')->assertFailed();
        $this->assertSame([], glob($this->work.'/.pack-*'));
        $this->artisan('extensions:check', ['path' => $this->work.'/sample-sensors-1.0.0.proxext'])->expectsOutputToContain('GET /redfish/v1/*')->assertSuccessful();
        File::put($this->work.'/x.proxext', 'x');
        $this->artisan('extensions:check', ['path' => $this->work.'/x.proxext'])->assertFailed();
    }

    public function test_a_package_for_the_catalog_needs_no_key(): void
    {
        $this->artisan('extensions:pack', ['path' => $this->work.'/source', '--out' => $this->work, '--new-key' => true])->assertFailed();
        $this->artisan('extensions:pack', ['path' => $this->work.'/source', '--out' => $this->work])->expectsOutputToContain('only from the catalog')->assertSuccessful();
        $package = $this->packages->read($this->work.'/sample-sensors-1.0.0.proxext');
        $this->assertSame(['', null, null], [$package->publicKey, $package->signature, $package->fingerprint()]);
        // The installed files are compared with the list just the same.
        $directory = $this->packages->unpack($package);
        $this->assertSame($package->digest, $this->packages->installed($directory)->digest);
        chmod($directory.'/src', 0700);
        chmod($directory.'/src/Health.php', 0600);
        File::put($directory.'/src/Health.php', '<?php');
        $this->assertStringContainsString('not the listed ones', $this->problem(fn () => $this->packages->installed($directory)));
    }
}
