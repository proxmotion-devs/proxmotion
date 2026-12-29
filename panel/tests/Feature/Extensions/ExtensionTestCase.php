<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use App\Domain\Extensions\ExtensionPackages;
use App\Enums\Permission;
use App\Models\Extension;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Packs and installs the sample extension in a storage directory of its own. */
abstract class ExtensionTestCase extends TestCase
{
    use RefreshDatabase;

    protected const string URL = '/admin/extensions';

    protected string $work;

    protected ExtensionPackages $packages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->work = sys_get_temp_dir().'/center-'.bin2hex(random_bytes(6));
        File::copyDirectory(__DIR__.'/../../Fixtures/extensions/sample', $this->work.'/source');
        $this->app->useStoragePath($this->work.'/storage');
        File::ensureDirectoryExists($this->work.'/storage/framework/views');
        $this->packages = app(ExtensionPackages::class);
        config(['proxmotion.version' => '1.1.0-beta.14']);
        $this->signIn(User::factory()->withTwoFactor()->create());
    }

    protected function tearDown(): void
    {
        foreach (glob($this->packages->root().'/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $this->writable($directory);
        }
        File::deleteDirectory($this->work);
        parent::tearDown();
    }

    protected function writable(string $directory): void
    {
        foreach ([$directory, ...File::allDirectories($directory)] as $path) {
            chmod((string) $path, 0700);
        }
    }

    protected function signIn(User $user): User
    {
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->unix()]);

        return $user;
    }

    protected function manager(): User
    {
        return User::factory()->withTwoFactor()->withPermissions([Permission::ExtensionsView, Permission::ExtensionsManage])->create();
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  string|null  $seed  null: without a signature
     */
    protected function package(array $changes = [], ?string $seed = 'k'): UploadedFile
    {
        $file = $this->work.'/source/extension.json';
        File::put($file, json_encode([...json_decode(File::get($file), true), ...$changes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $path = $this->work.'/'.bin2hex(random_bytes(4)).'.proxext';
        $key = $seed === null ? null : sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat($seed, 32)));
        $this->packages->pack($this->work.'/source', $key, $path);

        return new UploadedFile($path, 'sample.proxext', null, null, true);
    }

    protected function digest(UploadedFile $file): string
    {
        return $this->packages->read($file->getPathname())->digest;
    }

    /** @return array<string, mixed> what the page sends for an update */
    protected function update(UploadedFile $file, string $from = '1.0.0'): array
    {
        return ['package' => $file, 'digest' => $this->digest($file), 'from' => $from, 'trusted' => true, 'expansion' => true];
    }

    protected function install(UploadedFile $file): Extension
    {
        $this->post(self::URL, ['package' => $file, 'digest' => $this->digest($file), 'trusted' => true])->assertSessionHasNoErrors();

        return Extension::query()->latest('id')->firstOrFail();
    }
}
