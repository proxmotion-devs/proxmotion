<?php

namespace Tests\Feature\Apps;

use App\Domain\Apps\AppGuest;
use App\Domain\Apps\AppPackages;
use App\Domain\Apps\PackageRefused;
use App\Domain\Apps\RecipeInvalid;
use App\Domain\Apps\RecipeLoader;
use App\Enums\AppRecipeVersionStatus;
use App\Models\AppInstallation;
use App\Models\AppRecipe;
use App\Models\AppRecipeVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Recipe validation (apps:pack validates the sources it packs), storing packages as versions
 * and the skeleton (apps:make), docs/adr/0015 and 0016.
 */
class RecipeLoaderTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        // A copy of the schema and helpers with one valid recipe to break in each test.
        $this->directory = sys_get_temp_dir().'/proxmotion-recipes-'.uniqid();
        File::copyDirectory(base_path('recipes/_schema'), $this->directory.'/_schema');
        File::copyDirectory(base_path('recipes/_lib'), $this->directory.'/_lib');
        File::copyDirectory(base_path('tests/Fixtures/recipes/openvpn'), $this->directory.'/openvpn');

        $this->recipesDirectory = $this->directory;
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    private function loader(): RecipeLoader
    {
        return new RecipeLoader($this->directory);
    }

    private function editRecipe(string $search, string $replace): void
    {
        $file = $this->directory.'/openvpn/recipe.yaml';
        $content = (string) file_get_contents($file);
        $this->assertStringContainsString($search, $content);
        file_put_contents($file, str_replace($search, $replace, $content));
    }

    /**
     * @return list<string>
     */
    private function errors(): array
    {
        try {
            $this->loader()->load('openvpn');
        } catch (RecipeInvalid $e) {
            return $e->errors;
        }

        $this->fail('The recipe was accepted.');
    }

    public function test_the_fixture_recipes_are_valid()
    {
        $recipes = (new RecipeLoader(base_path('tests/Fixtures/recipes')))->all();

        $this->assertSame(['docker', 'openvpn', 'sqlserver-express', 'wireguard'], array_keys($recipes));
        $this->assertSame(['install.ps1', 'uninstall.ps1', 'actions/reset-password.ps1', 'lib.ps1'], array_keys($recipes['sqlserver-express']['files']));
        $this->assertSame(['install.sh', 'uninstall.sh', 'upgrade.sh', 'actions/add-client.sh', 'actions/revoke-client.sh', 'actions/list-clients.sh', 'lib.sh'], array_keys($recipes['wireguard']['files']));
        $this->artisan('apps:pack', ['--path' => $this->directory, '--out' => $this->directory.'/_packages'])->assertSuccessful();
    }

    public function test_inputs_labelled_optional_are_not_required()
    {
        // Without a default an input is required unless the recipe says required: false.
        $checked = 0;

        foreach ((new RecipeLoader(base_path('tests/Fixtures/recipes')))->all() as $slug => ['recipe' => $recipe]) {
            $inputs = $recipe->inputs;

            foreach ($recipe->actions as $action) {
                $inputs = [...$inputs, ...$action->inputs];
            }

            foreach ($inputs as $input) {
                if (str_contains(strtolower($input->label['en'] ?? ''), 'optional')) {
                    $this->assertFalse($input->required, "{$slug}: {$input->key} is labelled optional but required.");
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(0, $checked, 'No input labelled optional was checked.');
    }

    public function test_the_schema_is_enforced()
    {
        $this->editRecipe('category: vpn', 'category: games');

        $this->assertStringContainsString('/category', implode("\n", $this->errors()));
    }

    public function test_the_slug_must_be_the_directory_name()
    {
        $this->editRecipe('slug: openvpn', 'slug: open-vpn');

        $this->assertContains('slug must be the directory name (openvpn).', $this->errors());
    }

    public function test_only_slugs_become_paths()
    {
        foreach (['../openvpn', 'openvpn/../openvpn', '/etc', 'OpenVPN', '-x'] as $slug) {
            try {
                $this->loader()->load($slug);
                $this->fail("{$slug} was read.");
            } catch (RecipeInvalid $e) {
                $this->assertSame(['The recipe directory name is not a valid slug.'], $e->errors);
            }
        }
    }

    public function test_install_sh_must_exist()
    {
        unlink($this->directory.'/openvpn/install.sh');

        $this->assertContains('install.sh is missing.', $this->errors());
    }

    public function test_scripts_may_not_take_the_names_of_the_panels_own()
    {
        foreach (['run.sh', 'proxmotion.sh', 'stop.sh'] as $name) {
            copy($this->directory.'/openvpn/install.sh', $this->directory.'/openvpn/'.$name);
            $this->editRecipe('install: { script: install.sh', "install: { script: {$name}");

            $this->assertContains("{$name}: this name is reserved for the panel's own scripts.", $this->errors());
            $this->editRecipe("install: { script: {$name}", 'install: { script: install.sh');
        }

        // Case only differs on file systems that ignore it.
        $this->assertTrue(AppGuest::isReservedPath('Run.sh'));
        $this->assertTrue(AppGuest::isReservedPath('STOP.PS1'));
        $this->assertFalse(AppGuest::isReservedPath('lib/run.sh'));
    }

    public function test_defaults_must_fit_their_input()
    {
        $this->editRecipe('default: udp', 'default: icmp');

        $this->assertStringContainsString('Input protocol: the default is invalid', implode("\n", $this->errors()));
    }

    public function test_firewall_rules_may_only_refer_to_declared_inputs()
    {
        $this->editRecipe("'{{ inputs.port }}'", "'{{ inputs.listen_port }}'");

        $this->assertContains('Firewall rule refers to the unknown input listen_port.', $this->errors());
    }

    public function test_apps_pack_refuses_invalid_recipes()
    {
        $this->editRecipe('version: 1.3.1', 'version: one');

        $this->artisan('apps:pack', ['--path' => $this->directory, '--out' => $this->directory.'/_packages'])->assertFailed();
    }

    public function test_sync_adds_updates_and_keeps_an_admins_deactivation()
    {
        $this->assertSame(['created' => ['openvpn'], 'updated' => [], 'held' => [], 'skipped' => []], $this->syncRecipes());
        $recipe = AppRecipe::query()->where('slug', 'openvpn')->sole();
        $this->assertTrue($recipe->is_active);
        $this->assertSame((string) file_get_contents($this->directory.'/openvpn/install.sh'), $recipe->current()->files['install.sh']);
        $this->assertSame(AppRecipeVersionStatus::Published, $recipe->current()->status, 'A downloaded recipe is approved.');
        $this->assertSame(2, $recipe->current()->format);

        $this->assertSame(['created' => [], 'updated' => [], 'held' => [], 'skipped' => []], $this->syncRecipes(), 'Nothing changed.');

        $recipe->forceFill(['is_active' => false])->save();
        $this->editRecipe('version: 1.3.1', 'version: 1.4.0');
        $this->assertSame(['created' => [], 'updated' => ['openvpn'], 'held' => [], 'skipped' => []], $this->syncRecipes());
        $recipe->refresh();
        $this->assertSame('1.4.0', $recipe->current()->version);
        $this->assertSame(['1.3.1', '1.4.0'], $recipe->versions()->orderBy('id')->pluck('version')->all(), 'Earlier versions are kept.');
        $this->assertFalse($recipe->is_active, 'The administrator deactivated it.');
    }

    public function test_a_version_in_use_cannot_change_without_a_new_number()
    {
        $this->syncRecipes();
        $recipe = AppRecipe::query()->where('slug', 'openvpn')->sole();
        AppInstallation::factory()->for($recipe, 'recipe')->create();

        file_put_contents($this->directory.'/openvpn/install.sh', "#!/bin/bash\necho changed\n");

        $this->assertSame(['openvpn'], $this->syncRecipes()['skipped']);
        ['recipe' => $changed, 'files' => $files] = $this->loader()->load('openvpn');

        try {
            app(AppPackages::class)->install(['slug' => 'openvpn', 'definition' => $changed->definition, 'files' => $files], null, null);
            $this->fail('The changed version was accepted.');
        } catch (PackageRefused $e) {
            $this->assertSame('This version is used by installations; raise the version number to change it.', $e->getMessage());
        }

        $this->assertStringNotContainsString('changed', $recipe->current()->refresh()->files['install.sh']);
    }

    public function test_an_unused_version_is_replaced_in_place()
    {
        $this->syncRecipes();

        file_put_contents($this->directory.'/openvpn/install.sh', "#!/bin/bash\necho changed\n");

        $this->assertSame(['created' => [], 'updated' => ['openvpn'], 'held' => [], 'skipped' => []], $this->syncRecipes());
        $this->assertSame(1, AppRecipeVersion::query()->count());
        $this->assertStringContainsString('changed', AppRecipeVersion::query()->sole()->files['install.sh']);
    }

    public function test_format_1_recipes_still_load()
    {
        File::ensureDirectoryExists($this->directory.'/legacy');
        file_put_contents($this->directory.'/legacy/install.sh', "#!/bin/bash\necho legacy\n");
        file_put_contents($this->directory.'/legacy/recipe.yaml', <<<'YAML'
            slug: legacy
            name: Legacy
            version: 1.0.0
            category: web
            description: { en: A format 1 recipe. }
            os: [{ family: ubuntu, versions: ['24.04'] }]
            requirements: { min_memory_mib: 512, min_disk_mib: 2048, min_cores: 1 }
            network_models: [bridged]
            install_modes: [post]
            billing: free
            license: none
            timeout_minutes: 7
            YAML);

        ['recipe' => $recipe, 'files' => $files] = $this->loader()->load('legacy');

        $this->assertSame(1, $recipe->format);
        $this->assertSame(['install' => ['script' => 'install.sh', 'timeout_minutes' => 7]], $recipe->lifecycle);
        $this->assertSame(['install.sh'], array_keys($files));
        $this->assertTrue($recipe->suggests('linux', 'ubuntu', '24.04'));
        $this->assertFalse($recipe->suggests('linux', 'ubuntu', '22.04'), 'Format 1 lists exact versions.');
        $this->assertTrue($recipe->suggests('linux', 'linuxmint', '22', 'ubuntu', '24.04'), 'Matched as the distribution it is compatible with.');
    }

    public function test_unknown_formats_are_refused()
    {
        $this->editRecipe('format: 2', 'format: 3');

        $this->assertSame(['format: this panel reads recipe formats 1 and 2.'], $this->errors());
    }

    public function test_lifecycle_scripts_must_exist_and_fit_the_platform()
    {
        $this->editRecipe('uninstall: { script: uninstall.sh,', 'uninstall: { script: scripts/uninstall.ps1,');
        $this->editRecipe('upgrade: { script: upgrade.sh,', 'upgrade: { script: upgrade-v2.sh,');

        $errors = $this->errors();

        $this->assertContains('scripts/uninstall.ps1: Linux recipes use .sh scripts.', $errors);
        $this->assertContains('upgrade-v2.sh is missing.', $errors);
    }

    public function test_scripts_cannot_leave_the_recipe_directory()
    {
        $this->editRecipe('install: { script: install.sh,', 'install: { script: ../openvpn/install.sh,');

        $this->assertStringContainsString('/lifecycle/install/script', implode("\n", $this->errors()));
    }

    public function test_min_versions_must_name_families_the_os_covers()
    {
        $this->editRecipe("min_versions: { ubuntu: '22.04', debian: '12' }", "min_versions: { ubuntu: '22.04', rocky: '9' }");

        $this->assertContains('requires.min_versions: rocky is not covered by requires.os.', $this->errors());
    }

    public function test_max_versions_must_name_families_the_os_covers()
    {
        $this->editRecipe("min_versions: { ubuntu: '22.04', debian: '12' }", "min_versions: { ubuntu: '22.04', debian: '12' }\n    max_versions: { debian: '12', rocky: '9' }");

        $this->assertContains('requires.max_versions: rocky is not covered by requires.os.', $this->errors());
        $this->assertNotContains('requires.max_versions: debian is not covered by requires.os.', $this->errors());
    }

    public function test_max_versions_must_be_version_numbers()
    {
        $this->editRecipe("min_versions: { ubuntu: '22.04', debian: '12' }", "min_versions: { ubuntu: '22.04', debian: '12' }\n    max_versions: { debian: trixie }");

        $this->assertStringContainsString('/requires/max_versions/debian', implode("\n", $this->errors()));
    }

    public function test_apps_make_writes_a_valid_skeleton()
    {

        $this->artisan('apps:make', ['--path' => $this->directory, 'slug' => 'uptime-kuma', '--name' => 'Uptime Kuma'])->assertSuccessful();

        ['recipe' => $recipe, 'files' => $files] = $this->loader()->load('uptime-kuma');
        $this->assertSame('Uptime Kuma', $recipe->name);
        $this->assertSame(['install.sh', 'uninstall.sh'], array_keys($files));
        $this->assertFileExists($this->directory.'/uptime-kuma/README.md');

        $this->artisan('apps:make', ['--path' => $this->directory, 'slug' => 'uptime-kuma'])->assertFailed();
        $this->artisan('apps:make', ['--path' => $this->directory, 'slug' => 'Bad_Slug'])->assertFailed();
    }

    public function test_apps_make_writes_a_valid_windows_skeleton()
    {

        $this->artisan('apps:make', ['--path' => $this->directory, 'slug' => 'file-server', '--platform' => 'windows'])->assertSuccessful();

        ['recipe' => $recipe, 'files' => $files] = $this->loader()->load('file-server');
        $this->assertSame('windows', $recipe->platform);
        $this->assertSame(['install.ps1', 'uninstall.ps1'], array_keys($files));
        $this->assertStringContainsString('proxmotion.ps1', $files['install.ps1']);

        $this->artisan('apps:make', ['--path' => $this->directory, 'slug' => 'other-app', '--platform' => 'macos'])->assertFailed();
    }

    public function test_windows_recipes_use_powershell_scripts_only()
    {
        $this->artisan('apps:make', ['--path' => $this->directory, 'slug' => 'file-server', '--platform' => 'windows']);
        $yaml = $this->directory.'/file-server/recipe.yaml';
        file_put_contents($yaml, str_replace('script: uninstall.ps1', 'script: uninstall.sh', (string) file_get_contents($yaml)));
        touch($this->directory.'/file-server/uninstall.sh');

        try {
            $this->loader()->load('file-server');
            $this->fail('A shell script was accepted in a Windows recipe.');
        } catch (RecipeInvalid $e) {
            $this->assertContains('uninstall.sh: Windows recipes use .ps1 scripts.', $e->errors);
        }
    }

    public function test_an_invalid_recipe_is_not_installed()
    {
        $this->editRecipe('timeout_minutes: 15', 'timeout_minutes: 0');

        $result = $this->syncRecipes();
        $this->assertSame([], $result['created']);
        $this->assertSame(['openvpn'], $result['skipped']);
        $this->assertSame(0, AppRecipe::query()->count());
        $this->artisan('apps:pack', ['--path' => $this->directory, '--out' => $this->directory.'/_packages'])->assertFailed();
    }
}
