<?php

namespace Tests\Feature\Admin;

use App\Domain\Apps\AppEligibility;
use App\Domain\Apps\RecipeLoader;
use App\Domain\Apps\RecipeYaml;
use App\Enums\AppEntitlementSource;
use App\Enums\AppRecipeVersionStatus;
use App\Models\AppEntitlement;
use App\Models\AppInstallation;
use App\Models\AppRecipe;
use App\Models\AppRecipeVersion;
use App\Models\AuditLog;
use App\Models\OsTemplate;
use App\Models\Server;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The admin recipe editor (docs/adr/0018): custom apps, copies, drafts,
 * publishing, deleting, and bundled apps edited in place.
 */
class RecipeEditorTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->syncRecipes();
    }

    private function app(string $slug): AppRecipe
    {
        return AppRecipe::query()->where('slug', $slug)->sole();
    }

    /** Whether the app is offered on an Ubuntu 24.04 template, ticked for it as administrators do (docs/adr/0026). */
    private function offeredOnUbuntu(AppRecipe $app): bool
    {
        $template = OsTemplate::factory()->create();
        $app->osVersions()->syncWithoutDetaching([(int) $template->operating_system_version_id]);

        return app(AppEligibility::class)->forCatalog($app->refresh()->load('latestVersion'), $template, null) === null;
    }

    /**
     * @param  array<string, string>  $files
     */
    private function save(AppRecipe $app, string $yaml, array $files): TestResponse
    {
        return $this->put(route('admin.apps.draft.save', $app), ['yaml' => $yaml, 'files' => $files]);
    }

    public function test_a_new_app_starts_as_a_draft_that_is_not_offered()
    {
        $this->post(route('admin.apps.store'), ['slug' => 'uptime-kuma', 'name' => 'Uptime Kuma'])->assertSessionHasNoErrors();

        $app = $this->app('uptime-kuma');
        $draft = $app->draft();

        $this->assertSame(AppRecipe::SOURCE_CUSTOM, $app->source);
        $this->assertNull($app->latest_version_id);
        $this->assertNotNull($draft);
        $this->assertSame('1.0.0', $draft->version);
        $this->assertSame(['install.sh', 'uninstall.sh'], array_keys($draft->files));
        $this->assertSame('Uptime Kuma', $draft->definition['name']);
        $this->assertFalse($this->offeredOnUbuntu($app), 'Drafts are never offered.');
        $this->assertSame(1, AuditLog::query()->where('action', 'app.created')->count());
    }

    public function test_slugs_must_be_free_and_well_formed()
    {
        $this->post(route('admin.apps.store'), ['slug' => 'wireguard', 'name' => 'Mine'])->assertSessionHasErrors('slug');
        $this->post(route('admin.apps.store'), ['slug' => 'Bad_Slug', 'name' => 'Mine'])->assertSessionHasErrors('slug');
        $this->post(route('admin.apps.copy', $this->app('docker')), ['slug' => 'openvpn', 'name' => 'Mine'])->assertSessionHasErrors('slug');

        $this->post(route('admin.apps.store'), ['slug' => 'mine', 'name' => 'Mine', 'platform' => 'macos'])->assertSessionHasErrors('platform');

        $this->assertSame(4, AppRecipe::query()->count());
    }

    public function test_a_new_windows_app_starts_from_the_powershell_skeleton()
    {
        $this->post(route('admin.apps.store'), ['slug' => 'file-server', 'name' => 'File Server', 'platform' => 'windows'])->assertSessionHasNoErrors();

        $draft = $this->app('file-server')->draft();

        $this->assertNotNull($draft);
        $this->assertSame(['install.ps1', 'uninstall.ps1'], array_keys($draft->files));
        $this->assertSame('windows', $draft->definition['requires']['platform']);
        $this->get(route('admin.apps.edit', 'file-server'))->assertInertia(fn ($page) => $page
            ->where('library', fn ($library) => array_keys(collect($library)->all()) === ['proxmotion.ps1', 'run.ps1', 'start.ps1', 'read-log.ps1']));
    }

    public function test_a_copy_of_a_bundled_app_is_an_editable_draft_and_the_original_stays()
    {
        $wireguard = $this->app('wireguard');

        $this->post(route('admin.apps.copy', $wireguard), ['slug' => 'my-vpn', 'name' => 'My VPN'])->assertSessionHasNoErrors();

        $copy = $this->app('my-vpn');
        $draft = $copy->draft();
        $this->assertSame($wireguard->latest_version_id, $copy->copied_from_version_id);
        $this->assertSame('1.0.0', $draft?->version);
        $this->assertSame($wireguard->current()->files, $draft->files);
        $this->assertSame(['my-vpn', 'My VPN'], [$draft->definition['slug'], $draft->definition['name']]);
        $this->assertSame(['app' => 'my-vpn', 'from' => 'wireguard@1.3.1'], AuditLog::query()->where('action', 'app.copied')->sole()->properties);
        $this->assertSame('WireGuard', $wireguard->current()->refresh()->definition['name'], 'The original stays as it was.');
    }

    public function test_a_draft_is_saved_audited_with_a_diff_and_published_as_a_version()
    {
        $this->post(route('admin.apps.copy', $this->app('docker')), ['slug' => 'my-docker', 'name' => 'My Docker']);
        $app = $this->app('my-docker');
        $draft = $app->draft();
        $yaml = Yaml::dump($draft->definition, 6, 4);
        $files = $draft->files;
        $files['install.sh'] = str_replace('pm_step 85 "Starting Docker"', "pm_step 85 \"Starting Docker\"\r\necho tuned", $files['install.sh']);

        $this->save($app, $yaml, $files)->assertSessionHasNoErrors();

        $saved = $app->draft();
        $this->assertStringContainsString("Starting Docker\"\necho tuned", $saved->files['install.sh'], 'Windows line ends become LF.');
        $this->assertStringContainsString('+echo tuned', AuditLog::query()->where('action', 'app.draft_saved')->sole()->properties['diff']);

        $this->post(route('admin.apps.publish', $app), ['bump' => 'patch'])->assertSessionHasNoErrors();

        $app->refresh();
        $published = $app->current();
        $this->assertSame('1.0.0', $published->version, 'The first version is 1.0.0.');
        $this->assertSame(AppRecipeVersionStatus::Published, $published->status);
        $this->assertSame($this->admin->id, $published->reviewed_by);
        $this->assertNull($app->draft());
        $this->assertTrue($this->offeredOnUbuntu($app));
        $this->assertSame('1.0.0', AuditLog::query()->where('action', 'app.published')->sole()->properties['version']);
    }

    public function test_publishing_again_archives_the_old_version_which_installations_keep()
    {
        $this->post(route('admin.apps.copy', $this->app('docker')), ['slug' => 'my-docker', 'name' => 'My Docker']);
        $app = $this->app('my-docker');
        $this->post(route('admin.apps.publish', $app), ['bump' => 'patch']);
        $first = $app->refresh()->current();
        $installation = AppInstallation::factory()->for($app, 'recipe')->create();

        $this->save($app, Yaml::dump(array_replace($first->definition, ['name' => 'My Docker 2']), 6, 4), $first->files)->assertSessionHasNoErrors();
        $this->assertSame('1.0.1', $app->draft()?->version, 'A new draft suggests the next patch.');
        $this->post(route('admin.apps.publish', $app), ['bump' => 'minor'])->assertSessionHasNoErrors();

        $app->refresh();
        $this->assertSame(['1.1.0', 'My Docker 2'], [$app->current()->version, $app->name]);
        $this->assertSame(AppRecipeVersionStatus::Archived, $first->refresh()->status);
        $this->assertSame($first->id, $installation->refresh()->app_recipe_version_id);
    }

    public function test_an_invalid_draft_is_saved_but_cannot_be_published()
    {
        $this->post(route('admin.apps.store'), ['slug' => 'broken', 'name' => 'Broken']);
        $app = $this->app('broken');
        $draft = $app->draft();
        $definition = $draft->definition;
        unset($definition['lifecycle']);

        $this->save($app, Yaml::dump($definition, 6, 4), $draft->files)->assertSessionHasNoErrors();
        $this->post(route('admin.apps.publish', $app), ['bump' => 'patch'])->assertSessionHasErrors('draft');

        $this->assertNull($app->refresh()->latest_version_id);
        $this->assertSame(AppRecipeVersionStatus::Draft, $app->draft()?->status);
    }

    public function test_unsafe_file_names_and_bad_yaml_are_refused()
    {
        $this->post(route('admin.apps.store'), ['slug' => 'mine', 'name' => 'Mine']);
        $app = $this->app('mine');

        $this->save($app, 'name: [unclosed', ['install.sh' => 'echo'])->assertSessionHasErrors('yaml');
        $this->save($app, 'name: Mine', ['../etc/passwd.sh' => 'x'])->assertSessionHasErrors('files');
        $this->save($app, 'name: Mine', ['/root/x.sh' => 'x'])->assertSessionHasErrors('files');
        $this->save($app, 'name: Mine', ['notes.txt' => 'x'])->assertSessionHasErrors('files');
        $this->save($app, 'name: Mine', ['run.sh' => 'x'])->assertSessionHasErrors(['files' => "The file name run.sh is reserved for the panel's own scripts."]);
        $this->save($app, 'name: Mine', ['stop.ps1' => 'x'])->assertSessionHasErrors('files');
        $this->save($app, 'name: Mine', ['lib/run.sh' => 'x'])->assertSessionDoesntHaveErrors('files');
    }

    public function test_alias_bombs_and_lists_are_refused_as_drafts()
    {
        $this->post(route('admin.apps.store'), ['slug' => 'mine', 'name' => 'Mine']);
        $app = $this->app('mine');
        $draft = $app->draft()?->definition;

        // Nine levels of nine aliases: 387 million values once expanded, a few hundred bytes as text.
        $bomb = 'a: &a [x, x, x, x, x, x, x, x, x]
';
        foreach (range('b', 'i') as $i => $level) {
            $previous = chr(ord($level) - 1);
            $bomb .= "{$level}: &{$level} [".implode(', ', array_fill(0, 9, '*'.$previous)).']
';
        }

        $this->save($app, $bomb, ['install.sh' => 'echo'])->assertSessionHasErrors('yaml');
        $this->save($app, str_repeat('[', 40).str_repeat(']', 40), ['install.sh' => 'echo'])->assertSessionHasErrors('yaml');
        $this->save($app, '- name
- Mine
', ['install.sh' => 'echo'])->assertSessionHasErrors(['yaml' => 'recipe.yaml must be a mapping.']);
        $this->assertSame($draft, $app->draft()?->definition, 'Nothing was saved.');
    }

    public function test_recipe_yaml_counts_aliases_each_time_they_are_used()
    {
        $this->expectException(ParseException::class);
        RecipeYaml::parse('a: &a [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]
b: &b ['.implode(', ', array_fill(0, 30, '*a')).']
c: ['.implode(', ', array_fill(0, 100, '*b')).']');
    }

    public function test_drafts_can_be_discarded_and_unused_apps_deleted()
    {
        $this->post(route('admin.apps.copy', $this->app('docker')), ['slug' => 'my-docker', 'name' => 'My Docker']);
        $app = $this->app('my-docker');

        $this->delete(route('admin.apps.draft.discard', $app))->assertSessionHasErrors('app', 'Never published: delete the app instead.');
        $this->post(route('admin.apps.publish', $app), ['bump' => 'patch']);
        $this->save($app, Yaml::dump($app->refresh()->current()->definition, 6, 4), $app->current()->files);
        $this->delete(route('admin.apps.draft.discard', $app))->assertSessionHasNoErrors();
        $this->assertNull($app->draft());

        $installation = AppInstallation::factory()->for($app, 'recipe')->create();
        $this->delete(route('admin.apps.destroy', $app))->assertSessionHasErrors('app');

        $installation->delete();
        $this->delete(route('admin.apps.destroy', $app))->assertRedirect(route('admin.apps.index'));
        $this->assertNull(AppRecipe::query()->where('slug', 'my-docker')->first());
        $this->assertSame(0, AppRecipeVersion::query()->where('app_recipe_id', $app->id)->count());
        $this->delete(route('admin.apps.destroy', $this->app('docker')))->assertSessionHasErrors('app');
    }

    public function test_a_custom_app_servers_have_the_right_to_is_not_deleted()
    {
        $this->post(route('admin.apps.copy', $this->app('docker')), ['slug' => 'my-docker', 'name' => 'My Docker']);
        $app = $this->app('my-docker');
        $entitlement = (new AppEntitlement)->forceFill(['server_id' => Server::factory()->create()->id, 'app_recipe_id' => $app->id, 'source' => AppEntitlementSource::Admin]);
        $entitlement->save();

        $this->delete(route('admin.apps.destroy', $app))->assertSessionHasErrors('app');

        $entitlement->forceFill(['revoked_at' => now()])->save();
        $this->delete(route('admin.apps.destroy', $app))->assertRedirect(route('admin.apps.index'));
        $this->assertNull(AppRecipe::query()->where('slug', 'my-docker')->first());
    }

    public function test_the_apps_page_lists_custom_drafts()
    {
        $this->post(route('admin.apps.store'), ['slug' => 'uptime-kuma', 'name' => 'Uptime Kuma']);

        $this->get(route('admin.apps.index'))->assertInertia(fn ($page) => $page
            ->has('apps', 5)
            ->where('apps.3.slug', 'uptime-kuma')
            ->where('apps.3.source', 'custom')
            ->where('apps.3.published', false)
            ->where('apps.3.draft_version', '1.0.0')
            ->where('apps.3.version', null));
    }

    public function test_the_editor_opens_bundled_apps_for_editing_and_custom_drafts_with_their_errors()
    {
        $this->get(route('admin.apps.edit', $this->app('wireguard')))->assertOk()->assertInertia(fn ($page) => $page
            ->component('admin/apps/Edit')
            ->where('app.editable', true)
            ->where('app.modified', false)
            ->where('app.bundled_version', '1.3.1')
            ->where('app.source', 'bundled')
            ->where('draft', null)
            ->where('published.version', '1.3.1')
            ->where('published.definition.slug', 'wireguard')
            ->where('published.files', fn ($files) => collect($files)->has('lib.sh'))
            ->where('library', fn ($library) => collect($library)->has('proxmotion.sh'))
            ->where('systems.slug', 'wireguard'));

        $this->post(route('admin.apps.copy', $this->app('wireguard')), ['slug' => 'my-vpn', 'name' => 'My VPN']);

        $this->get(route('admin.apps.edit', $this->app('my-vpn')))->assertInertia(fn ($page) => $page
            ->where('app.editable', true)
            ->where('app.copied_from', ['slug' => 'wireguard', 'name' => 'WireGuard', 'version' => '1.3.1'])
            ->where('app.upstream_version', null)
            ->where('draft.version', '1.0.0')
            ->where('draft.errors', [])
            ->where('versions.0.status', 'draft'));
    }

    public function test_the_editor_ticks_the_apps_systems_and_the_drafts_suggestions()
    {
        $trixie = OsTemplate::factory()->create(['distribution' => 'debian', 'version' => '13'])->operating_system_version_id;
        $rocky = OsTemplate::factory()->create(['distribution' => 'rocky', 'version' => '9'])->operating_system_version_id;
        $docker = $this->app('docker');
        $docker->osVersions()->attach($rocky);

        // The ticks are the app's, not the recipe's (docs/adr/0026): the draft only changes what is suggested.
        $draft = $docker->latestVersion?->definition ?? [];
        $draft['requires']['os'] = ['distributions' => ['rocky']];
        unset($draft['requires']['min_versions'], $draft['requires']['max_versions']);
        $this->save($docker, Yaml::dump($draft, 6, 4), $docker->latestVersion?->files ?? [])->assertSessionHasNoErrors();

        $this->get(route('admin.apps.edit', $docker))->assertInertia(fn ($page) => $page
            ->where('osVersions', fn ($versions) => collect($versions)->pluck('id')->contains($trixie))
            ->where('systems', ['slug' => 'docker', 'platform' => 'linux', 'os_version_ids' => [$rocky], 'suggested_ids' => [$rocky]]));

        // Saved at once, without publishing.
        $this->put(route('admin.apps.systems', $docker), ['os_version_ids' => [$rocky, $trixie]])->assertSessionHasNoErrors();
        $this->assertNotNull($docker->refresh()->draft());
        $this->assertEqualsCanonicalizing([$rocky, $trixie], $docker->osVersions()->pluck('operating_system_versions.id')->all());
    }

    public function test_versions_are_compared_in_the_history()
    {
        $this->post(route('admin.apps.copy', $this->app('docker')), ['slug' => 'my-docker', 'name' => 'My Docker']);
        $app = $this->app('my-docker');
        $this->post(route('admin.apps.publish', $app), ['bump' => 'patch']);
        $published = $app->refresh()->current();
        $files = $published->files;
        $files['install.sh'] .= "echo changed\n";
        $this->save($app, Yaml::dump($published->definition, 6, 4), $files);

        $this->getJson(route('admin.apps.diff', ['appRecipe' => $app, 'from' => '1.0.0', 'to' => 'draft']))
            ->assertOk()
            ->assertJsonPath('diff', fn (string $diff) => str_contains($diff, '+echo changed') && str_contains($diff, '--- a/install.sh'));
        $this->getJson(route('admin.apps.diff', ['appRecipe' => $app, 'from' => '9.9.9', 'to' => 'draft']))->assertNotFound();
    }

    public function test_a_bundled_app_is_edited_in_place_and_kept_through_panel_updates()
    {
        $wireguard = $this->app('wireguard');
        $definition = $wireguard->current()->definition;
        $definition['resources']['min_memory_mib'] = 1024;

        $this->save($wireguard, Yaml::dump($definition, 6, 4), $wireguard->current()->files)->assertSessionHasNoErrors();
        $this->assertSame('1.3.1-local.1', $wireguard->draft()?->version);
        $this->assertFalse($wireguard->refresh()->isModified(), 'A draft changes nothing yet.');

        $this->post(route('admin.apps.publish', $wireguard), ['bump' => 'major'])->assertSessionHasNoErrors();
        $wireguard->refresh();
        $this->assertSame('1.3.1-local.1', $wireguard->current()->version, 'Bundled edits ignore the bump.');
        $this->assertSame(AppRecipeVersion::ORIGIN_LOCAL, $wireguard->current()->origin);
        $this->assertTrue($wireguard->isModified());
        $this->assertSame(1024, $wireguard->recipe()->minMemoryMib);

        // A panel update ships wireguard 1.3.2: it is kept, not offered.
        $this->recipesDirectory = $this->recipesWithWireguard('1.3.2')->directory();
        $this->assertSame(['wireguard'], $this->syncRecipes()['held']);
        $wireguard->refresh();
        $this->assertSame('1.3.1-local.1', $wireguard->current()->version);
        $this->assertSame(AppRecipeVersionStatus::Archived, $wireguard->versions()->where('version', '1.3.2')->sole()->status);

        $this->get(route('admin.apps.edit', $wireguard))->assertInertia(fn ($page) => $page
            ->where('app.modified', true)
            ->where('app.bundled_version', '1.3.2')
            ->where('app.bundled_newer', true));

        // A second edit is numbered after the newest bundled version.
        $this->save($wireguard, Yaml::dump($wireguard->current()->definition, 6, 4), $wireguard->current()->files);
        $this->assertSame('1.3.2-local.1', $wireguard->draft()?->version);

        $this->post(route('admin.apps.revert', $wireguard))->assertSessionHasNoErrors();
        $wireguard->refresh();
        $this->assertSame('1.3.2', $wireguard->current()->version);
        $this->assertFalse($wireguard->isModified());
        $this->assertNull($wireguard->draft(), 'Going back drops the draft.');
        $this->assertSame(AppRecipeVersionStatus::Archived, $wireguard->versions()->where('version', '1.3.1-local.1')->sole()->status);
        $this->assertSame(1, AuditLog::query()->where('action', 'app.reverted')->count());
        $this->post(route('admin.apps.revert', $wireguard))->assertSessionHasErrors('app');
    }

    /**
     * A copy of the fixture recipes in which wireguard has another version.
     */
    private function recipesWithWireguard(string $version): RecipeLoader
    {
        $directory = sys_get_temp_dir().'/proxmotion-recipes-'.uniqid();
        File::copyDirectory(base_path('tests/Fixtures/recipes'), $directory);
        $yaml = $directory.'/wireguard/recipe.yaml';
        file_put_contents($yaml, (string) preg_replace('/^version: .*$/m', 'version: '.$version, (string) file_get_contents($yaml)));
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));

        return new RecipeLoader($directory);
    }

    public function test_sync_never_replaces_a_custom_app_with_the_same_slug()
    {
        // A custom app made before a panel update brought a bundled recipe with its slug.
        $bundled = $this->app('docker');
        $bundled->forceFill(['latest_version_id' => null])->save();
        $bundled->versions()->delete();
        $bundled->delete();
        $custom = AppRecipe::query()->forceCreate(['slug' => 'docker', 'source' => AppRecipe::SOURCE_CUSTOM, 'name' => 'My own Docker', 'category' => 'container', 'is_active' => true]);

        $this->assertSame(['docker'], $this->syncRecipes()['skipped']);
        $this->assertSame(AppRecipe::SOURCE_CUSTOM, $custom->refresh()->source);
        $this->assertSame(0, $custom->versions()->count());
    }
}
